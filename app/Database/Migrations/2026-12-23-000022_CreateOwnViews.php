<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * "AI's own view" test (OwnViewService): the picks the AI makes for a race without seeing the odds, one row per race,
 * with the market at that moment and (once known) the finishing positions, to compare it with the current tips and
 * the market. Self-contained: dropping the table removes the test's data and touches nothing else.
 */
class CreateOwnViews extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'         => ['type' => 'CHAR', 'constraint' => 26],
            'race_id'    => ['type' => 'VARCHAR', 'constraint' => 64],
            'race_title' => ['type' => 'VARCHAR', 'constraint' => 200, 'null' => true],
            'meeting'    => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true],
            'discipline' => ['type' => 'CHAR', 'constraint' => 1, 'null' => true],
            'race_start' => ['type' => 'DATETIME'],                                    // UTC
            'summary'    => ['type' => 'TEXT', 'null' => true],
            'picks'      => ['type' => 'MEDIUMTEXT'],                                  // JSON list, pick 1 first
            'chances'    => ['type' => 'TEXT'],                                        // JSON runner => the AI's own win %
            'market'     => ['type' => 'TEXT'],                                        // JSON runner => {pct, odds}; the AI did not see it
            'scratched'  => ['type' => 'TEXT', 'null' => true],                        // JSON list of runners scratched at the time
            'positions'  => ['type' => 'TEXT', 'null' => true],                        // JSON runner => position; null = not known yet, {} = no result
            'model'      => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true],
            'tokens'     => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
            'cost'       => ['type' => 'DECIMAL', 'constraint' => '12,6', 'null' => true],
            'created_by' => ['type' => 'CHAR', 'constraint' => 26, 'null' => true],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('race_id');
        $this->forge->addKey('race_start');
        $this->forge->addForeignKey('created_by', 'users', 'id', 'SET NULL', 'CASCADE');
        $this->forge->createTable('own_views');
    }

    public function down()
    {
        $this->forge->dropTable('own_views', true);
    }
}
