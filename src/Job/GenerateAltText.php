<?php
namespace ExpressAltText\Job;

use ExpressAltText\Ai\Client;
use ExpressAltText\Ai\Prompt;
use ExpressAltText\Ai\ProviderException;
use ExpressAltText\Service\AiSettings;
use ExpressAltText\Service\Batch;
use Omeka\File\Store\Local;
use Omeka\Job\AbstractJob;

/**
 * Writes AI drafts for one run. It never changes a media record.
 *
 * Every image is stored as it finishes, so the job can end at any moment and
 * another job can continue from the same place.
 */
class GenerateAltText extends AbstractJob
{
    /** Longer waits end the job instead of keeping PHP asleep. */
    const MAX_SLEEP = 120;
    /** Tries before moving on to another image, and before giving up on an image. */
    const MAX_TRIES = 3;
    const MAX_TOTAL_TRIES = 9;
    /** This many failed images in a row means the problem is not the images. */
    const MAX_FAILED_IN_A_ROW = 5;
    /** Providers accept at least 10 MB of base64, which is 7.5 MB of image. */
    const MAX_IMAGE_BYTES = 7000000;
    const ACCEPTED_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    private $batch;
    private $logger;
    private $runId;

    public function perform()
    {
        $services = $this->getServiceLocator();
        $this->batch = $services->get(Batch::class);
        $this->logger = $services->get('Omeka\Logger');
        $this->runId = (int) $this->getArg('run_id');

        // Only one job may work on a run.
        if (!$this->batch->lock('run-' . $this->runId)) {
            return;
        }
        try {
            $this->work();
        } catch (\Throwable $e) {
            $this->batch->pause($this->runId, 'Unexpected error: ' . $e->getMessage());
            throw $e;
        } finally {
            $this->batch->unlock('run-' . $this->runId);
        }
    }

    private function work(): void
    {
        $services = $this->getServiceLocator();
        $run = $this->batch->run($this->runId);
        if (!$run || $run['status'] !== 'running') {
            return;
        }
        if (!$this->checkOwner($run)) {
            $this->batch->pause($this->runId, 'The person who started this run is no longer a Global Administrator.');
            return;
        }
        $settings = $services->get(AiSettings::class);
        $client = $services->get(Client::class);
        $entityManager = $services->get('Omeka\EntityManager');
        $connection = $settings->connection($run['provider'], $run['model']);
        $options = $run['options'];
        $all = $settings->all();
        $system = Prompt::system((string) $all['language'], (int) $all['max_chars'], (string) $all['house_rules']);
        $failedInARow = 0;
        $unansweredInARow = 0;
        $shortWaits = 0;
        $handled = 0;

        while ($draft = $this->batch->nextQueued($this->runId)) {
            if ($this->shouldStop()) {
                $this->batch->pause($this->runId, 'Stopped from the Jobs page.');
                return;
            }
            $run = $this->batch->run($this->runId);
            if ($run['status'] !== 'running') {
                return;
            }
            if ($run['token_cap'] > 0 && $run['tokens_in'] + $run['tokens_out'] >= $run['token_cap']) {
                $this->batch->pause($this->runId, 'The token limit for this run was reached.');
                return;
            }
            if (!$draft['is_public'] && empty($options['include_private'])) {
                $this->batch->closeQueued($draft, 'failed', 'This image is private now, so it was not sent.');
                continue;
            }
            if (($options['scope'] ?? '') === 'missing' && $draft['note'] === null && $draft['rejected_text'] === null
                && trim((string) $draft['alt_text']) !== '') {
                $this->batch->closeQueued($draft, 'discarded', 'Someone wrote alt text before the AI got here.');
                continue;
            }
            try {
                [$image, $mime] = $this->loadImage($draft, !empty($options['use_original']));
                [$title, $description, $imageName] = empty($options['use_context']) ? ['', '', ''] : $this->context($draft);
                // Sent back with empty text: the reviewer disagreed that it is decorative.
                $rejected = $draft['rejected_text'] === '' ? Prompt::DECORATIVE : (string) $draft['rejected_text'];
                $result = $client->describe($connection, $system, Prompt::user(
                    $title, $description, $imageName, $rejected, (string) $draft['note']
                ), $image, $mime);
                $decorative = Prompt::isDecorative($result['text']);
                if (!$decorative) {
                    $result = $this->fitLength($client, $connection, $system, $result, (int) $all['max_chars']);
                }
                $this->batch->saveDraft($draft, $decorative ? '' : $result['text'], $decorative,
                    $result['tokens_in'], $result['tokens_out']);
                $failedInARow = 0;
                $unansweredInARow = 0;
                $shortWaits = 0;
            } catch (ProviderException $e) {
                $this->logger->warn(sprintf('Express Alt Text, media %d: %s', $draft['media_id'], $e->getMessage()));
                switch ($e->getKind()) {
                    case ProviderException::BILLING:
                        $this->batch->pause($this->runId, 'The AI account is out of credit or over its spending limit. '
                            . 'Fix that with the provider, then press Resume. ' . $e->getMessage());
                        return;
                    case ProviderException::CONFIG:
                        $this->batch->pause($this->runId, 'The AI provider refused the key, model or address. '
                            . 'Check the AI settings, then press Resume. ' . $e->getMessage());
                        return;
                    case ProviderException::LIMIT:
                        $wait = $e->getResumeAt() === null ? null : max(1, $e->getResumeAt() - time());
                        if ($wait === null || ($wait <= self::MAX_SLEEP && ++$shortWaits > 10)) {
                            $this->batch->pauseWithBackoff($this->runId, 'Usage limit reached. ' . $e->getMessage());
                            return;
                        }
                        if ($wait > self::MAX_SLEEP) {
                            $this->batch->pause($this->runId, 'Usage limit reached. ' . $e->getMessage(), $e->getResumeAt());
                            return;
                        }
                        $this->wait($wait);
                        break;
                    case ProviderException::TRANSIENT:
                        $tries = $this->batch->addAttempt($draft);
                        if ($tries >= self::MAX_TOTAL_TRIES) {
                            $this->batch->closeQueued($draft, 'failed', $e->getMessage());
                            break;
                        }
                        if ($tries % self::MAX_TRIES !== 0) {
                            $this->wait(5 * ($tries % self::MAX_TRIES));
                            break;
                        }
                        // Try another image. If that fails as well, the AI is down and
                        // neither image is to blame, so both stay in the queue.
                        $this->batch->moveToEnd($draft);
                        if (++$unansweredInARow >= 2) {
                            $this->batch->pauseWithBackoff($this->runId, 'The AI is not answering. ' . $e->getMessage());
                            return;
                        }
                        break;
                    default:
                        $this->batch->closeQueued($draft, 'failed', $e->getMessage());
                        if (++$failedInARow >= self::MAX_FAILED_IN_A_ROW) {
                            $this->batch->pause($this->runId, $failedInARow . ' images failed in a row, so the run was paused. '
                                . 'Last problem: ' . $e->getMessage());
                            return;
                        }
                }
            }
            if (++$handled % 50 === 0) {
                $entityManager->clear();
            }
        }
        $this->batch->complete($this->runId);
    }

    /**
     * Ask once, without the image, for a shorter version of a draft that is
     * over the limit. It is never cut, and a failure keeps the first draft: if
     * a usage limit caused it, the next image pauses the run.
     */
    private function fitLength(Client $client, array $connection, string $system, array $result, int $maxChars): array
    {
        if (mb_strlen($result['text']) <= $maxChars) {
            return $result;
        }
        try {
            $shorter = $client->describe($connection, $system, Prompt::shorten($result['text'], $maxChars), null);
        } catch (ProviderException $e) {
            $this->logger->warn('Express Alt Text, could not shorten a draft: ' . $e->getMessage());
            return $result;
        }
        $result['tokens_in'] += $shorter['tokens_in'];
        $result['tokens_out'] += $shorter['tokens_out'];
        if (mb_strlen($shorter['text']) < mb_strlen($result['text']) && !Prompt::isDecorative($shorter['text'])) {
            $result['text'] = $shorter['text'];
        }
        return $result;
    }

    /**
     * The person who started the run must still be allowed to use the module.
     * A run resumed by a scheduled task has no signed-in user, so the owner is
     * set here. That is only safe on the command line, where no visitor's
     * session can receive the identity.
     */
    private function checkOwner(array $run): bool
    {
        $services = $this->getServiceLocator();
        $owner = $run['owner_id']
            ? $services->get('Omeka\EntityManager')->find('Omeka\Entity\User', $run['owner_id']) : null;
        if (!$owner || !$owner->isActive() || $owner->getRole() !== 'global_admin') {
            return false;
        }
        $auth = $services->get('Omeka\AuthenticationService');
        if (!$auth->hasIdentity() && PHP_SAPI === 'cli') {
            $auth->getStorage()->write($owner);
        }
        return true;
    }

    private function loadImage(array $draft, bool $useOriginal): array
    {
        $originalWorks = $draft['has_original'] && in_array($draft['media_type'], self::ACCEPTED_TYPES, true)
            && $draft['size'] !== null && $draft['size'] <= self::MAX_IMAGE_BYTES;
        if ($originalWorks && ($useOriginal || !$draft['has_thumbnails'])) {
            $extension = (string) $draft['extension'];
            $path = 'original/' . $draft['storage_id'] . ($extension !== '' ? '.' . $extension : '');
            $mime = $draft['media_type'];
        } elseif ($draft['has_thumbnails']) {
            $path = 'large/' . $draft['storage_id'] . '.jpg';
            $mime = 'image/jpeg';
        } else {
            throw new ProviderException(ProviderException::IMAGE,
                'There is no thumbnail, and the original is too large or in a format the AI cannot read.');
        }
        $store = $this->getServiceLocator()->get('Omeka\File\Store');
        if ($store instanceof Local) {
            $file = $store->getLocalPath($path);
            $image = is_readable($file) ? file_get_contents($file) : false;
        } else {
            $http = $this->getServiceLocator()->get('Omeka\HttpClient');
            $http->setUri($store->getUri($path));
            try {
                $response = $http->send();
            } catch (\Throwable $e) {
                throw new ProviderException(ProviderException::TRANSIENT, 'Could not load the image: ' . $e->getMessage());
            }
            $image = $response->isSuccess() ? $response->getBody() : false;
        }
        if ($image === false || $image === '') {
            throw new ProviderException(ProviderException::IMAGE, 'The image file could not be read.');
        }
        return [$image, $mime];
    }

    /** The item's title and description, shortened, and the image's own name. */
    private function context(array $draft): array
    {
        try {
            $api = $this->getServiceLocator()->get('Omeka\ApiManager');
            $item = $api->read('items', $draft['item_id'])->getContent();
            $media = $api->read('media', $draft['media_id'])->getContent();
            return [
                mb_substr(trim((string) $item->displayTitle('')), 0, 300),
                mb_substr(trim(strip_tags((string) $item->displayDescription(''))), 0, 1000),
                // The media title, or the file name when there is none.
                Prompt::imageName((string) $media->displayTitle('')),
            ];
        } catch (\Throwable $e) {
            return ['', '', ''];
        }
    }

    /** Sleep in short steps so that Pause and Cancel still work. */
    private function wait(int $seconds): void
    {
        $until = time() + $seconds;
        while (time() < $until) {
            sleep(min(5, max(1, $until - time())));
            if ($this->batch->run($this->runId)['status'] !== 'running' || $this->shouldStop()) {
                return;
            }
        }
    }
}
