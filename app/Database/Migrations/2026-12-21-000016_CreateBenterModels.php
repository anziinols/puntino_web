<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * benter_models: every trained Benter model (BenterModel::train), kept as JSON with its holdout results. The newest
 * one of each race type makes the predictions; older ones stay as a record of how the model changed.
 */
class CreateBenterModels extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'         => ['type' => 'CHAR', 'constraint' => 26],
            'discipline' => ['type' => 'CHAR', 'constraint' => 1],
            'races'      => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
            'proven'     => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0], // beat the market on the holdout
            'model'      => ['type' => 'MEDIUMTEXT'],
            'created_by' => ['type' => 'CHAR', 'constraint' => 26, 'null' => true],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey(['discipline', 'created_at']);
        $this->forge->addForeignKey('created_by', 'users', 'id', 'SET NULL', 'CASCADE');
        $this->forge->createTable('benter_models');
    }

    public function down()
    {
        $this->forge->dropTable('benter_models', true);
    }
}
