<?php

namespace App\Libraries;

use Config\Database;
use Throwable;

/**
 * Web migration runner. Shares CodeIgniter's `migrations` table, so migrations
 * applied with `php spark migrate` show up here and the other way round.
 *
 * Differences from the spark runner: per-file results for the browser, one
 * batch per run, a file lock so two runs cannot overlap, and stop-on-first-error.
 * A migration is addressed by its file name, which is unique (versions are not).
 */
class MigrationRunner
{
    private const NS = 'App\\Database\\Migrations\\';

    private $db;
    private string $path;
    private string $table;

    public function __construct()
    {
        $this->db    = Database::connect();
        $this->path  = APPPATH . 'Database' . DIRECTORY_SEPARATOR . 'Migrations' . DIRECTORY_SEPARATOR;
        $this->table = config('Migrations')->table;
    }

    /** Every migration file with its status, newest first. */
    public function all(): array
    {
        $applied = [];

        foreach ($this->appliedRows() as $row) {
            $applied[$row['version'] . '|' . $this->shortClass($row['class'])] = $row;
        }

        $list = [];

        foreach (glob($this->path . '*.php') ?: [] as $path) {
            $file = basename($path);

            if (! preg_match('/^(\d{4}-\d{2}-\d{2}-\d{6}|\d{14})_(\w+)\.php$/', $file, $m)) {
                continue;
            }

            $row    = $applied[$m[1] . '|' . $m[2]] ?? null;
            $list[] = [
                'file'       => $file,
                'version'    => $m[1],
                'class'      => $m[2],
                'status'     => $row ? 'applied' : 'pending',
                'batch'      => $row ? (int) $row['batch'] : null,
                'applied_at' => $row ? date('Y-m-d H:i:s', (int) $row['time']) : null,
            ];
        }

        usort($list, static fn ($a, $b) => strcmp($b['file'], $a['file']));

        return $list;
    }

    public function find(string $file): ?array
    {
        foreach ($this->all() as $migration) {
            if ($migration['file'] === $file) {
                return $migration;
            }
        }

        return null;
    }

    public function status(): array
    {
        $all     = $this->all();
        $applied = array_filter($all, static fn ($m) => $m['status'] === 'applied');
        $latest  = $applied ? max(array_column($applied, 'batch')) : 0;
        $current = '0';

        foreach ($applied as $m) {
            if ($m['batch'] === $latest && strcmp($m['version'], $current) > 0) {
                $current = $m['version'];
            }
        }

        return [
            'total'           => count($all),
            'applied'         => count($applied),
            'pending'         => count($all) - count($applied),
            'latest_batch'    => $latest,
            'current_version' => $current,
        ];
    }

    /** Source of a migration file, syntax-highlighted by PHP (trusted, admin-only content). */
    public function source(string $file): ?string
    {
        return $this->find($file) ? highlight_file($this->path . $file, true) : null;
    }

    /** Runs every pending migration, oldest first, as one batch. */
    public function migrate(): array
    {
        return $this->locked(function (): array {
            $pending = array_reverse(array_filter($this->all(), static fn ($m) => $m['status'] === 'pending'));

            return $this->runUp($pending, 'No pending migrations. The database is up to date.');
        });
    }

    public function migrateSingle(string $file): array
    {
        return $this->locked(function () use ($file): array {
            $migration = $this->find($file);

            if (! $migration || $migration['status'] !== 'pending') {
                return $this->result(false, [], ['That migration is not pending.']);
            }

            return $this->runUp([$migration], '');
        });
    }

    /** Rolls back every migration in a batch above $batch, newest first. 0 rolls back everything. */
    public function rollback(int $batch): array
    {
        return $this->locked(function () use ($batch): array {
            $targets = array_filter($this->all(), static fn ($m) => $m['status'] === 'applied' && $m['batch'] > $batch);
            usort($targets, static fn ($a, $b) => [$b['batch'], $b['file']] <=> [$a['batch'], $a['file']]);

            return $this->runDown($targets, 'Nothing to roll back.');
        });
    }

    public function rollbackSingle(string $file): array
    {
        return $this->locked(function () use ($file): array {
            $migration = $this->find($file);

            if (! $migration || $migration['status'] !== 'applied') {
                return $this->result(false, [], ['That migration is not applied.']);
            }

            return $this->runDown([$migration], '');
        });
    }

    /** Rolls back everything, then migrates everything. */
    public function refresh(): array
    {
        $down = $this->rollback(0);

        if (! $down['success']) {
            return $down;
        }

        $up = $this->migrate();
        $up['message'] = 'Rolled back ' . count($down['done']) . ' and re-applied ' . count($up['done']) . ' migration(s).' . ($up['success'] ? '' : ' ' . $up['message']);

        return $up;
    }

    private function runUp(array $migrations, string $emptyMessage): array
    {
        if ($migrations === []) {
            return $this->result(true, [], [], $emptyMessage);
        }

        $batch = $this->nextBatch();
        $done  = [];

        foreach ($migrations as $m) {
            try {
                $this->instance($m)->up();

                $this->db->table($this->table)->insert([
                    'version'   => $m['version'],
                    'class'     => self::NS . $m['class'],
                    'group'     => 'default',
                    'namespace' => 'App',
                    'time'      => time(),
                    'batch'     => $batch,
                ]);
                $done[] = $m['file'];
            } catch (Throwable $e) {
                return $this->result(false, $done, [$m['file'] . ': ' . $e->getMessage()]);
            }
        }

        return $this->result(true, $done, []);
    }

    private function runDown(array $migrations, string $emptyMessage): array
    {
        if ($migrations === []) {
            return $this->result(true, [], [], $emptyMessage);
        }

        $done = [];

        foreach ($migrations as $m) {
            try {
                $this->instance($m)->down();

                $this->db->table($this->table)
                    ->where('version', $m['version'])
                    ->where('class', self::NS . $m['class'])
                    ->delete();
                $done[] = $m['file'];
            } catch (Throwable $e) {
                return $this->result(false, $done, [$m['file'] . ': ' . $e->getMessage()]);
            }
        }

        return $this->result(true, $done, [], '', true);
    }

    private function instance(array $m): object
    {
        require_once $this->path . $m['file'];

        $class = self::NS . $m['class'];

        if (! class_exists($class, false)) {
            throw new \RuntimeException("Class {$class} was not found in the file.");
        }

        return new $class();
    }

    private function result(bool $success, array $done, array $errors, string $message = '', bool $down = false): array
    {
        if ($message === '') {
            $verb    = $down ? 'Rolled back' : 'Applied';
            $message = $verb . ' ' . count($done) . ' migration(s)' . ($done ? ': ' . implode(', ', $done) : '') . '.';

            if ($errors) {
                $message = ($done ? $message . ' Then stopped. ' : '') . 'Failed: ' . implode(' ', $errors);
            }
        }

        return ['success' => $success, 'done' => $done, 'errors' => $errors, 'message' => $message];
    }

    private function appliedRows(): array
    {
        if (! $this->db->tableExists($this->table)) {
            return [];
        }

        return $this->db->table($this->table)->where('namespace', 'App')->get()->getResultArray();
    }

    private function nextBatch(): int
    {
        if (! $this->db->tableExists($this->table)) {
            throw new \RuntimeException('The migrations table does not exist yet. Run "php spark migrate" once from the command line.');
        }

        return (int) ($this->db->table($this->table)->selectMax('batch')->get()->getRow()->batch ?? 0) + 1;
    }

    private function shortClass(string $class): string
    {
        return substr(strrchr('\\' . $class, '\\'), 1);
    }

    /** One run at a time, an import (DbImportService) included: a non-blocking file lock, released even if the work throws. */
    public function locked(callable $work): array
    {
        $fh = @fopen(WRITEPATH . 'cache' . DIRECTORY_SEPARATOR . 'migrations.lock', 'c');

        if (! $fh) {
            return $this->result(false, [], ['The migration lock file could not be opened. Check that writable/cache is writable.']);
        }

        if (! flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);

            return $this->result(false, [], ['Another migration run or import is in progress. Wait for it to finish.']);
        }

        try {
            return $work();
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }
}
