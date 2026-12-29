<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;
use Config\Database;
use RuntimeException;
use Throwable;

/**
 * Adds the rows of a backup of another Puntino database (the online one, or the one on a PC) that this one does not have.
 *
 * A row is already here when one with the same primary key or the same unique key is: it is left as it is, never updated.
 * Nothing in the file is run (SqlDumpReader), so tables are not dropped, made or changed. All or nothing: after an error
 * no row has been added.
 */
class DbImportService
{
    /**
     * Tables that say something about one site only: which migrations it has run, and the devices it sends notifications to.
     * A device only takes messages signed with the key of the site it was turned on at.
     */
    private const OWN_TO_A_SITE = ['migrations', 'push_subscriptions', 'ticket_alerts'];

    private BaseConnection $db;

    /** @var array<string, array{columns: array<string, bool>, id: ?string, unique: list<list<string>>, parents: array<string, array{0: string, 1: string}>}> */
    private array $tables = [];

    /** @var array<string, array<string, string>> table => id in the file => id of the same record here */
    private array $renamed = [];

    /** @var array<string, bool> records that others belong to, looked up before */
    private array $found = [];

    public function __construct()
    {
        $this->db = Database::connect();
    }

    /** @return array{success: bool, done: list<string>, message: string} done: the tables that got rows */
    public function import(string $path): array
    {
        $this->tables = $this->renamed = $this->found = [];

        try {
            $this->db->transException(true)->transBegin();
            $result = $this->run($path);
            $this->db->transCommit();

            return $result;
        } catch (Throwable $e) {
            $this->db->transRollback();
            log_message('error', 'Import failed: {msg}', ['msg' => $e->getMessage()]);

            return ['success' => false, 'done' => [], 'message' => 'Nothing was imported. ' . mb_strimwidth($e->getMessage(), 0, 400, '…')];
        } finally {
            $this->db->transException(false)->resetTransStatus();
        }
    }

    private function run(string $path): array
    {
        $own = array_map($this->db->prefixTable(...), self::OWN_TO_A_SITE);

        foreach (array_diff($this->db->listTables(), $own) as $table) {
            $this->tables[$table] = $this->describe($table);
        }
        $levels = [];
        foreach (array_keys($this->tables) as $table) {
            $levels[$table] = $this->level($table);
        }

        $reader = new SqlDumpReader($path);
        $added  = $seen = $unknown = [];
        $here   = $orphans = 0;

        // Once through the file per level, so that a user is here before the rows that belong to that user
        for ($level = 0; $level <= max([0, ...$levels]); $level++) {
            $wanted = static function (string $table) use (&$seen, $levels, $level): bool {
                $seen[$table] = true;

                return ($levels[$table] ?? null) === $level;
            };

            foreach ($reader->rows($wanted) as [$table, $row]) {
                $known = array_intersect_key($row, $this->tables[$table]['columns']);
                foreach (array_diff_key($row, $known) as $column => $value) {
                    $unknown["{$table}.{$column}"] = true;
                }

                switch ($this->add($table, $known)) {
                    case 'added':
                        $added[$table] = ($added[$table] ?? 0) + 1;
                        break;

                    case 'here':
                        $here++;
                        break;

                    default:
                        $orphans++;
                }
            }
        }

        if ($seen === []) {
            throw new RuntimeException('No rows were found in the file. Is it an SQL backup with data?');
        }
        $foreign = array_diff(array_keys($seen), array_keys($this->tables), $own);

        if (count($foreign) === count($seen)) {
            throw new RuntimeException('None of the tables in the file is in this database. Is it a Puntino backup?');
        }

        $counts  = implode(', ', array_map(static fn ($table, $n) => "{$table} {$n}", array_keys($added), $added));
        $message = ($added === [] ? 'Nothing new in the file.' : 'Imported ' . array_sum($added) . " new row(s): {$counts}.")
            . " Already here and skipped: {$here}."
            . ($orphans > 0 ? " Skipped because the record they belong to is missing: {$orphans}." : '')
            . ($foreign !== [] ? ' Tables that are not in this database, left out: ' . implode(', ', $foreign) . '.' : '')
            . ($unknown !== [] ? ' Columns that are not in this database, left out: ' . implode(', ', array_keys($unknown)) . '.' : '');

        return ['success' => true, 'done' => array_keys($added), 'message' => $message];
    }

    /** @return string added, here (left as it is) or orphan (belongs to a record that is in neither database) */
    private function add(string $table, array $row): string
    {
        ['columns' => $columns, 'id' => $id, 'unique' => $unique, 'parents' => $parents] = $this->tables[$table];

        foreach ($parents as $column => [$parent, $key]) {
            if (! isset($row[$column])) {
                continue;
            }
            if ($key === ($this->tables[$parent]['id'] ?? null)) {
                $row[$column] = $this->renamed[$parent][$row[$column]] ?? $row[$column];
            }
            if (! $this->exists($parent, $key, $row[$column])) {
                if (! $columns[$column]) {
                    return 'orphan';
                }
                $row[$column] = null;
            }
        }

        $same    = $this->db->table($table)->select($id ?? $unique[0] ?? []);
        $checked = false;

        foreach ($unique as $fields) {
            $values = array_intersect_key($row, array_flip($fields));
            if (count($values) === count($fields) && ! in_array(null, $values, true)) { // NULL is never a duplicate
                $same->orGroupStart()->where($values)->groupEnd();
                $checked = true;
            }
        }
        if (! $checked) {
            throw new RuntimeException("A row of {$table} has no key to tell whether it is already here.");
        }

        $matches = $same->get()->getResultArray();

        if ($matches === []) {
            $this->db->table($table)->insert($row);

            return 'added';
        }

        // The same record under another id, as the admin account of each site: what belongs to it goes to the one here
        if ($id !== null && isset($row[$id]) && ! in_array($row[$id], array_map(strval(...), array_column($matches, $id)), true)) {
            $this->renamed[$table][$row[$id]] = (string) $matches[0][$id];
        }

        return 'here';
    }

    private function exists(string $table, string $key, string $value): bool
    {
        return $this->found["{$table}.{$key}.{$value}"]
            ??= $this->db->table($table)->where($key, $value)->countAllResults() > 0;
    }

    /** Columns (true = may be NULL), the primary key when it is one column, every unique key, and what the rows belong to. */
    private function describe(string $table): array
    {
        $info = ['columns' => array_column($this->db->getFieldData($table), 'nullable', 'name'), 'id' => null, 'unique' => [], 'parents' => []];

        foreach ($this->db->getIndexData($table) as $index) {
            if ($index->type === 'PRIMARY' && count($index->fields) === 1) {
                $info['id'] = $index->fields[0];
            }
            if (in_array($index->type, ['PRIMARY', 'UNIQUE'], true)) {
                $info['unique'][] = $index->fields;
            }
        }
        foreach ($this->db->getForeignKeyData($table) as $key) {
            if (count($key->column_name) === 1) {
                $info['parents'][$key->column_name[0]] = [$key->foreign_table_name, $key->foreign_column_name[0]];
            }
        }

        return $info;
    }

    /** 0 for a table that belongs to no other, else one more than the tables it belongs to. */
    private function level(string $table, array $path = []): int
    {
        $path[] = $table;
        $level  = 0;

        foreach ($this->tables[$table]['parents'] ?? [] as [$parent]) {
            if (! in_array($parent, $path, true)) {
                $level = max($level, 1 + $this->level($parent, $path));
            }
        }

        return $level;
    }
}
