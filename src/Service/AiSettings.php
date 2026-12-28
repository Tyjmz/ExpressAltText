<?php
namespace ExpressAltText\Service;

/**
 * The AI provider settings, with API keys optionally read from
 * Omeka's config/local.config.php instead of the database.
 */
class AiSettings
{
    const KEY = 'express_alt_text_ai';

    /** Free choices first: most users are libraries and museums. */
    const PROVIDERS = [
        'local' => ['label' => 'Local model (Ollama, LM Studio or similar)', 'cost' => 'Free', 'model' => 'gemma4'],
        'gemini' => ['label' => 'Gemini (Google)', 'cost' => 'Free daily allowance, or paid', 'model' => 'gemini-3.5-flash-lite'],
        'openai' => ['label' => 'ChatGPT (OpenAI)', 'cost' => 'Paid', 'model' => 'gpt-6-luna'],
        'anthropic' => ['label' => 'Claude (Anthropic)', 'cost' => 'Paid', 'model' => 'claude-haiku-5-5'],
    ];

    private $settings;
    private $configKeys;

    public function __construct($settings, array $configKeys)
    {
        $this->settings = $settings;
        $this->configKeys = $configKeys;
    }

    public function all(): array
    {
        $saved = $this->settings->get(self::KEY, []);
        $saved = is_array($saved) ? $saved : [];
        $all = $saved + [
            'provider' => '',
            'models' => [],
            'keys' => [],
            'base_url' => 'http://localhost:11434/v1',
            'language' => 'English',
            'max_chars' => 125,
            'house_rules' => '',
        ];
        foreach (self::PROVIDERS as $id => $provider) {
            $all['models'][$id] = $all['models'][$id] ?? $provider['model'];
            $all['keys'][$id] = $all['keys'][$id] ?? '';
        }
        return $all;
    }

    public function save(array $values): void
    {
        $this->settings->set(self::KEY, $values);
    }

    public function keyIsInConfigFile(string $provider): bool
    {
        return !empty($this->configKeys[$provider]);
    }

    public function key(string $provider): string
    {
        return trim((string) ($this->keyIsInConfigFile($provider)
            ? $this->configKeys[$provider]
            : $this->all()['keys'][$provider] ?? ''));
    }

    /** Connection details for one provider. */
    public function connection(string $provider, ?string $model = null): array
    {
        $all = $this->all();
        return [
            'provider' => $provider,
            'model' => $model ?? $all['models'][$provider],
            'key' => $this->key($provider),
            'base_url' => $all['base_url'],
        ];
    }

    public function isReady(): bool
    {
        $all = $this->all();
        $provider = $all['provider'];
        return isset(self::PROVIDERS[$provider])
            && $all['models'][$provider] !== ''
            && ($provider === 'local' || $this->key($provider) !== '');
    }
}
