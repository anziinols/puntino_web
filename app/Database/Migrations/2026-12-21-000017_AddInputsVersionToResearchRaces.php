<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * research_races.inputs_version: which version of the runner facts a race was stored with
 * (ResearchRaceModel::INPUTS_VERSION). Races on an older version are pulled again, and not used to train the Benter model.
 */
class AddInputsVersionToResearchRaces extends Migration
{
    public function up()
    {
        $this->forge->addColumn('research_races', [
            'inputs_version' => ['type' => 'TINYINT', 'unsigned' => true, 'default' => 0, 'after' => 'winner_odds'],
        ]);
    }

    public function down()
    {
        $this->forge->dropColumn('research_races', 'inputs_version');
    }
}
