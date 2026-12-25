<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Notifications shown under the bell in the top bar, one row per user and event (see NotificationModel). */
class CreateNotifications extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'               => ['type' => 'CHAR', 'constraint' => 26],
            'user_id'          => ['type' => 'CHAR', 'constraint' => 26],
            'type'             => ['type' => 'VARCHAR', 'constraint' => 40],                 // e.g. odds_in
            'ref'              => ['type' => 'VARCHAR', 'constraint' => 100],                // the event: the same one is never notified twice
            'race_analysis_id' => ['type' => 'CHAR', 'constraint' => 26, 'null' => true],    // goes when the saved analysis is deleted
            'title'            => ['type' => 'VARCHAR', 'constraint' => 255],
            'body'             => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            'url'              => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true], // path inside the app
            'expires_at'       => ['type' => 'DATETIME', 'null' => true],                    // no longer counted as unread from then on
            'read_at'          => ['type' => 'DATETIME', 'null' => true],
            'created_at'       => ['type' => 'DATETIME', 'null' => true],
            'updated_at'       => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['user_id', 'type', 'ref']);
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('race_analysis_id', 'race_analyses', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('notifications');
    }

    public function down()
    {
        $this->forge->dropTable('notifications');
    }
}
