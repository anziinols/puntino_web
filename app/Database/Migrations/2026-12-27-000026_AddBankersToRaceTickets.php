<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * race_tickets.bankers: how many bankers the Tickets page showed for the race (ExoticChances::BANKER). Which runners they
 * were, with their chances, is in the tickets JSON.
 */
class AddBankersToRaceTickets extends Migration
{
    public function up()
    {
        $this->forge->addColumn('race_tickets', [
            'bankers' => ['type' => 'TINYINT', 'unsigned' => true, 'null' => false, 'default' => 0, 'after' => 'trifecta_strong'],
        ]);
    }

    public function down()
    {
        $this->forge->dropColumn('race_tickets', 'bankers');
    }
}
