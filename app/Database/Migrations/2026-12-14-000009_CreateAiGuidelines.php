<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Guidelines learned from post-race reviews (feature: review_insights), attached to the race
 * analysis prompt. Every generation or manual edit is a new version; the newest one is in use,
 * older ones are kept as history.
 */
class CreateAiGuidelines extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'           => ['type' => 'CHAR', 'constraint' => 26],
            'guidelines'   => ['type' => 'MEDIUMTEXT'],                                   // JSON list of {text, applies_to}
            'summary'      => ['type' => 'TEXT', 'null' => true],                         // what changed in this version
            'review_count' => ['type' => 'INT', 'unsigned' => true, 'default' => 0],      // reviews it was learned from
            'model'        => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true], // null = edited by hand
            'tokens'       => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
            'cost'         => ['type' => 'DECIMAL', 'constraint' => '12,6', 'null' => true],
            'created_by'   => ['type' => 'CHAR', 'constraint' => 26, 'null' => true],
            'created_at'   => ['type' => 'DATETIME', 'null' => true],
            'updated_at'   => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('created_at');
        $this->forge->addForeignKey('created_by', 'users', 'id', 'SET NULL', 'CASCADE');
        $this->forge->createTable('ai_guidelines');
    }

    public function down()
    {
        $this->forge->dropTable('ai_guidelines');
    }
}
