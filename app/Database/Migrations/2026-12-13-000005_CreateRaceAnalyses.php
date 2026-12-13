<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * AI race analyses a user chose to keep (Save button on the form guide).
 * One row per user and race: saving again replaces the earlier analysis.
 */
class CreateRaceAnalyses extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'           => ['type' => 'CHAR', 'constraint' => 26],
            'user_id'      => ['type' => 'CHAR', 'constraint' => 26],
            'source'       => ['type' => 'VARCHAR', 'constraint' => 20],
            'race_id'      => ['type' => 'VARCHAR', 'constraint' => 64],
            'race_date'    => ['type' => 'DATE'],
            'race_title'   => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'model'        => ['type' => 'VARCHAR', 'constraint' => 120],
            'analysis'     => ['type' => 'MEDIUMTEXT'],
            'tokens'       => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
            'cost'         => ['type' => 'DECIMAL', 'constraint' => '12,6', 'null' => true],
            'generated_at' => ['type' => 'DATETIME'],
            'created_at'   => ['type' => 'DATETIME', 'null' => true],
            'updated_at'   => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['user_id', 'source', 'race_id']);
        $this->forge->addKey('race_date');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('race_analyses');
    }

    public function down()
    {
        $this->forge->dropTable('race_analyses');
    }
}
