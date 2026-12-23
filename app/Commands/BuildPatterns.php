<?php

namespace App\Commands;

use App\Libraries\MeasuredPoints;
use App\Libraries\PatternStats;
use App\Libraries\RaceReviewService;
use App\Libraries\RacingFeeds;
use App\Models\RaceAnalysisModel;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Throwable;

/**
 * Adds the measured advantages and risks of every runner to saved analyses made before they were kept, so
 * PatternStats can count them. Read from the feed with the odds put back to analysis time; no AI is called.
 * Started by the button on the Analysis page. Run it within about two weeks of a race: the feed drops old ones.
 *
 *   php spark patterns:build
 */
class BuildPatterns extends BaseCommand
{
    protected $group       = 'Puntino';
    protected $name        = 'patterns:build';
    protected $description = 'Measures past races for the pattern count on the Analysis page (no AI cost).';

    public function run(array $params)
    {
        $analyses = new RaceAnalysisModel();
        $feeds    = new RacingFeeds();
        $reviews  = new RaceReviewService();
        $done     = $failed = 0;

        try {
            foreach ($analyses->unmeasured() as $row) {
                try {
                    $race = $feeds->ladbrokesRace((string) $row['race_id'])['race'] ?? null;
                    $pre  = json_decode((string) $row['pre_race'], true);
                    if (! is_array($race) || empty($race['runners']) || ! is_array($pre)) {
                        throw new \RuntimeException('not in the feed any more');
                    }
                    [$before] = $reviews->beforeRace($race, (string) $row['pre_race']);
                    $analyses->update($row['id'], ['pre_race' => json_encode(MeasuredPoints::addTopics($pre, MeasuredPoints::forField($before)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
                    $done++;
                } catch (Throwable $e) {
                    $failed++;
                    CLI::write("  {$row['race_date']} {$row['race_id']}: " . $e->getMessage(), 'yellow');
                }
            }
        } finally {
            PatternStats::clearCache();
            cache()->delete('patterns_build_lock');
        }

        CLI::write("Races measured: {$done}, failed: {$failed}.", $failed ? 'yellow' : 'green');
    }
}
