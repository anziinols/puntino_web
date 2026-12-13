<?php

namespace App\Libraries;

use RuntimeException;

/**
 * OpenRouter API key, stored in writable/credentials/openrouter-key — outside
 * the database (so a dump or restore never carries it) and outside git.
 * Write-only from the UI: the key is never rendered, logged or returned.
 */
class OpenRouterKeyService
{
    public const PATTERN = '/^sk-or-[A-Za-z0-9_-]{16,200}$/';

    private string $path;

    public function __construct(?string $path = null)
    {
        helper('secure_file');
        $this->path = $path ?? WRITEPATH . 'credentials' . DIRECTORY_SEPARATOR . 'openrouter-key';
    }

    /** The saved key, or null when none is saved or the file is not a valid key. */
    public function key(): ?string
    {
        $key = is_file($this->path) ? trim((string) file_get_contents($this->path)) : '';

        return preg_match(self::PATTERN, $key) ? $key : null;
    }

    public function exists(): bool
    {
        return $this->key() !== null;
    }

    public function savedAt(): ?int
    {
        return $this->exists() ? filemtime($this->path) : null;
    }

    /** Error message for a malformed key, or null when the format is valid. */
    public function validate(string $key): ?string
    {
        return preg_match(self::PATTERN, $key) ? null : 'That does not look like an OpenRouter key. It starts with "sk-or-".';
    }

    public function save(string $key): void
    {
        secure_write($this->path, $key . "\n");
    }

    public function forget(): void
    {
        if (is_file($this->path) && ! @unlink($this->path)) {
            throw new RuntimeException('The key file could not be deleted.');
        }
    }
}
