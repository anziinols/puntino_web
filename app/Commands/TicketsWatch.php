<?php

namespace App\Commands;

use App\Libraries\DogHistory;
use App\Libraries\DogTrial;
use App\Libraries\TicketService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Throwable;

/**
 * The background check of the tickets: does what an open dashboard does, with no page open. To be started every
 * minute by the system's scheduler (dev_guide/TICKET_NOTIFICATIONS.md). Once a day it also adds the UK greyhound results of the
 * day before (DogHistory) and judges our own 3 in them (DogTrial).
 */
class TicketsWatch extends BaseCommand
{
    protected $group       = 'Puntino';
    protected $name        = 'tickets:watch';
    protected $description = 'Saves the tickets of races about to start, sends their notifications and keeps the history of the dogs up to date. Run it every minute.';

    /** The results of a day take some ten seconds to read. The scheduler skips a check while another runs, so not after a long one. */
    private const TIME_LEFT_AFTER = 30;

    public function run(array $params)
    {
        $from = microtime(true);
        $did  = (new TicketService())->watch();

        CLI::write($did === null ? 'Another check is still running.'
            : "{$did['races']} races read, {$did['saved']} tickets given, {$did['sent']} notifications sent, {$did['settled']} results found.");

        if ($did === null || microtime(true) - $from > self::TIME_LEFT_AFTER) {
            return;
        }
        try {
            $added = (new DogHistory())->catchUp();
            if ($added !== null) {
                CLI::write("{$added['races']} UK greyhound races of {$added['day']} added.");

                return; // one of the two in each check: that takes long enough
            }
            $judged = (new DogTrial())->catchUp();
            if ($judged !== null) {
                CLI::write("Our own 3 judged in {$judged['races']} races of {$judged['day']}.");
            }
        } catch (Throwable $e) {
            log_message('warning', 'Dogs: the last results could not be added: {msg}', ['msg' => $e->getMessage()]);
        }
    }
}
