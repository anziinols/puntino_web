<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Race outcome for saved AI analyses (Analysis page).
 * Once the race has run, its result and a snapshot of the field are stored here,
 * so hit / miss stats never need the feeds again.
 */
class AddOutcomeToRaceAnalyses extends Migration
{
    public function up()
    {
        $this->forge->addColumn('race_analyses', [
            'discipline' => ['type' => 'CHAR', 'constraint' => 1, 'null' => true, 'after' => 'race_title'],    // T, G or H
            'meeting'    => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true, 'after' => 'discipline'],
            'outcome'    => ['type' => 'MEDIUMTEXT', 'null' => true, 'after' => 'generated_at'],              // JSON
            'settled_at' => ['type' => 'DATETIME', 'null' => true, 'after' => 'outcome'],                     // outcome final
            'checked_at' => ['type' => 'DATETIME', 'null' => true, 'after' => 'settled_at'],                  // last result check
        ]);
        $this->forge->addKey('settled_at');
        $this->forge->processIndexes('race_analyses');
    }

    public function down()
    {
        $this->forge->dropColumn('race_analyses', ['discipline', 'meeting', 'outcome', 'settled_at', 'checked_at']);
    }
}
