<?php

namespace App\Commands;

use App\Libraries\DogHistory;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Loads the results of UK greyhound races of some days in the past into the history of the dogs (DogHistory). Needed once, for
 * all the days before the background check keeps it up to date. A day takes about ten seconds; races that are here already stay.
 */
class DogsLoad extends BaseCommand
{
    protected $group       = 'Puntino';
    protected $name        = 'dogs:load';
    protected $description = 'Loads the results of UK greyhound races, for our own 3. Needed once: php spark dogs:load 2025-07-01';
    protected $usage       = 'dogs:load <from> [<to>]';
    protected $arguments   = ['from' => 'The first day, as 2025-07-01.', 'to' => 'The last day. Yesterday when it is left out.'];

    public function run(array $params)
    {
        $yesterday = gmdate('Y-m-d', time() - DAY);
        [$day, $to] = $params + ['', $yesterday];

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $day) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $to > $yesterday) {
            CLI::error('Give the first day, and if you like the last, as 2025-07-01. The last day can be yesterday at the latest.');

            return EXIT_USER_INPUT;
        }
        for ($dogs = new DogHistory(); $day <= $to; $day = gmdate('Y-m-d', strtotime($day) + DAY)) {
            CLI::write($day . ': ' . $dogs->load($day) . ' races');
        }

        return EXIT_SUCCESS;
    }
}
