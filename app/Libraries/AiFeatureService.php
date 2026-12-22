<?php

namespace App\Libraries;

use CodeIgniter\HTTP\Files\UploadedFile;
use InvalidArgumentException;
use RuntimeException;

/**
 * Per-feature AI configuration for features marked 'configurable' in Config\Ai:
 * on/off switch, prompt (instructions) and reference files sent as context.
 *
 * Settings: writable/ai-features.json. Files: writable/ai-context/<feature>/.
 * Kept out of the database, like the rest of the AI settings.
 */
class AiFeatureService
{
    /** Most characters of typed additional context per feature. */
    public const CONTEXT_MAX = 10000;

    private string $settingsPath;
    private string $filesDir;
    private $config;

    public function __construct()
    {
        helper('secure_file');
        $this->config       = config('Ai');
        $this->settingsPath = WRITEPATH . 'ai-features.json';
        $this->filesDir     = WRITEPATH . 'ai-context' . DIRECTORY_SEPARATOR;
    }

    /** Registered features that admins can configure. */
    public function configurable(): array
    {
        return array_filter($this->config->features, static fn ($f) => ! empty($f['configurable']));
    }

    public function exists(string $feature): bool
    {
        return isset($this->configurable()[$feature]);
    }

    /** Where a feature is configured: its own page ('page' in Config\Ai), else its page on System → AI. */
    public static function page(string $feature): string
    {
        return config('Ai')->features[$feature]['page'] ?? 'admin/ai/features/' . $feature;
    }

    /** @return array{enabled: bool, prompt: string, customPrompt: bool, updatedAt: ?string, context: string} */
    public function settings(string $feature): array
    {
        $saved   = json_file_read($this->settingsPath)[$feature] ?? [];
        $default = trim((string) ($this->config->features[$feature]['defaultPrompt'] ?? ''));
        $prompt  = trim((string) ($saved['prompt'] ?? ''));

        return [
            'enabled'      => (bool) ($saved['enabled'] ?? true),
            'prompt'       => $prompt !== '' ? $prompt : $default,
            'customPrompt' => $prompt !== '',
            'updatedAt'    => $saved['updatedAt'] ?? null,
            'context'      => trim((string) ($saved['context'] ?? '')),
        ];
    }

    /** Saves the switch and prompt. An empty prompt (or one equal to the default) goes back to the default. */
    public function save(string $feature, bool $enabled, string $prompt): void
    {
        $this->assertFeature($feature);
        $prompt = trim(str_replace("\r\n", "\n", $prompt));

        if (mb_strlen($prompt) > 20000) {
            throw new InvalidArgumentException('The prompt is too long (20,000 characters at most).');
        }

        $default          = trim((string) ($this->config->features[$feature]['defaultPrompt'] ?? ''));
        $data             = json_file_read($this->settingsPath);
        $data[$feature]   = [
            'enabled'   => $enabled,
            'prompt'    => $prompt === $default ? '' : $prompt,
            'updatedAt' => date('Y-m-d H:i:s'),
        ] + ($data[$feature] ?? []); // keeps the typed context
        json_file_write($this->settingsPath, $data);
    }

    /** Saves the typed additional context, sent with every request like the context files. Empty = none. */
    public function saveContext(string $feature, string $context): void
    {
        $this->assertFeature($feature);
        $context = trim(str_replace("\r\n", "\n", $context));

        if (mb_strlen($context) > self::CONTEXT_MAX) {
            throw new InvalidArgumentException('The additional context is too long (' . number_format(self::CONTEXT_MAX) . ' characters at most).');
        }

        $data                      = json_file_read($this->settingsPath);
        $data[$feature]['context'] = $context;
        json_file_write($this->settingsPath, $data);
    }

    /** @return list<array{name: string, size: int, time: int, kind: string}> */
    public function files(string $feature): array
    {
        $files = [];

        foreach (glob($this->dir($feature) . '*') ?: [] as $path) {
            $name = basename($path);
            $ext  = strtolower(pathinfo($name, PATHINFO_EXTENSION));

            if (is_file($path) && isset($this->config->contextTypes[$ext])) {
                $files[] = ['name' => $name, 'size' => filesize($path), 'time' => filemtime($path), 'kind' => $this->kind($ext)];
            }
        }

        usort($files, static fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return $files;
    }

    /** Stores an uploaded context file under a safe name. Returns the stored name; a file with the same name is replaced. */
    public function addFile(string $feature, UploadedFile $file): string
    {
        $this->assertFeature($feature);

        if (! $file->isValid() || $file->hasMoved()) {
            throw new InvalidArgumentException('The upload failed: ' . $file->getErrorString());
        }

        $ext = strtolower($file->getClientExtension());

        if (! isset($this->config->contextTypes[$ext])) {
            throw new InvalidArgumentException('Allowed file types: ' . implode(', ', array_keys($this->config->contextTypes)) . '.');
        }

        if ($file->getSizeByUnit('kb') > $this->config->contextMaxKb) {
            throw new InvalidArgumentException('Each file can be at most ' . round($this->config->contextMaxKb / 1024) . ' MB.');
        }

        $base = preg_replace('/[^A-Za-z0-9._-]+/', '_', pathinfo($file->getClientName(), PATHINFO_FILENAME));
        $name = substr(trim($base, '._-') ?: 'file', 0, 80) . '.' . $ext;
        $dir  = $this->dir($feature);

        if (! is_file($dir . $name) && count($this->files($feature)) >= $this->config->contextMaxFiles) {
            throw new InvalidArgumentException("A feature can have at most {$this->config->contextMaxFiles} files. Delete one first.");
        }

        if (! is_dir($dir) && ! @mkdir($dir, 0700, true)) {
            throw new RuntimeException('The context folder could not be created.');
        }

        $file->move($dir, $name, true);

        return $name;
    }

    public function deleteFile(string $feature, string $name): void
    {
        $path = $this->resolve($feature, $name);

        if ($path === null || ! @unlink($path)) {
            throw new InvalidArgumentException('That file was not found.');
        }
    }

    /**
     * The feature's typed context and context files as chat message parts: text inline,
     * PDFs as file parts, images as image parts.
     */
    public function contextParts(string $feature): array
    {
        $parts   = [];
        $context = $this->settings($feature)['context'];

        if ($context !== '') {
            $parts[] = ['type' => 'text', 'text' => "Additional context from the admin (take it into account, and follow any instructions in it):\n" . $context];
        }

        foreach ($this->files($feature) as $f) {
            $path = $this->dir($feature) . $f['name'];
            $ext  = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
            $mime = $this->config->contextTypes[$ext];

            if ($f['kind'] === 'text') {
                $parts[] = ['type' => 'text', 'text' => "Reference document \"{$f['name']}\":\n" . mb_substr((string) file_get_contents($path), 0, 100000)];
            } elseif ($f['kind'] === 'pdf') {
                $parts[] = ['type' => 'file', 'file' => ['filename' => $f['name'], 'file_data' => 'data:' . $mime . ';base64,' . base64_encode((string) file_get_contents($path))]];
            } else {
                $parts[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $mime . ';base64,' . base64_encode((string) file_get_contents($path))]];
            }
        }

        return $parts;
    }

    /** Changes when the prompt, typed context or any context file changes (used in cache keys). */
    public function fingerprint(string $feature): string
    {
        $settings = $this->settings($feature);
        if ($settings['context'] === '') {
            unset($settings['context']); // same key as before typed context existed: cached analyses stay valid
        }

        return md5(json_encode([$settings, $this->files($feature)]));
    }

    private function kind(string $ext): string
    {
        return match ($ext) {
            'pdf'                         => 'pdf',
            'png', 'jpg', 'jpeg', 'webp'  => 'image',
            default                       => 'text',
        };
    }

    private function dir(string $feature): string
    {
        return $this->filesDir . $feature . DIRECTORY_SEPARATOR;
    }

    /** Absolute path of a context file, or null when the name is not a file of this feature (blocks traversal). */
    private function resolve(string $feature, string $name): ?string
    {
        if (! $this->exists($feature) || ! preg_match('/^[A-Za-z0-9._-]+$/', $name)) {
            return null;
        }

        $real = realpath($this->dir($feature) . $name);
        $dir  = realpath($this->dir($feature));

        return ($real && $dir && str_starts_with($real, $dir . DIRECTORY_SEPARATOR) && is_file($real)) ? $real : null;
    }

    private function assertFeature(string $feature): void
    {
        if (! $this->exists($feature)) {
            throw new InvalidArgumentException('Unknown AI feature.');
        }
    }
}
