<?php

namespace App\Libraries;

use Config\Database;
use RuntimeException;
use Throwable;

/**
 * Full SQL backups of the default database into writable/backups.
 *
 * Tries mysqldump first (password passed via MYSQL_PWD, never on the command
 * line) and falls back to a streamed PHP dump (tables, views and rows; no
 * routines or triggers). Writes to a .part file and renames only when complete.
 *
 * The runs of the dogs are left out, only their empty table is in it: they are many
 * times larger than all the rest, and their source does not allow passing them on.
 * After a restore they are loaded again with php spark dogs:load (DogHistory).
 */
class DbBackupService
{
    public const FILE_PATTERN = '/^[A-Za-z0-9_-]+-backup-\d{4}-\d{2}-\d{2}_\d{6}\.sql$/';

    /** Tables that are in a backup without their rows. */
    private const WITHOUT_ROWS = ['dog_runs'];

    private string $dir;

    /** @param string|null $dir the backup folder, with a trailing separator; null = writable/backups */
    public function __construct(?string $dir = null)
    {
        $this->dir = $dir ?? WRITEPATH . 'backups' . DIRECTORY_SEPARATOR;
    }

    /** @return array{file: string, size: int, size_human: string, method: string} */
    public function backup(): array
    {
        if (! is_dir($this->dir) && ! @mkdir($this->dir, 0700, true)) {
            throw new RuntimeException('The backup folder could not be created.');
        }

        $db   = Database::connect();
        $name = preg_replace('/[^A-Za-z0-9_-]/', '_', $db->getDatabase()) . '-backup-' . date('Y-m-d_His') . '.sql';
        $path = $this->dir . $name;
        $part = $path . '.part';

        if (is_file($path)) {
            throw new RuntimeException('A backup with this name already exists. Wait a second and try again.');
        }

        $method = $this->mysqldump($db, $part) ? 'mysqldump' : 'php';

        if ($method === 'php') {
            $this->phpDump($db, $part);
        }

        if (! is_file($part) || filesize($part) === 0) {
            @unlink($part);

            throw new RuntimeException('The backup file is empty.');
        }

        rename($part, $path);
        $this->prune();

        $size = filesize($path);

        return ['file' => $name, 'size' => $size, 'size_human' => self::humanSize($size), 'method' => $method];
    }

    /** Backups on disk, newest first. */
    public function list(): array
    {
        $files = [];

        foreach (glob($this->dir . '*.sql') ?: [] as $path) {
            if (preg_match(self::FILE_PATTERN, basename($path))) {
                $size    = filesize($path);
                $files[] = ['file' => basename($path), 'size' => $size, 'size_human' => self::humanSize($size), 'time' => filemtime($path)];
            }
        }

        usort($files, static fn ($a, $b) => strcmp($b['file'], $a['file']));

        return $files;
    }

    /** Absolute path of a backup, or null when the name is not a backup inside the folder (blocks traversal). */
    public function resolveFile(string $name): ?string
    {
        if (! preg_match(self::FILE_PATTERN, $name)) {
            return null;
        }

        $real = realpath($this->dir . $name);
        $dir  = realpath($this->dir);

        return ($real && $dir && str_starts_with($real, $dir . DIRECTORY_SEPARATOR) && is_file($real)) ? $real : null;
    }

    /** Deletes one backup. False when it is not a backup in the folder (any more) or could not be deleted. */
    public function delete(string $name): bool
    {
        $path = $this->resolveFile($name);

        return $path !== null && @unlink($path);
    }

    public static function humanSize(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $i     = 0;

        while ($bytes >= 1024 && $i < count($units) - 1) {
            $bytes /= 1024;
            $i++;
        }

        return round($bytes, $i ? 1 : 0) . ' ' . $units[$i];
    }

    /** The tables of WITHOUT_ROWS that this database has. */
    private function emptied($db): array
    {
        return array_intersect($db->listTables(), array_map($db->prefixTable(...), self::WITHOUT_ROWS));
    }

    private function mysqldump($db, string $part): bool
    {
        $binary = config('Puntino')->backupMysqldumpPath;
        $empty  = $this->emptied($db);

        try {
            $result = ProcessRunner::run([
                $binary,
                '--host=' . $db->hostname,
                '--port=' . ($db->port ?: 3306),
                '--user=' . $db->username,
                '--single-transaction',
                '--skip-lock-tables',
                '--routines',
                '--default-character-set=utf8mb4',
                ...array_map(static fn ($table) => '--ignore-table=' . $db->getDatabase() . '.' . $table, array_values($empty)),
                '--result-file=' . $part,
                $db->getDatabase(),
            ], WRITEPATH, ['MYSQL_PWD' => (string) $db->password], 600);
        } catch (Throwable $e) {
            log_message('warning', 'mysqldump unavailable, using PHP dump: {msg}', ['msg' => $e->getMessage()]);
            @unlink($part);

            return false;
        }

        if ($result['code'] !== 0 || ! is_file($part) || filesize($part) === 0) {
            log_message('warning', 'mysqldump failed, using PHP dump: {msg}', ['msg' => mb_substr($result['stderr'], 0, 500)]);
            @unlink($part);

            return false;
        }
        foreach ($empty as $table) {
            file_put_contents($part, "\n" . $this->structure($db, $db->query('SHOW CREATE TABLE ' . $db->escapeIdentifiers($table))->getRowArray()), FILE_APPEND);
        }

        return true;
    }

    /** @param array $row what SHOW CREATE TABLE gives */
    private function structure($db, array $row): string
    {
        return 'DROP TABLE IF EXISTS ' . $db->escapeIdentifiers($row['Table']) . ";\n" . $row['Create Table'] . ";\n\n";
    }

    private function phpDump($db, string $part): void
    {
        $fh = fopen($part, 'wb');

        if (! $fh) {
            throw new RuntimeException('The backup file could not be written.');
        }

        try {
            fwrite($fh, '-- Puntino PHP backup of `' . $db->getDatabase() . '` at ' . date('Y-m-d H:i:s') . "\n");
            fwrite($fh, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n");

            $views = [];
            $empty = $this->emptied($db);

            foreach ($db->listTables() as $table) {
                $row = $db->query('SHOW CREATE TABLE ' . $db->escapeIdentifiers($table))->getRowArray();

                if (isset($row['Create View'])) {
                    $views[] = $row['Create View'];

                    continue;
                }

                fwrite($fh, $this->structure($db, $row));
                if (in_array($table, $empty, true)) {
                    continue;
                }

                $query = $db->table($table)->get();

                while ($data = $query->getUnbufferedRow('array')) {
                    $values = implode(', ', array_map(static fn ($v) => $db->escape($v), $data));
                    fwrite($fh, 'INSERT INTO ' . $db->escapeIdentifiers($table) . " VALUES ({$values});\n");
                }

                fwrite($fh, "\n");
            }

            foreach ($views as $view) {
                fwrite($fh, $view . ";\n\n");
            }

            fwrite($fh, "SET FOREIGN_KEY_CHECKS = 1;\n");
        } finally {
            fclose($fh);
        }
    }

    private function prune(): void
    {
        $keep = config('Puntino')->backupRetention;

        if ($keep <= 0) {
            return;
        }

        foreach (array_slice($this->list(), $keep) as $old) {
            @unlink($this->dir . $old['file']);
        }
    }
}
