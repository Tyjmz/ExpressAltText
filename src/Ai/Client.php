<?php
namespace ExpressAltText\Ai;

/**
 * Sends one image, or a short text request, to a provider and returns its text.
 *
 * Plain HTTP through Omeka's own client, so the module has no Composer
 * dependencies. OpenAI, Gemini and local servers share one request format.
 */
class Client
{
    const ENDPOINTS = [
        'openai' => 'https://api.openai.com/v1',
        'gemini' => 'https://generativelanguage.googleapis.com/v1beta/openai',
        'anthropic' => 'https://api.anthropic.com/v1',
    ];

    /** Room for models that think before they answer. Unused tokens cost nothing. */
    const MAX_TOKENS = 4000;

    private $httpFactory;

    /** @param callable $httpFactory Returns a new Laminas\Http\Client. */
    public function __construct(callable $httpFactory)
    {
        $this->httpFactory = $httpFactory;
    }

    /**
     * @param array $config provider, model, key, base_url
     * @param string|null $image Image bytes, or null for a text-only request
     * @return array{text: string, tokens_in: int, tokens_out: int}
     * @throws ProviderException
     */
    public function describe(array $config, string $system, string $user, ?string $image, string $mime = ''): array
    {
        $claude = $config['provider'] === 'anthropic';
        $base = self::ENDPOINTS[$config['provider']] ?? $config['base_url'];
        $response = $this->post(
            $config['provider'],
            rtrim($base, '/') . ($claude ? '/messages' : '/chat/completions'),
            $claude
                ? ['x-api-key' => $config['key'], 'anthropic-version' => '2026-10-21']
                : ($config['key'] !== '' ? ['Authorization' => 'Bearer ' . $config['key']] : []),
            $claude
                ? $this->claudeBody($config['model'], $system, $user, $image, $mime)
                : $this->openAiBody($config['provider'], $config['model'], $system, $user, $image, $mime)
        );
        $result = $claude ? $this->readClaude($response) : $this->readOpenAi($response);
        $result['text'] = Prompt::clean($result['text']);
        if ($result['text'] === '') {
            throw new ProviderException(ProviderException::IMAGE, 'The AI returned no text for this image.');
        }
        return $result;
    }

    private function claudeBody($model, $system, $user, $image, $mime): array
    {
        $body = [
            'model' => $model,
            'max_tokens' => self::MAX_TOKENS,
            'system' => $system,
            'messages' => [['role' => 'user', 'content' => $image === null ? $user : [
                ['type' => 'image', 'source' => [
                    'type' => 'base64', 'media_type' => $mime, 'data' => base64_encode($image),
                ]],
                ['type' => 'text', 'text' => $user],
            ]]],
        ];
        // The 4.5 models do not take this setting.
        if (!preg_match('/-4-5/', $model)) {
            $body['output_config'] = ['effort' => 'low'];
        }
        return $body;
    }

    private function openAiBody($provider, $model, $system, $user, $image, $mime): array
    {
        return [
            'model' => $model,
            // OpenAI's newer models only accept the longer name; local servers know the older one.
            ($provider === 'openai' ? 'max_completion_tokens' : 'max_tokens') => self::MAX_TOKENS,
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $image === null ? $user : [
                    ['type' => 'text', 'text' => $user],
                    ['type' => 'image_url', 'image_url' => [
                        'url' => 'data:' . $mime . ';base64,' . base64_encode($image),
                    ]],
                ]],
            ],
        ];
    }

    private function readClaude(array $data): array
    {
        $stop = $data['stop_reason'] ?? '';
        if ($stop === 'refusal') {
            throw new ProviderException(ProviderException::IMAGE, 'The AI declined to describe this image.');
        }
        if ($stop === 'max_tokens') {
            throw new ProviderException(ProviderException::IMAGE, 'The AI answer was cut off.');
        }
        $text = '';
        foreach ($data['content'] ?? [] as $block) {
            if (($block['type'] ?? '') === 'text') {
                $text .= $block['text'];
            }
        }
        return [
            'text' => $text,
            'tokens_in' => (int) ($data['usage']['input_tokens'] ?? 0),
            'tokens_out' => (int) ($data['usage']['output_tokens'] ?? 0),
        ];
    }

    private function readOpenAi(array $data): array
    {
        $choice = $data['choices'][0] ?? [];
        $stop = $choice['finish_reason'] ?? '';
        if ($stop === 'content_filter' || !empty($choice['message']['refusal'])) {
            throw new ProviderException(ProviderException::IMAGE, 'The AI declined to describe this image.');
        }
        if ($stop === 'length') {
            throw new ProviderException(ProviderException::IMAGE, 'The AI answer was cut off.');
        }
        $text = $choice['message']['content'] ?? '';
        return [
            'text' => is_string($text) ? $text : '',
            'tokens_in' => (int) ($data['usage']['prompt_tokens'] ?? 0),
            'tokens_out' => (int) ($data['usage']['completion_tokens'] ?? 0),
        ];
    }

    private function post(string $provider, string $url, array $headers, array $body): array
    {
        $client = ($this->httpFactory)();
        // No redirects: the key must not travel to another address.
        $client->setOptions(['timeout' => $provider === 'local' ? 300 : 120, 'maxredirects' => 0]);
        $client->setUri($url);
        $client->setMethod('POST');
        $client->setHeaders($headers + ['Content-Type' => 'application/json', 'Accept' => 'application/json']);
        $client->setRawBody(json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES));
        try {
            $response = $client->send();
        } catch (\Throwable $e) {
            throw new ProviderException(ProviderException::TRANSIENT, 'Could not reach the AI: ' . $e->getMessage());
        }
        $status = $response->getStatusCode();
        if ($status >= 300 && $status < 400) {
            throw new ProviderException(ProviderException::CONFIG, 'The AI address answered with a redirect (HTTP ' . $status . ').');
        }
        if ($status !== 200) {
            $retry = $response->getHeaders()->get('Retry-After');
            throw ErrorClassifier::classify($provider, $status, $response->getBody(),
                $retry && method_exists($retry, 'getFieldValue') ? $retry->getFieldValue() : null);
        }
        $data = json_decode($response->getBody(), true);
        if (!is_array($data)) {
            throw new ProviderException(ProviderException::CONFIG, 'The AI address did not return JSON. Check the server address.');
        }
        return $data;
    }
}
