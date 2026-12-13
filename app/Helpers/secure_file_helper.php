<?php

/**
 * Secure File Helper
 * Atomic writes for secrets and settings kept in writable/.
 */

if (! function_exists('secure_write')) {
    /**
     * Writes a secret atomically: the directory is 0700, the temp file is chmod 0600
     * before the secret goes in, then it is renamed over the target.
     */
    function secure_write(string $path, string $contents): void
    {
        $dir = dirname($path);

        if (! is_dir($dir) && ! @mkdir($dir, 0700, true)) {
            throw new RuntimeException('The credentials folder could not be created.');
        }

        $tmp = $path . '.tmp';

        if (@file_put_contents($tmp, '') === false) {
            throw new RuntimeException('The credential file could not be created.');
        }

        @chmod($tmp, 0600); // no-op on Windows, where writable/ is protected by folder ACLs and .htaccess

        if (@file_put_contents($tmp, $contents, LOCK_EX) === false || ! @rename($tmp, $path)) {
            @unlink($tmp);

            throw new RuntimeException('The credential file could not be written.');
        }
    }
}

if (! function_exists('json_file_read')) {
    /** Decoded JSON object from a file; missing or corrupt files give an empty array (fail safe). */
    function json_file_read(string $path): array
    {
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($data) ? $data : [];
    }
}

if (! function_exists('json_file_write')) {
    /** Writes JSON atomically (temp file + rename), so a crash never leaves half a document. */
    function json_file_write(string $path, array $data): void
    {
        $tmp = $path . '.tmp';

        if (@file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX) === false || ! @rename($tmp, $path)) {
            @unlink($tmp);

            throw new RuntimeException('The settings file could not be written.');
        }
    }
}
