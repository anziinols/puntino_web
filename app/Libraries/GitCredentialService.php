<?php

namespace App\Libraries;

use RuntimeException;

/**
 * GitHub username + token for a private HTTPS remote, stored in the format of
 * Git's "store" helper at writable/credentials/git-https. Never stored in the
 * database, the repository or .env, and never sent back to the browser.
 */
class GitCredentialService
{
    public const HOST = 'github.com';

    private string $path;

    public function __construct(?string $path = null)
    {
        helper('secure_file');
        $this->path = $path ?? WRITEPATH . 'credentials' . DIRECTORY_SEPARATOR . 'git-https';
    }

    public function path(): string
    {
        return $this->path;
    }

    public function exists(): bool
    {
        return is_file($this->path);
    }

    /** Username and saved time only — the token is never read back. */
    public function read(): ?array
    {
        if (! $this->exists()) {
            return null;
        }

        $line = trim((string) file_get_contents($this->path));
        $user = preg_match('#^https://([^:]+):#', $line, $m) ? rawurldecode($m[1]) : '';

        return ['username' => $user, 'savedAt' => filemtime($this->path)];
    }

    /** @return list<string> validation errors */
    public function validate(string $username, string $token): array
    {
        $errors = [];

        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{0,38}$/', $username)) {
            $errors[] = 'Enter a valid GitHub username (letters, digits and hyphens, up to 39 characters).';
        }

        if (! preg_match('/^[A-Za-z0-9_]{20,255}$/', $token)) {
            $errors[] = 'Enter a valid token. GitHub tokens start with github_pat_ or ghp_.';
        }

        return $errors;
    }

    public function save(string $username, string $token): void
    {
        secure_write($this->path, 'https://' . rawurlencode($username) . ':' . $token . '@' . self::HOST . "\n");
    }

    public function forget(): void
    {
        if ($this->exists() && ! @unlink($this->path)) {
            throw new RuntimeException('The credential file could not be deleted.');
        }
    }
}
