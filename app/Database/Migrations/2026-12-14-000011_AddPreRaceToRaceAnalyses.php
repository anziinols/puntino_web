<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * The race as it was when the analysis was made (RaceAnalysisService::preRace()): the odds the
 * model saw, market and final win chances per runner, and how long before the jump it ran.
 * The result snapshot (outcome) only has post-race prices, so value and calibration need this.
 */
class AddPreRaceToRaceAnalyses extends Migration
{
    public function up()
    {
        $this->forge->addColumn('race_analyses', [
            'pre_race'        => ['type' => 'MEDIUMTEXT', 'null' => true, 'after' => 'generated_at'], // JSON
            'minutes_to_jump' => ['type' => 'INT', 'null' => true, 'after' => 'pre_race'],           // negative = after the advertised start
        ]);
    }

    public function down()
    {
        $this->forge->dropColumn('race_analyses', ['pre_race', 'minutes_to_jump']);
    }
}
