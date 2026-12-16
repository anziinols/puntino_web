<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * race_profiles: the race and winner profile made when a saved analysis is reviewed (RaceProfiler), one per saved
 * analysis. The full profile is kept as JSON; the columns hold what profiles are compared by (race type, course,
 * distance, track, the winner's market rank, barrier, run style, winning type and traits). Deleting the saved analysis deletes its profile.
 */
class CreateRaceProfiles extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'                   => ['type' => 'CHAR', 'constraint' => 26],
            'race_analysis_id'     => ['type' => 'CHAR', 'constraint' => 26],
            'user_id'              => ['type' => 'CHAR', 'constraint' => 26],
            'race_id'              => ['type' => 'VARCHAR', 'constraint' => 64],
            'race_date'            => ['type' => 'DATE'],
            'discipline'           => ['type' => 'CHAR', 'constraint' => 1, 'null' => true],
            'meeting'              => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true],
            'distance_band'        => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true],
            'track'                => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true],
            'race_class'           => ['type' => 'VARCHAR', 'constraint' => 30, 'null' => true],
            'field_size'           => ['type' => 'TINYINT', 'unsigned' => true, 'null' => true],
            'pace'                 => ['type' => 'VARCHAR', 'constraint' => 10, 'null' => true],
            'winner_number'        => ['type' => 'VARCHAR', 'constraint' => 10, 'null' => true],
            'winner_market_rank'   => ['type' => 'TINYINT', 'unsigned' => true, 'null' => true],
            'winner_odds'          => ['type' => 'DECIMAL', 'constraint' => '8,2', 'null' => true],
            'winner_barrier_place' => ['type' => 'VARCHAR', 'constraint' => 10, 'null' => true],
            'winner_run_style'     => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true],
            'winner_type'          => ['type' => 'VARCHAR', 'constraint' => 60, 'null' => true],
            'traits'               => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            'profile'              => ['type' => 'MEDIUMTEXT'],
            'version'              => ['type' => 'SMALLINT', 'unsigned' => true, 'default' => 1],
            'created_at'           => ['type' => 'DATETIME', 'null' => true],
            'updated_at'           => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('race_analysis_id');
        $this->forge->addKey(['discipline', 'distance_band', 'track']);
        $this->forge->addKey('race_id');
        $this->forge->addKey(['discipline', 'meeting']);
        $this->forge->addForeignKey('race_analysis_id', 'race_analyses', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('race_profiles');
    }

    public function down()
    {
        $this->forge->dropTable('race_profiles', true);
    }
}
