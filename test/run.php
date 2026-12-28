<?php
/**
 * Checks of the parts that need no Omeka S: php test/run.php
 */
spl_autoload_register(function ($class) {
    require dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen('ExpressAltText\\'))) . '.php';
});

use ExpressAltText\Ai\ErrorClassifier;
use ExpressAltText\Ai\Prompt;

$failed = 0;
$check = function (string $name, $actual, $expected) use (&$failed) {
    $ok = $actual === $expected;
    $failed += $ok ? 0 : 1;
    echo $ok ? 'ok    ' : 'FAIL  ', $name, $ok ? '' : ' got ' . var_export($actual, true), "\n";
};
$now = strtotime('2026-12-28 22:00:00 UTC');
$classify = function ($provider, $status, $error, $retry = null) use ($now) {
    $e = ErrorClassifier::classify($provider, $status, is_string($error) ? $error : json_encode($error), $retry, $now);
    return [$e->getKind(), $e->getResumeAt() === null ? null : gmdate('Y-m-d H:i:s', $e->getResumeAt())];
};

$check('rate limit with seconds', $classify('openai', 429, ['error' => ['code' => 'rate_limit_exceeded']], '56'), ['limit', '2026-12-28 22:00:56']);
$check('rate limit with date', $classify('openai', 429, '', 'Mon, 28 Dec 2026 23:00:00 GMT'), ['limit', '2026-12-28 23:00:00']);
$check('rate limit without time', $classify('local', 429, 'not json'), ['limit', null]);
$check('OpenAI out of credit', $classify('openai', 429, ['error' => ['type' => 'insufficient_quota', 'code' => 'credit_balance_exhausted']], '5'), ['billing', null]);
$check('OpenAI spend limit', $classify('openai', 429, ['error' => ['code' => 'project_spend_limit_exceeded']]), ['billing', null]);
$check('Claude monthly cap with date', $classify('anthropic', 429, ['error' => ['type' => 'rate_limit_error', 'message' => 'You will regain access on 2027-01-01 at 00:00 UTC.', 'details' => ['error_code' => 'enforced_spend_limit_reached']]]), ['limit', '2027-01-01 00:00:00']);
$check('Claude monthly cap without date', $classify('anthropic', 429, ['error' => ['details' => ['error_code' => 'enforced_spend_limit_reached']]]), ['limit', '2027-01-01 00:00:00']);
$check('Claude own spend limit', $classify('anthropic', 400, ['error' => ['type' => 'invalid_request_error', 'message' => 'You have reached your specified API usage limits. You will regain access on 2027-02-01 at 00:00 UTC.']]), ['limit', '2027-02-01 00:00:00']);
$check('Claude no credit', $classify('anthropic', 400, ['error' => ['message' => 'Your credit balance is too low to access the API.']]), ['billing', null]);
$check('Claude ramp limit', $classify('anthropic', 429, ['error' => ['type' => 'rate_limit_error', 'details' => ['error_code' => 'ramp_limit_exceeded']]], '20'), ['limit', '2026-12-28 22:00:20']);
$check('Gemini daily limit', $classify('gemini', 429, [['error' => ['status' => 'RESOURCE_EXHAUSTED', 'details' => [['violations' => [['quotaId' => 'GenerateRequestsPerDayPerProjectPerModel-FreeTier']]]]]]]), ['limit', '2026-12-29 08:01:00']);
$check('Gemini minute limit', $classify('gemini', 429, [['error' => ['message' => 'Please retry in 34.07s.']]]), ['limit', '2026-12-28 22:00:35']);
$check('Gemini wrong key', $classify('gemini', 400, [['error' => ['message' => 'API key not valid. Please pass a valid API key.']]]), ['config', null]);
$check('wrong key', $classify('openai', 401, ['error' => ['message' => 'Incorrect API key']]), ['config', null]);
$check('Ollama unknown model', $classify('local', 404, ['error' => 'model not found']), ['config', null]);
$check('server error', $classify('openai', 500, 'oops'), ['transient', null]);
$check('Claude overloaded', $classify('anthropic', 529, ['error' => ['type' => 'overloaded_error']]), ['transient', null]);
$check('bad image', $classify('openai', 400, ['error' => ['message' => 'unsupported image']]), ['image', null]);

$check('plain text kept', Prompt::clean("A map of\n Arcata."), 'A map of Arcata.');
$check('quotes removed', Prompt::clean('"A map of Arcata."'), 'A map of Arcata.');
$check('label removed', Prompt::clean('**Alt text:** A map.'), 'A map.');
$check('label inside quotes', Prompt::clean('"Alt text: A map."'), 'A map.');
$check('label outside quotes', Prompt::clean('Alt text: "A map."'), 'A map.');
$check('quoted words kept', Prompt::clean('"Open" sign beside a "Closed" sign'), '"Open" sign beside a "Closed" sign');
$check('two quoted signs kept', Prompt::clean('"Open" sign beside one saying "Closed"'), '"Open" sign beside one saying "Closed"');
$check('reasoning removed', Prompt::clean("<think>hmm\nmap</think>A map."), 'A map.');
$check('decorative', Prompt::isDecorative('Decorative.'), true);
$check('not decorative', Prompt::isDecorative('Decorative plate with birds'), false);
$check('length has a margin', strpos(Prompt::system('English', 125), 'no more than 106 characters (about 16 words)') !== false, true);

foreach ([
    'lace shawl II.jpg' => 'lace shawl II', 'hat_15_and_parasol_1.JPG' => 'hat 15 and parasol 1',
    'IMG_1234.jpg' => '', 'DSC00012.JPG' => '', 'PXL_20240101_123.jpg' => '', 'scan 004 copy.tif' => '',
    'a3fbe9c0d1e2f3a4b5c6.jpg' => '', '550e8400-e29b-41d4-a716-446655440000.png' => '', '1987.034.002' => '',
    'https://example.org/files/Lace%20shawl.jpg?x=1' => 'Lace shawl', 'https://example.org/iiif/123/full/0/default.jpg' => '',
    'St. Mary Church' => 'St. Mary Church', '帽子.jpg' => '帽子', 'élève.jpg' => 'élève', '' => '',
] as $name => $expected) {
    $check('image name ' . $name, Prompt::imageName((string) $name), $expected);
}
$check('image name sent', strpos(Prompt::user('Fashion plate', '', 'lace shawl', '', ''), 'Image name: lace shawl') !== false, true);
$check('no name, no hint', strpos(Prompt::user('Fashion plate', '', '', '', ''), 'mage name') === false, true);
$check('sent back as not decorative', strpos(Prompt::user('', '', '', Prompt::DECORATIVE, ''), 'not decorative') !== false, true);

echo $failed ? "$failed failed\n" : "All passed\n";
exit($failed ? 1 : 0);
