<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * What was known about a race before the jump, one row per race whoever analysed it (RaceFactModel). Kept because the
 * feed drops a race after about two weeks: with the facts here, a variable added later can be measured on old races too.
 */
class CreateRaceFacts extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'         => ['type' => 'CHAR', 'constraint' => 26],
            'source'     => ['type' => 'VARCHAR', 'constraint' => 20],
            'race_id'    => ['type' => 'VARCHAR', 'constraint' => 64],
            'race_date'  => ['type' => 'DATE'],
            'discipline' => ['type' => 'CHAR', 'constraint' => 1],
            'facts'      => ['type' => 'MEDIUMTEXT'], // JSON: the race and its runners, with the odds of that moment and no result
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['source', 'race_id']);
        $this->forge->addKey(['discipline', 'race_date']);
        $this->forge->createTable('race_facts');
    }

    public function down()
    {
        $this->forge->dropTable('race_facts');
    }
}
