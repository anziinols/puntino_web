<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * The trial of our own 3, one row for every UK greyhound race, judged after it has run (DogTrial): also those that ran while no
 * tickets were saved. Worked out from dog_runs, so it can be made again at any time.
 */
class CreateDogTrial extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'          => ['type' => 'CHAR', 'constraint' => 26],
            'race_id'     => ['type' => 'INT', 'unsigned' => true],         // the board's number of the race, as in dog_runs
            'race_date'   => ['type' => 'DATE'],
            'odds_placed' => ['type' => 'TINYINT', 'unsigned' => true],     // how many of the first 3 by the odds finished in the first three
            'own_placed'  => ['type' => 'TINYINT', 'unsigned' => true],     // and how many of our own 3
            'changed'     => ['type' => 'TINYINT', 'constraint' => 1],      // 1 = the two differ
            'surer'       => ['type' => 'DECIMAL', 'constraint' => '8,5'],  // how much likelier our own score called the order: TicketStats::ownResult()
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('race_id');
        $this->forge->addKey('race_date');
        $this->forge->createTable('dog_trial');
    }

    public function down()
    {
        $this->forge->dropTable('dog_trial');
    }
}
