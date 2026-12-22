<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Conditional checklist experiment (ChecklistService). checklist_versions: every checklist the builder drafted
 * or an admin edited, newest in use. checklist_scores: one scoring of a race against one checklist version,
 * with the market and (once known) the finishing positions, so each item can be measured against results.
 * Self-contained: dropping both tables removes the experiment's data and touches nothing else.
 */
class CreateChecklists extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'         => ['type' => 'CHAR', 'constraint' => 26],
            'items'      => ['type' => 'MEDIUMTEXT'],                                   // JSON list of checklist items
            'summary'    => ['type' => 'TEXT', 'null' => true],                         // what changed in this version
            'model'      => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true], // AI that drafted it; null = written by hand
            'created_by' => ['type' => 'CHAR', 'constraint' => 26, 'null' => true],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addForeignKey('created_by', 'users', 'id', 'SET NULL', 'CASCADE');
        $this->forge->createTable('checklist_versions');

        $this->forge->addField([
            'id'          => ['type' => 'CHAR', 'constraint' => 26],
            'source'      => ['type' => 'VARCHAR', 'constraint' => 20],
            'race_id'     => ['type' => 'VARCHAR', 'constraint' => 64],
            'race_title'  => ['type' => 'VARCHAR', 'constraint' => 200, 'null' => true],
            'meeting'     => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true],
            'discipline'  => ['type' => 'CHAR', 'constraint' => 1, 'null' => true],
            'race_start'  => ['type' => 'DATETIME', 'null' => true],                    // UTC
            'version_id'  => ['type' => 'CHAR', 'constraint' => 26],
            'facts'       => ['type' => 'TEXT', 'null' => true],                        // JSON race facts the conditions were checked on
            'applied'     => ['type' => 'TEXT', 'null' => true],                        // JSON item ids used for this race
            'scores'      => ['type' => 'MEDIUMTEXT'],                                  // JSON list of {item, runner, points, reason}
            'totals'      => ['type' => 'TEXT', 'null' => true],                        // JSON runner => {points, max, rank}
            'market'      => ['type' => 'TEXT', 'null' => true],                        // JSON runner => odds-implied win % at scoring
            'positions'   => ['type' => 'TEXT', 'null' => true],                        // JSON runner => finishing position; null = not known yet
            'after_start' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0], // scored once the race had started
            'model'       => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true],
            'tokens'      => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
            'cost'        => ['type' => 'DECIMAL', 'constraint' => '12,6', 'null' => true],
            'created_by'  => ['type' => 'CHAR', 'constraint' => 26, 'null' => true],
            'created_at'  => ['type' => 'DATETIME', 'null' => true],
            'updated_at'  => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['source', 'race_id', 'version_id']);
        $this->forge->addKey('race_start');
        $this->forge->addForeignKey('version_id', 'checklist_versions', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('created_by', 'users', 'id', 'SET NULL', 'CASCADE');
        $this->forge->createTable('checklist_scores');
    }

    public function down()
    {
        $this->forge->dropTable('checklist_scores', true);
        $this->forge->dropTable('checklist_versions', true);
    }
}
