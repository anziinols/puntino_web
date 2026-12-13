<?php

namespace App\Libraries;

use Config\Services;
use RuntimeException;
use Throwable;

/**
 * The only class that talks to OpenRouter. Feature code never names a model:
 *
 *     service('openRouter')->chat('my_feature', $messages);
 *
 * Every failure is a RuntimeException whose message is safe to show; the key
 * never appears in it.
 */
class OpenRouterService
{
    public function __construct(
        private OpenRouterKeyService $keys,
        private AiSettingsService $settings,
    ) {
    }

    /** Text model catalogue, sorted by name. The key is optional for this endpoint. */
    public function models(): array
    {
        $data   = $this->request('GET', 'models', $this->keys->key(), null, false);
        $models = [];

        foreach ($data['data'] ?? [] as $m) {
            $id = (string) ($m['id'] ?? '');

            if ($id === '' || strlen($id) > 200 || ! preg_match(AiSettingsService::MODEL_PATTERN, $id)) {
                continue;
            }

            $models[] = [
                'id'               => $id,
                'name'             => mb_substr((string) ($m['name'] ?? $id), 0, 150),
                'context_length'   => (int) ($m['context_length'] ?? 0),
                'prompt_price'     => self::price($m['pricing']['prompt'] ?? null),
                'completion_price' => self::price($m['pricing']['completion'] ?? null),
                'input_modalities' => array_values(array_filter((array) ($m['architecture']['input_modalities'] ?? []), 'is_string')),
            ];
        }

        usort($models, static fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return $models;
    }

    /** Usage and limit for a key (the saved one when $key is null). Used to verify a key before saving. */
    public function keyInfo(?string $key = null): array
    {
        return $this->request('GET', 'key', $key ?? $this->keys->key())['data'] ?? [];
    }

    /**
     * @return array{content: string, model: string, usage: array, id: string}
     */
    public function chat(string $feature, array $messages, array $options = []): array
    {
        $model = $this->settings->modelFor($feature);

        if ($model === null) {
            throw new RuntimeException('No AI model is chosen yet. An admin can pick one under System → AI.');
        }

        $data   = $this->request('POST', 'chat/completions', $this->keys->key(), ['model' => $model, 'messages' => $messages] + $options);
        $choice = $data['choices'][0] ?? [];

        if (isset($choice['error'])) {
            throw new RuntimeException('The model returned an error: ' . mb_substr((string) ($choice['error']['message'] ?? 'unknown'), 0, 300));
        }

        return [
            'content' => (string) ($choice['message']['content'] ?? ''),
            'finish'  => (string) ($choice['finish_reason'] ?? ''),
            'reasoning' => (string) ($choice['message']['reasoning'] ?? ''),
            'model'   => (string) ($data['model'] ?? $model),
            'usage'   => (array) ($data['usage'] ?? []),
            'id'      => (string) ($data['id'] ?? ''),
        ];
    }

    private function request(string $method, string $path, ?string $key, ?array $body = null, bool $keyRequired = true): array
    {
        if ($keyRequired && $key === null) {
            throw new RuntimeException('No OpenRouter API key is saved yet.');
        }

        $config  = config('Ai');
        $headers = [
            'Accept'             => 'application/json',
            'HTTP-Referer'       => base_url(),
            'X-OpenRouter-Title' => $config->appTitle,
        ];

        if ($key !== null) {
            $headers['Authorization'] = 'Bearer ' . $key;
        }

        $options = ['headers' => $headers, 'timeout' => $config->timeout, 'http_errors' => false];

        if ($body !== null) {
            $options['json'] = $body;
        }

        try {
            $client   = Services::curlrequest(['baseURI' => $config->baseUrl], null, null, false);
            $response = $client->request($method, $path, $options);
        } catch (Throwable $e) {
            log_message('error', 'OpenRouter request failed: {msg}', ['msg' => $e->getMessage()]);

            throw new RuntimeException('OpenRouter could not be reached. Check the server\'s internet connection and try again.');
        }

        $status = $response->getStatusCode();
        $data   = json_decode($response->getBody(), true);

        if ($status >= 200 && $status < 300 && is_array($data)) {
            return $data;
        }

        throw new RuntimeException(match ($status) {
            401     => 'OpenRouter rejected the API key. Check it on openrouter.ai and save it again.',
            402     => 'The OpenRouter account has no credits left. Add credits on openrouter.ai.',
            429     => 'OpenRouter rate limit reached. Wait a minute and try again.',
            default => "OpenRouter error (HTTP {$status}): " . mb_substr((string) ($data['error']['message'] ?? 'unexpected response'), 0, 300),
        });
    }

    /** Price per token, or null for variable pricing (-1) or a missing value. */
    private static function price($value): ?float
    {
        return is_numeric($value) && (float) $value >= 0 ? (float) $value : null;
    }
}
