<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * The AI chat of every race, kept with its form guide: one row for each question with its answer. It belongs to the race, so
 * everyone who opens the race sees it; the user is who asked.
 */
class CreateRaceChats extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'         => ['type' => 'CHAR', 'constraint' => 26],                  // made from the time, so it is the order they were answered in too
            'race_id'    => ['type' => 'VARCHAR', 'constraint' => 36],               // the feed's id of the race, as in race_tickets
            'user_id'    => ['type' => 'CHAR', 'constraint' => 26, 'null' => true],  // NULL = the account is gone
            'question'   => ['type' => 'MEDIUMTEXT'],                                // neither has a limit
            'answer'     => ['type' => 'MEDIUMTEXT'],                                // Markdown
            'model'      => ['type' => 'VARCHAR', 'constraint' => 150],
            'created_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('race_id');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'SET NULL');
        $this->forge->createTable('race_chats');
    }

    public function down()
    {
        $this->forge->dropTable('race_chats');
    }
}
