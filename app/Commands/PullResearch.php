<?php

namespace App\Commands;

use App\Libraries\ResearchPullService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use InvalidArgumentException;

/**
 * Pulls resulted races from the racing feed into research_races, and with --train trains the Benter model on them.
 * Started in the background by the Benter model page; can also be run by hand. Races already stored are skipped.
 *
 *   php spark research:pull --from 2026-12-08 --to 2026-12-20 --types GTH --train
 */
class PullResearch extends BaseCommand
{
    protected $group       = 'Puntino';
    protected $name        = 'research:pull';
    protected $description = 'Pulls resulted races (up to 2 weeks old) for the Benter model (no AI cost).';
    protected $usage       = 'research:pull --from YYYY-MM-DD --to YYYY-MM-DD [--types GTH] [--limit 1000] [--train]';
    protected $options     = [
        '--from'  => 'First race date.',
        '--to'    => 'Last race date.',
        '--types' => 'Race types: any of G (greyhound), T (thoroughbred), H (harness). Default all.',
        '--limit' => 'Most races to pull of each type, newest first. Default all in the range.',
        '--train' => 'Train each race type\'s Benter model afterwards.',
    ];

    public function run(array $params)
    {
        try {
            [$from, $to, $types] = ResearchPullService::validate(
                (string) CLI::getOption('from'),
                (string) CLI::getOption('to'),
                str_split(strtoupper((string) (CLI::getOption('types') ?: 'GTH'))),
            );
        } catch (InvalidArgumentException $e) {
            CLI::error($e->getMessage());

            return EXIT_USER_INPUT;
        }

        $limit = CLI::getOption('limit');
        $p     = (new ResearchPullService())->run($from, $to, $types, CLI::getOption('train') !== null, is_numeric($limit) ? max(0, (int) $limit) : null, static fn (string $line) => CLI::write($line));

        return $p['status'] === 'done' ? EXIT_SUCCESS : EXIT_ERROR;
    }
}
