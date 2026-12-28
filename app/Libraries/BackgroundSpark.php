<?php

namespace App\Libraries;

use RuntimeException;

/**
 * Starts a spark command in a detached background process, so a web request can hand off long work (several AI
 * calls) and return at once. Output goes to writable/logs/spark-<command>.log.
 */
class BackgroundSpark
{
    /**
     * @param string       $command spark command name, e.g. patterns:build
     * @param list<string> $args    plain options such as --days=3 (letters, digits, - = : only)
     */
    public static function start(string $command, array $args = []): void
    {
        foreach ([$command, ...$args] as $part) {
            if (! preg_match('/^[A-Za-z0-9:=_-]+$/', $part)) {
                throw new RuntimeException('Unsafe background command argument.');
            }
        }

        $php   = self::phpBinary();
        $spark = ROOTPATH . 'spark';
        $log   = WRITEPATH . 'logs' . DIRECTORY_SEPARATOR . 'spark-' . str_replace(':', '-', $command) . '.log';
        $tail  = implode(' ', [$command, ...$args]);

        if (DIRECTORY_SEPARATOR === '\\') {
            // "start /B" detaches from this request; the empty "" is start's window title
            $line   = 'start "" /B ' . escapeshellarg($php) . ' ' . escapeshellarg($spark) . ' ' . $tail . ' >> ' . escapeshellarg($log) . ' 2>&1';
            $handle = popen('cmd /C "' . $line . '"', 'r');
        } else {
            $line   = 'cd ' . escapeshellarg(ROOTPATH) . ' && nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($spark) . ' ' . $tail
                . ' >> ' . escapeshellarg($log) . ' 2>&1 &';
            $handle = popen($line, 'r');
        }

        if ($handle === false) {
            throw new RuntimeException('Could not start the background process (popen failed).');
        }
        pclose($handle);
    }

    /** The PHP CLI: Config\Ai::$phpBinary, else the running PHP when it is the CLI, else XAMPP's php next to Apache, else "php". */
    public static function phpBinary(): string
    {
        $configured = trim(config('Ai')->phpBinary);
        if ($configured !== '') {
            return $configured;
        }

        if (PHP_BINARY !== '' && preg_match('/^php[\d.]*(\.exe)?$/i', basename(PHP_BINARY))) {
            return PHP_BINARY;
        }

        // mod_php: PHP_BINARY is httpd(.exe), e.g. C:\xampp\apache\bin\httpd.exe → C:\xampp\php\php.exe
        $xampp = dirname(PHP_BINARY, 3) . DIRECTORY_SEPARATOR . 'php' . DIRECTORY_SEPARATOR . (DIRECTORY_SEPARATOR === '\\' ? 'php.exe' : 'php');
        if (PHP_BINARY !== '' && is_file($xampp)) {
            return $xampp;
        }

        if (PHP_BINDIR !== '' && is_file($bin = PHP_BINDIR . DIRECTORY_SEPARATOR . (DIRECTORY_SEPARATOR === '\\' ? 'php.exe' : 'php'))) {
            return $bin;
        }

        return 'php';
    }
}
