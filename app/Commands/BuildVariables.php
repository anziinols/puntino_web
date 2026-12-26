<?php

namespace App\Commands;

use App\Libraries\RaceReviewService;
use App\Libraries\RacingFeeds;
use App\Libraries\VariableStats;
use App\Models\RaceFactModel;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Throwable;

/**
 * Keeps the pre-jump facts of analysed races that have run (race_facts), so the variables can be measured on them. Read
 * from the feed with the odds put back to analysis time; no AI is called. New analyses keep their facts themselves.
 * Started by the button on the Variables page. The feed drops a race after about two weeks.
 *
 *   php spark variables:build
 */
class BuildVariables extends BaseCommand
{
    protected $group       = 'Puntino';
    protected $name        = 'variables:build';
    protected $description = 'Keeps the pre-jump facts of past races for the Variables page (no AI cost).';

    public function run(array $params)
    {
        $facts   = new RaceFactModel();
        $feeds   = new RacingFeeds();
        $reviews = new RaceReviewService();
        $done    = $failed = 0;

        try {
            foreach ($facts->missing() as $row) {
                try {
                    $race = $feeds->ladbrokesRace((string) $row['race_id'])['race'] ?? null;
                    if (! is_array($race) || empty($race['runners'])) {
                        throw new \RuntimeException('not in the feed any more');
                    }
                    [$before] = $reviews->beforeRace($race, (string) $row['pre_race']);
                    $facts->keep((string) $row['source'], (string) $row['race_id'], (string) $row['race_date'], $before);
                    $done++;
                } catch (Throwable $e) {
                    $failed++;
                    CLI::write("  {$row['race_date']} {$row['race_id']}: " . $e->getMessage(), 'yellow');
                    if ($e instanceof DatabaseException) {
                        db_connect()->reconnect(); // e.g. MySQL restarted or the PC slept: only this race is lost, the next run reads it
                    }
                }
            }
        } finally {
            VariableStats::clearCache();
            cache()->delete('variables_build_lock');
        }

        CLI::write("Races kept: {$done}, failed: {$failed}.", $failed ? 'yellow' : 'green');
    }
}
