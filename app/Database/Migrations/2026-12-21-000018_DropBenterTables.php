<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * The Benter model trial was removed: drops its tables (research_races, benter_models) and everything in them.
 * Rolling back recreates them empty.
 */
class DropBenterTables extends Migration
{
    public function up()
    {
        $this->forge->dropTable('benter_models', true);
        $this->forge->dropTable('research_races', true);
    }

    public function down()
    {
        foreach (['000015_CreateResearchRaces', '000016_CreateBenterModels', '000017_AddInputsVersionToResearchRaces'] as $file) {
            $class = __NAMESPACE__ . '\\' . substr($file, 7);
            if (! class_exists($class, false)) {
                require_once __DIR__ . DIRECTORY_SEPARATOR . "2026-12-21-{$file}.php";
            }
            (new $class($this->forge))->up();
        }
    }
}
