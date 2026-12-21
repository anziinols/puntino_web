<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * research_races: resulted races pulled from the racing feed to train the Benter model (ResearchPullService), one row
 * per race, shared by every user. `runners` is every starter as JSON (final and opening price, barrier, form, run
 * style, finishing position) and `profile` the race's RaceProfiler profile, so the feed is never needed again.
 */
class CreateResearchRaces extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'            => ['type' => 'CHAR', 'constraint' => 26],
            'race_id'       => ['type' => 'VARCHAR', 'constraint' => 64],
            'race_date'     => ['type' => 'DATE'],
            'start_at'      => ['type' => 'DATETIME', 'null' => true],
            'discipline'    => ['type' => 'CHAR', 'constraint' => 1, 'null' => true],
            'country'       => ['type' => 'VARCHAR', 'constraint' => 10, 'null' => true],
            'meeting'       => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true],
            'title'         => ['type' => 'VARCHAR', 'constraint' => 200, 'null' => true],
            'distance_m'    => ['type' => 'SMALLINT', 'unsigned' => true, 'null' => true],
            'distance_band' => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true],
            'track'         => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true],
            'race_class'    => ['type' => 'VARCHAR', 'constraint' => 30, 'null' => true],
            'field_size'    => ['type' => 'TINYINT', 'unsigned' => true, 'null' => true],
            'winner_number' => ['type' => 'VARCHAR', 'constraint' => 10, 'null' => true],
            'winner_odds'   => ['type' => 'DECIMAL', 'constraint' => '8,2', 'null' => true],
            'runners'       => ['type' => 'MEDIUMTEXT'],
            'profile'       => ['type' => 'MEDIUMTEXT', 'null' => true],
            'created_at'    => ['type' => 'DATETIME', 'null' => true],
            'updated_at'    => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('race_id');
        $this->forge->addKey(['discipline', 'race_date']);
        $this->forge->addKey(['discipline', 'meeting']);
        $this->forge->createTable('research_races');
    }

    public function down()
    {
        $this->forge->dropTable('research_races', true);
    }
}
