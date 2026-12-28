<?php
namespace ExpressAltText\Controller;

use ExpressAltText\Ai\Client;
use ExpressAltText\Ai\Prompt;
use ExpressAltText\Ai\ProviderException;
use ExpressAltText\Service\AiSettings;
use ExpressAltText\Service\Batch;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\Validator\Csrf as CsrfValidator;
use Laminas\View\Model\JsonModel;
use Laminas\View\Model\ViewModel;
use Omeka\Entity\Media;

/**
 * AI drafts: start and control runs, review the drafts, provider settings.
 *
 * Module::onBootstrap() refuses everyone but Global Administrators before any
 * action here runs, and Omeka's ACL denies the other roles as well.
 */
class AiController extends AbstractActionController
{
    const ROUTE = 'express-alt-text-ai';
    const PER_PAGE = 20;
    const MAX_RUN = 10000;
    const REVIEWS = 'express_alt_text_reviews';

    private $api;
    private $em;
    private $acl;
    private $settings;
    private $aiSettings;
    private $batch;
    private $client;

    public function __construct($api, $em, $acl, $settings, AiSettings $aiSettings, Batch $batch, Client $client)
    {
        $this->api = $api;
        $this->em = $em;
        $this->acl = $acl;
        $this->settings = $settings;
        $this->aiSettings = $aiSettings;
        $this->batch = $batch;
        $this->client = $client;
    }

    public function indexAction()
    {
        $this->batch->resumeIfDue();

        $filter = (string) $this->params()->fromQuery('show', 'ready');
        if (!in_array($filter, ['ready', 'returned', 'failed', 'discarded'], true)) {
            $filter = 'ready';
        }
        $counts = $this->batch->draftCounts();
        $pages = max(1, (int) ceil($counts[$filter] / self::PER_PAGE));
        $page = max(1, min($pages, (int) $this->params()->fromQuery('page', 1)));
        $cards = [];
        foreach ($this->batch->drafts($filter, $page, self::PER_PAGE) as $draft) {
            try {
                $media = $this->api->read('media', (int) $draft['media_id'])->getContent();
            } catch (\Throwable $e) {
                continue;
            }
            $cards[] = ['draft' => $draft, 'media' => $media];
        }
        $run = $this->batch->activeRun() ?: $this->batch->latestRun();
        return new ViewModel([
            'csrf' => $this->csrf(),
            'ready' => $this->aiSettings->isReady(),
            'ai' => $this->aiSettings->all(),
            'run' => $run,
            'progress' => $run ? $this->progress($run) : null,
            'missing' => $this->batch->missingCount(),
            'ids' => implode(', ', $this->ids((string) $this->params()->fromQuery('ids', ''))),
            'filter' => $filter,
            'counts' => $counts,
            'cards' => $cards,
            'page' => $page,
            'pages' => $pages,
        ]);
    }

    /** Progress of the current run, polled by the page. */
    public function statusAction()
    {
        $this->batch->resumeIfDue();
        $run = $this->batch->activeRun() ?: $this->batch->latestRun();
        $this->getResponse()->getHeaders()->addHeaderLine('Cache-Control', 'no-store');
        return new JsonModel($run ? $this->progress($run) : ['status' => 'none']);
    }

    public function startAction()
    {
        if (!$this->isValidPost()) {
            return $this->back();
        }
        if (!$this->aiSettings->isReady()) {
            $this->messenger()->addError('Choose an AI provider first.'); // @translate
            return $this->redirect()->toRoute(self::ROUTE, ['action' => 'settings']);
        }
        $post = $this->params()->fromPost();
        $scope = in_array($post['scope'] ?? '', ['missing', 'returned', 'ids'], true) ? $post['scope'] : 'missing';
        $ids = $this->ids(is_string($post['ids'] ?? null) ? $post['ids'] : '');
        $limit = max(1, min(self::MAX_RUN, (int) ($post['limit'] ?? 10)));
        $mediaIds = $this->batch->pickMedia($scope, $ids, !empty($post['include_private']), $limit);
        if (!$mediaIds) {
            $this->messenger()->addWarning('No images match that choice. Private images are only included when you tick the box.'); // @translate
            return $this->back();
        }
        $all = $this->aiSettings->all();
        $runId = $this->batch->start(
            $mediaIds,
            $this->identity() ? (int) $this->identity()->getId() : null,
            $all['provider'],
            $all['models'][$all['provider']],
            [
                'scope' => $scope,
                'include_private' => !empty($post['include_private']),
                'use_original' => !empty($post['use_original']),
                'use_context' => !empty($post['use_context']),
            ],
            max(0, (int) ($post['token_cap'] ?? 0))
        );
        if ($runId === null) {
            $this->messenger()->addError('Another run is still open. Let it finish or cancel it first.'); // @translate
        } else {
            $this->messenger()->addSuccess(sprintf('Started a run of %d image(s). You can close this page.', count($mediaIds))); // @translate
        }
        return $this->back();
    }

    public function controlAction()
    {
        if (!$this->isValidPost()) {
            return $this->back();
        }
        $run = $this->batch->activeRun();
        if (!$run || (int) $run['id'] !== (int) $this->params()->fromPost('run_id')) {
            $this->messenger()->addWarning('That run has already ended.'); // @translate
            return $this->back();
        }
        $runId = (int) $run['id'];
        switch ($this->params()->fromPost('command')) {
            case 'pause':
                $this->batch->pause($runId, 'Paused by an administrator.');
                break;
            case 'resume':
                // Use the settings as they are now: they may be what was fixed.
                if ($this->aiSettings->isReady()) {
                    $all = $this->aiSettings->all();
                    $this->batch->setModel($runId, $all['provider'], $all['models'][$all['provider']]);
                }
                $this->batch->resume($runId);
                break;
            case 'cancel':
                $this->batch->cancel($runId);
                $this->messenger()->addSuccess('The run was cancelled. Finished drafts are kept.'); // @translate
                break;
        }
        return $this->back();
    }

    /** Apply the decisions made on one page of drafts. */
    public function reviewAction()
    {
        $post = $this->params()->fromPost();
        $filter = is_string($post['show'] ?? null) ? $post['show'] : 'ready';
        $query = ['show' => $filter, 'page' => (int) ($post['page'] ?? 1)];
        if (!$this->isValidPost()) {
            return $this->back($query);
        }
        $entries = is_array($post['drafts'] ?? null) ? array_slice($post['drafts'], 0, self::PER_PAGE, true) : [];
        $done = ['approve' => 0, 'return' => 0, 'discard' => 0];
        $approved = [];
        $problems = [];
        foreach ($entries as $id => $entry) {
            $decision = is_array($entry) ? ($entry['decision'] ?? '') : '';
            if (!isset($done[$decision])) {
                continue;
            }
            $draft = $this->batch->draft((int) $id);
            $label = 'Image #' . ($draft['media_id'] ?? '?') . ': ';
            // The page may be out of date: act only on what the person saw.
            if (!$draft || !in_array($draft['status'], ['ready', 'failed', 'discarded'], true)
                || ($entry['seen'] ?? '') !== self::fingerprint($draft)) {
                $problems[] = $label . 'the draft changed since the page was loaded. Please look at it again.';
                continue;
            }
            if ($decision === 'approve') {
                $text = trim(is_string($entry['text'] ?? null) ? $entry['text'] : '');
                $problem = $this->approve($draft, $text);
                if ($problem !== null) {
                    $problems[] = $label . $problem;
                    continue;
                }
                $approved[(string) $draft['media_id']] = ['date' => gmdate('c'), 'hash' => hash('sha256', $text)];
            } elseif ($decision === 'return') {
                $note = is_string($entry['note'] ?? null) ? mb_substr(trim($entry['note']), 0, 1000) : '';
                $this->batch->sendBack($draft, $note);
            } else {
                $this->batch->setStatus($draft, 'discarded');
            }
            $done[$decision]++;
        }
        if ($approved) {
            // Same record and fingerprint that the image editor uses.
            $reviews = $this->settings->get(self::REVIEWS, []);
            $this->settings->set(self::REVIEWS, $approved + (is_array($reviews) ? $reviews : []));
        }
        if (array_sum($done)) {
            $this->messenger()->addSuccess(sprintf(
                '%d approved and saved, %d sent back, %d discarded.', // @translate
                $done['approve'], $done['return'], $done['discard']
            ));
        } elseif (!$problems) {
            $this->messenger()->addWarning('Choose a decision for at least one image.'); // @translate
        }
        foreach ($problems as $problem) {
            $this->messenger()->addError($problem);
        }
        return $this->back($query);
    }

    /** Save approved text to the media record. Returns the problem, if any. */
    private function approve(array $draft, string $text): ?string
    {
        if ($text === '') {
            return 'write some alt text before approving. For a decorative image, choose Discard to leave it empty.';
        }
        if (strlen($text) > 10000) {
            return 'the text is too long.';
        }
        $media = $this->em->find(Media::class, (int) $draft['media_id']);
        if (!$media || !$this->acl->userIsAllowed($media, 'update')) {
            return 'you cannot edit this image.';
        }
        $current = (string) $media->getAltText();
        if ($current !== (string) $draft['original_alt']) {
            $this->batch->setOriginalAlt((int) $draft['id'], $current);
            return 'someone changed its alt text after the draft was made. The current text is shown now. Approve again to replace it.';
        }
        try {
            $this->api->update('media', (int) $draft['media_id'], ['o:alt_text' => $text], [], ['isPartial' => true]);
        } catch (\Throwable $e) {
            error_log('ExpressAltText AI approval failed for media ' . $draft['media_id'] . ': ' . $e);
            return 'Omeka S could not save it. See the PHP error log.';
        }
        $this->batch->setStatus($draft, 'approved', $text);
        return null;
    }

    public function settingsAction()
    {
        $all = $this->aiSettings->all();
        $test = null;
        if ($this->getRequest()->isPost()) {
            $post = $this->params()->fromPost();
            $error = $this->isValidPost() ? $this->readSettings($post, $all) : '';
            if ($error === null) {
                $this->aiSettings->save($all);
                if (empty($post['test'])) {
                    $this->messenger()->addSuccess('AI settings saved.'); // @translate
                    return $this->back();
                }
                $test = $this->testConnection($all['provider']);
            } elseif ($error !== '') {
                $this->messenger()->addError($error);
            }
        }
        $inFile = [];
        foreach (array_keys(AiSettings::PROVIDERS) as $provider) {
            $inFile[$provider] = $this->aiSettings->keyIsInConfigFile($provider);
        }
        return new ViewModel([
            'csrf' => $this->csrf(),
            'ai' => $all,
            'inFile' => $inFile,
            'test' => $test,
        ]);
    }

    /** Copy valid form values into $all. Returns an error message or null. */
    private function readSettings(array $post, array &$all): ?string
    {
        $string = function ($value, int $max) {
            return is_string($value) ? mb_substr(trim($value), 0, $max) : '';
        };
        $provider = $post['provider'] ?? '';
        if (!is_string($provider) || !isset(AiSettings::PROVIDERS[$provider])) {
            return 'Choose an AI provider.'; // @translate
        }
        $all['provider'] = $provider;
        foreach (array_keys(AiSettings::PROVIDERS) as $id) {
            $model = $string($post['models'][$id] ?? '', 190);
            if ($model !== '') {
                $all['models'][$id] = $model;
            }
            $key = $string($post['keys'][$id] ?? '', 500);
            if (!empty($post['remove_key'][$id])) {
                $all['keys'][$id] = '';
            } elseif ($key !== '') {
                if (preg_match('/[^\x21-\x7e]/', $key)) {
                    return 'An API key cannot contain spaces or special characters.'; // @translate
                }
                $all['keys'][$id] = $key;
            }
        }
        $url = $string($post['base_url'] ?? '', 500);
        if ($url !== '') {
            if (!preg_match('~^https?://~i', $url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
                return 'The local server address must start with http:// or https://.'; // @translate
            }
            $all['base_url'] = $url;
        }
        $all['language'] = $string($post['language'] ?? '', 60) ?: 'English';
        $all['max_chars'] = max(40, min(1000, (int) ($post['max_chars'] ?? 125)));
        $all['house_rules'] = $string($post['house_rules'] ?? '', 2000);
        return null;
    }

    private function testConnection(string $provider): array
    {
        $started = microtime(true);
        try {
            $result = $this->client->describe(
                $this->aiSettings->connection($provider),
                'Describe the image in one short sentence.',
                'What is in this image?',
                file_get_contents(dirname(__DIR__, 2) . '/data/test.png'),
                'image/png'
            );
            return ['ok' => true, 'message' => sprintf('It works. The AI answered in %.1f seconds: "%s"',
                microtime(true) - $started, mb_substr($result['text'], 0, 300))];
        } catch (ProviderException $e) {
            return ['ok' => false, 'message' => 'The test failed. ' . $e->getMessage()];
        }
    }

    private function progress(array $run): array
    {
        $counts = $this->batch->runCounts((int) $run['id']);
        return $counts + [
            'id' => (int) $run['id'],
            'status' => $run['status'],
            'reason' => (string) $run['reason'],
            // ISO 8601, so the browser can show local time.
            'resume_at' => $run['resume_at'] ? str_replace(' ', 'T', $run['resume_at']) . 'Z' : null,
            'tokens' => (int) $run['tokens_in'] + (int) $run['tokens_out'],
            // The job normally starts within seconds.
            'stalled' => $run['status'] === 'running' && $counts['done'] === 0
                && strtotime($run['created'] . ' UTC') < time() - 90,
        ];
    }

    /** What the reviewer was looking at. */
    public static function fingerprint(array $draft): string
    {
        return hash('sha256', $draft['status'] . "\n" . $draft['draft_text'] . "\n" . $draft['original_alt']);
    }

    private function ids(string $text): array
    {
        return array_values(array_unique(array_filter(array_map('intval', preg_split('/[\s,;#]+/', $text)))));
    }

    private function csrf(): CsrfValidator
    {
        return new CsrfValidator(['name' => 'express_alt_text_ai_csrf', 'timeout' => 7200]);
    }

    private function isValidPost(): bool
    {
        if (!$this->getRequest()->isPost()) {
            return false;
        }
        $token = $this->params()->fromPost('express_csrf', '');
        if (is_string($token) && $this->csrf()->isValid($token)) {
            return true;
        }
        $this->messenger()->addError('The page had expired, so nothing was changed. Please try again.'); // @translate
        return false;
    }

    private function back(array $query = [])
    {
        return $this->redirect()->toRoute(self::ROUTE, [], ['query' => $query]);
    }
}
