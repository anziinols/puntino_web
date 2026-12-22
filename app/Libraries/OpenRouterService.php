<?php

namespace App\Libraries;

use CodeIgniter\HTTP\ResponseInterface;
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
    /** Seconds to wait before trying again after a dropped connection. */
    protected int $retryDelay = 1;

    public function __construct(
        private OpenRouterKeyService $keys,
        private AiSettingsService $settings,
    ) {
    }

    /**
     * Model catalogue, sorted by name: text (chat) models plus decision models such as TypeSafe Jev.
     * OpenRouter's /models lists text models only; decision models need ?output_modalities=decisions.
     * Each entry has 'type' => 'text' | 'decision'. The key is optional for these endpoints.
     */
    public function models(): array
    {
        $key  = $this->keys->key();
        $text = $this->request('GET', 'models', $key, null, false)['data'] ?? [];
        $decision = array_filter(
            $this->request('GET', 'models?output_modalities=decisions', $key, null, false)['data'] ?? [],
            static fn ($m) => self::answersDecisions($m),
        );
        $models = [];

        foreach ([...array_map(static fn ($m) => [$m, 'text'], $text), ...array_map(static fn ($m) => [$m, 'decision'], $decision)] as [$m, $type]) {
            $id = (string) ($m['id'] ?? '');

            if ($id === '' || strlen($id) > 200 || ! preg_match(AiSettingsService::MODEL_PATTERN, $id) || isset($models[$id])) {
                continue;
            }

            $models[$id] = [
                'id'               => $id,
                'type'             => $type,
                'name'             => mb_substr((string) ($m['name'] ?? $id), 0, 150),
                'context_length'   => (int) ($m['context_length'] ?? 0),
                'prompt_price'     => self::price($m['pricing']['prompt'] ?? null),
                'completion_price' => self::price($m['pricing']['completion'] ?? null),
                'input_modalities' => array_values(array_filter((array) ($m['architecture']['input_modalities'] ?? []), 'is_string')),
            ];
        }

        $models = array_values($models);
        usort($models, static fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return $models;
    }

    /**
     * True for a decision model that serves the Decisions API. Some serve only /api/alpha/extractions; the decisions
     * endpoint moved from /api/alpha/decisions to /api/v1/decisions, so any path ending in /decisions counts.
     * A model that lists no endpoints is kept.
     */
    public static function answersDecisions(array $model): bool
    {
        if (! isset($model['endpoints'])) {
            return true;
        }

        foreach ((array) $model['endpoints'] as $endpoint) {
            if (is_string($endpoint) && preg_match('#/decisions/?$#', $endpoint)) {
                return true;
            }
        }

        return false;
    }

    /** Usage and limit for a key (the saved one when $key is null). Used to verify a key before saving. */
    public function keyInfo(?string $key = null): array
    {
        return $this->request('GET', 'key', $key ?? $this->keys->key())['data'] ?? [];
    }

    /**
     * @return array{content: string, toolCalls: list<array>, finish: string, reasoning: string, model: string, usage: array, id: string}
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
            'toolCalls' => is_array($choice['message']['tool_calls'] ?? null) ? $choice['message']['tool_calls'] : [], // when 'tools' were sent
            'finish'  => (string) ($choice['finish_reason'] ?? ''),
            'reasoning' => (string) ($choice['message']['reasoning'] ?? ''),
            'model'   => (string) ($data['model'] ?? $model),
            'usage'   => (array) ($data['usage'] ?? []),
            'id'      => (string) ($data['id'] ?? ''),
        ];
    }

    /**
     * A chat whose answer must be one JSON object. OpenRouter is asked for JSON mode and to repair small syntax slips.
     * An answer that still cannot be read is asked for once more, with double the room if it was cut off. No second
     * request after a slow first one: the browser would give up waiting.
     *
     * @return array the chat() reply (usage summed over both requests) plus 'data' => ?array, null when unreadable
     */
    public function chatJson(string $feature, array $messages, array $options = []): array
    {
        $json    = ['response_format' => ['type' => 'json_object'], 'plugins' => [['id' => 'response-healing']]];
        $started = microtime(true);

        try {
            $reply = $this->chat($feature, $messages, $options + $json);
        } catch (RuntimeException $e) {
            if ($e->getCode() !== 400) {
                throw $e;
            }
            $json  = []; // this model does not take JSON mode: the prompt still asks for JSON
            $reply = $this->chat($feature, $messages, $options);
        }

        $data = self::jsonObject($reply['content']);

        if ($data === null && microtime(true) - $started < 60) {
            log_message('warning', 'AI {feature}: unreadable reply from {model} (finish: {finish}, content {len} chars, reasoning {rlen} chars), asking again: {preview} … {tail}', [
                'feature' => $feature, 'model' => $reply['model'], 'finish' => $reply['finish'] ?: '?', 'len' => strlen($reply['content']),
                'rlen' => strlen($reply['reasoning']), 'preview' => mb_substr($reply['content'], 0, 400), 'tail' => mb_substr($reply['content'], -200),
            ]);

            if ($reply['finish'] === 'length' && isset($options['max_tokens'])) {
                $options['max_tokens'] *= 2;
            }

            $first = $reply['usage'];
            $reply = $this->chat($feature, $messages, $options + $json);
            $data  = self::jsonObject($reply['content']);

            foreach (['total_tokens', 'cost'] as $k) {
                if (isset($first[$k])) {
                    $reply['usage'][$k] = ($reply['usage'][$k] ?? 0) + $first[$k];
                }
            }
        }

        return $reply + ['data' => $data];
    }

    /** LLMs sometimes wrap JSON in prose or fences: take the first { to the last }. */
    private static function jsonObject(string $content): ?array
    {
        $start = strpos($content, '{');
        $end   = strrpos($content, '}');
        $data  = ($start !== false && $end > $start)
            ? json_decode(substr($content, $start, $end - $start + 1), true, 512, JSON_INVALID_UTF8_SUBSTITUTE)
            : null;

        return is_array($data) ? $data : null;
    }

    /**
     * One call to the Decisions API with a decision model (e.g. TypeSafe Jev). The model answers typed
     * questions (choice, noul, score) about $state with probabilities, not text.
     *
     * @param array $questions keyed by name, e.g. ['winner' => ['type' => 'choice', 'instructions' => ..., 'criteria' => [...]]]
     *
     * @return array{answers: array, model: string, usage: array, id: string}
     */
    public function decide(string $feature, array $state, array $questions): array
    {
        $model = $this->settings->modelFor($feature);

        if ($model === null) {
            throw new RuntimeException('No decision model is chosen yet. An admin can pick one under System → AI.');
        }

        $data = $this->request('POST', config('Ai')->decisionsUrl, $this->keys->key(), ['model' => $model, 'state' => $state, 'questions' => $questions]);

        if (! is_array($data['answers'] ?? null)) {
            throw new RuntimeException('The decision model returned no answers.');
        }

        return [
            'answers' => $data['answers'],
            'model'   => (string) ($data['model'] ?? $model),
            'usage'   => (array) ($data['usage'] ?? []),
            'id'      => (string) ($data['id'] ?? ''),
        ];
    }

    /** $path is relative to Config\Ai::$baseUrl, or an absolute URL. */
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

        $options = ['headers' => $headers, 'timeout' => $config->timeout, 'connect_timeout' => $config->connectTimeout, 'http_errors' => false];

        if ($body !== null) {
            $options['json'] = $body;
        }

        for ($attempt = 1; ; $attempt++) {
            $started = microtime(true);

            try {
                $response = $this->send($method, $path, $options);
                break;
            } catch (Throwable $e) {
                $seconds = round(microtime(true) - $started, 1);
                log_message('error', 'OpenRouter request failed: {msg} (attempt {n}, after {s}s)', ['msg' => $e->getMessage(), 'n' => $attempt, 's' => $seconds]);

                // Connected, but no answer in time: the model is slow, so asking again would only cost more
                if (str_contains($e->getMessage(), 'Operation timed out')) {
                    throw new RuntimeException("The AI model did not answer within {$config->timeout} seconds. Try again, or choose a faster model under System → AI.");
                }

                // Dropped or refused connections are usually brief. A late drop is not repeated: the model may have run already
                if ($attempt >= 3 || $seconds > 20) {
                    throw new RuntimeException('OpenRouter could not be reached. Check the server\'s internet connection and try again.');
                }

                sleep($this->retryDelay);
            }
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
        }, $status);
    }

    /** One HTTP request. Throws when the connection fails. */
    protected function send(string $method, string $path, array $options): ResponseInterface
    {
        return Services::curlrequest(['baseURI' => config('Ai')->baseUrl], null, null, false)->request($method, $path, $options);
    }

    /** Price per token, or null for variable pricing (-1) or a missing value. */
    private static function price($value): ?float
    {
        return is_numeric($value) && (float) $value >= 0 ? (float) $value : null;
    }
}
