<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * The "AI's own view" test was removed: drop its table. The migration that created it stays, so databases that already
 * ran it keep a complete history. Rolling back recreates the table empty.
 */
class DropOwnViews extends Migration
{
    public function up()
    {
        $this->forge->dropTable('own_views', true);
    }

    public function down()
    {
        $class = __NAMESPACE__ . '\\CreateOwnViews';
        if (! class_exists($class, false)) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . '2026-12-23-000022_CreateOwnViews.php';
        }
        (new $class($this->forge))->up();
    }
}
