<?php

namespace App\Commands;

use App\Libraries\TicketService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * The background check of Racing → Tickets: does what an open Tickets page does, with no page open. To be started every
 * minute by the system's scheduler (dev_guide/TICKET_NOTIFICATIONS.md).
 */
class TicketsWatch extends BaseCommand
{
    protected $group       = 'Puntino';
    protected $name        = 'tickets:watch';
    protected $description = 'Saves the tickets of races about to start and sends their notifications. Run it every minute.';

    public function run(array $params)
    {
        $did = (new TicketService())->watch();

        CLI::write($did === null ? 'Another check is still running.'
            : "{$did['races']} races read, {$did['saved']} tickets given, {$did['sent']} notifications sent, {$did['settled']} results found.");
    }
}
