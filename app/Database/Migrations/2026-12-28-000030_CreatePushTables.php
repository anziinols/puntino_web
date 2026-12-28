<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Notifications of Racing → Tickets (TicketNotifier): the phones and computers that asked for them, and which races each
 * was told about, so none is told the same thing twice.
 * Self-contained: dropping both tables turns the notifications off and touches nothing else.
 */
class CreatePushTables extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'            => ['type' => 'CHAR', 'constraint' => 26],
            'user_id'       => ['type' => 'CHAR', 'constraint' => 26],
            'endpoint'      => ['type' => 'TEXT'],                              // the browser maker's address for this device
            'endpoint_hash' => ['type' => 'CHAR', 'constraint' => 64],          // sha256: a TEXT column cannot be unique
            'p256dh'        => ['type' => 'VARCHAR', 'constraint' => 100],      // the device's public key and secret: messages are encrypted for it
            'auth'          => ['type' => 'VARCHAR', 'constraint' => 40],
            'bar'           => ['type' => 'TINYINT', 'unsigned' => true],       // the choices of the Tickets page on that device
            'bets'          => ['type' => 'TINYINT', 'unsigned' => true],
            'types'         => ['type' => 'VARCHAR', 'constraint' => 3],        // letters of T, G and H
            'created_at'    => ['type' => 'DATETIME', 'null' => true],
            'updated_at'    => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('endpoint_hash');
        $this->forge->addKey('user_id');
        $this->forge->createTable('push_subscriptions');

        $this->forge->addField([
            'id'              => ['type' => 'CHAR', 'constraint' => 26],
            'subscription_id' => ['type' => 'CHAR', 'constraint' => 26],
            'race_id'         => ['type' => 'VARCHAR', 'constraint' => 64],
            'kind'            => ['type' => 'VARCHAR', 'constraint' => 10],     // banker, quinella or trifecta
            'created_at'      => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['subscription_id', 'race_id', 'kind']);
        $this->forge->addKey('created_at');
        $this->forge->createTable('ticket_alerts');
    }

    public function down()
    {
        $this->forge->dropTable('ticket_alerts');
        $this->forge->dropTable('push_subscriptions');
    }
}
