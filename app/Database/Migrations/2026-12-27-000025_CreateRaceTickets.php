<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * The tickets of Racing → Tickets, one row per race, as the page showed them on the odds of the last two minutes, with
 * the places and dividends once the race has run (TicketService, TicketStats).
 * Self-contained: dropping the table removes the record of these tickets and touches nothing else.
 */
class CreateRaceTickets extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'              => ['type' => 'CHAR', 'constraint' => 26],
            'race_id'         => ['type' => 'VARCHAR', 'constraint' => 64],                 // the feed's id
            'race_date'       => ['type' => 'DATE'],                                        // the meeting's own date, as in race_analyses
            'race_start'      => ['type' => 'DATETIME'],                                    // UTC: the listed start when it was saved
            'meeting'         => ['type' => 'VARCHAR', 'constraint' => 120],
            'race_title'      => ['type' => 'VARCHAR', 'constraint' => 255],
            'discipline'      => ['type' => 'CHAR', 'constraint' => 1],                     // T, G or H
            'field'           => ['type' => 'TINYINT', 'unsigned' => true],                 // runners left in the race
            'odds_at'         => ['type' => 'DATETIME'],                                    // UTC: when the feed wrote these odds
            'quinella_strong' => ['type' => 'TINYINT', 'constraint' => 1],
            'trifecta_strong' => ['type' => 'TINYINT', 'constraint' => 1],
            'odds'            => ['type' => 'TEXT'],                                        // JSON runner number => win odds: enough to try other tickets on the same race later
            'tickets'         => ['type' => 'TEXT'],                                        // JSON: the quinella pairs and trifecta tickets with their chances
            'status'          => ['type' => 'VARCHAR', 'constraint' => 12, 'null' => true], // null = waiting; resulted, abandoned or unavailable
            'result'          => ['type' => 'TEXT', 'null' => true],                        // JSON: places by runner number, and the runners scratched
            'dividends'       => ['type' => 'TEXT', 'null' => true],                        // JSON: what $1 on the winning quinella and trifecta paid; null = not known
            'check_at'        => ['type' => 'DATETIME', 'null' => true],                    // UTC: when to look in the feed next; null = nothing left to look for
            'created_at'      => ['type' => 'DATETIME', 'null' => true],
            'updated_at'      => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('race_id');
        $this->forge->addKey('race_date');
        $this->forge->addKey('check_at');
        $this->forge->createTable('race_tickets');
    }

    public function down()
    {
        $this->forge->dropTable('race_tickets');
    }
}
