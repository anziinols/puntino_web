<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * The runs of the UK greyhounds, one row for every dog in every race, from the results of their board (DogHistory): what our own
 * 3 are worked out from (DogScore).
 * Self-contained: dropping the table ends that trial and touches nothing else.
 */
class CreateDogRuns extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'        => ['type' => 'CHAR', 'constraint' => 26],
            'race_id'   => ['type' => 'INT', 'unsigned' => true],                        // the board's number of the race
            'race_date' => ['type' => 'DATE'],
            'track'     => ['type' => 'VARCHAR', 'constraint' => 30],                    // small letters only: "centralpark"
            'distance'  => ['type' => 'SMALLINT', 'unsigned' => true],
            'trap'      => ['type' => 'TINYINT', 'unsigned' => true],
            'dog'       => ['type' => 'VARCHAR', 'constraint' => 40],                    // its name, small letters only
            'position'  => ['type' => 'TINYINT', 'unsigned' => true],
            'odds'      => ['type' => 'DECIMAL', 'constraint' => '7,2', 'null' => true], // starting price
            'said'      => ['type' => 'DECIMAL', 'constraint' => '5,4', 'null' => true], // its chance of a first-three finish by the starting prices; null = they are not all known
            'split'     => ['type' => 'DECIMAL', 'constraint' => '5,2', 'null' => true], // seconds to the winning post the first time round
            'run'       => ['type' => 'DECIMAL', 'constraint' => '5,2', 'null' => true], // seconds for the race
            'adjusted'  => ['type' => 'DECIMAL', 'constraint' => '5,2', 'null' => true], // the same, corrected for the going
            'speed'     => ['type' => 'DECIMAL', 'constraint' => '5,2', 'null' => true], // how much faster than usual on this course, in percent
            'style'     => ['type' => 'DECIMAL', 'constraint' => '5,2', 'null' => true], // how much better its finish was than its start, in percent
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['race_date', 'race_id', 'trap']);
        $this->forge->addKey(['dog', 'race_date']);
        $this->forge->addKey(['track', 'distance', 'race_date', 'trap', 'position', 'said']); // all that DogRunModel::traps() reads
        $this->forge->createTable('dog_runs');
    }

    public function down()
    {
        $this->forge->dropTable('dog_runs');
    }
}
