<?php

namespace App\Database;

use CodeIgniter\Database\Migration;

/**
 * Base class for re-runnable migrations. Each helper checks the live schema
 * first, so a migration is safe on a database where part of the change was
 * already made by hand.
 */
abstract class SafeMigration extends Migration
{
    /** Adds a column when the table exists and the column does not. */
    protected function safeAddColumn(string $table, string $column, array $definition): void
    {
        if ($this->db->tableExists($table) && ! $this->db->fieldExists($column, $table)) {
            $this->forge->addColumn($table, [$column => $definition]);
        }
    }

    /** Drops a column when both the table and the column exist. */
    protected function safeDropColumn(string $table, string $column): void
    {
        if ($this->db->tableExists($table) && $this->db->fieldExists($column, $table)) {
            $this->forge->dropColumn($table, $column);
        }
    }

    /** Changes a column definition when both the table and the column exist. */
    protected function safeModifyColumn(string $table, string $column, array $definition): void
    {
        if ($this->db->tableExists($table) && $this->db->fieldExists($column, $table)) {
            $this->forge->modifyColumn($table, [$column => $definition]);
        }
    }

    /** Renames a column only when the old one exists and the new one does not. Never drops anything. */
    protected function safeRenameColumn(string $table, string $old, string $new, array $definition): void
    {
        if ($this->db->tableExists($table) && $this->db->fieldExists($old, $table) && ! $this->db->fieldExists($new, $table)) {
            $this->forge->modifyColumn($table, [$old => ['name' => $new] + $definition]);
        }
    }
}
