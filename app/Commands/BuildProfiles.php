<?php

namespace App\Commands;

use App\Libraries\RaceProfiler;
use App\Libraries\RacingFeeds;
use App\Models\RaceAnalysisModel;
use App\Models\RaceProfileModel;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Throwable;

/**
 * Builds race and winner profiles (RaceProfiler) for reviewed saved analyses that have none yet, or an older
 * profile version. New reviews make their own; this fills in races reviewed before profiles existed. No AI is
 * called: the profile facts come from the race data (the AI's one-line profiles only come with a new review).
 *
 *   php spark profiles:build          missing or outdated profiles only
 *   php spark profiles:build --all    rebuild every reviewed race
 */
class BuildProfiles extends BaseCommand
{
    protected $group       = 'Puntino';
    protected $name        = 'profiles:build';
    protected $description = 'Builds race and winner profiles for reviewed races that have none (no AI cost).';
    protected $usage       = 'profiles:build [--all]';
    protected $options     = ['--all' => 'Rebuild every reviewed race, not only missing or outdated profiles.'];

    public function run(array $params)
    {
        $analyses = new RaceAnalysisModel();
        $profiles = new RaceProfileModel();
        $feeds    = new RacingFeeds();
        $all      = CLI::getOption('all') !== null || array_key_exists('all', $params);

        $done = $profiles->select('race_analysis_id, version')->findAll();
        $have = array_column($done, 'version', 'race_analysis_id');
        $rows = $analyses->select('id, user_id, source, race_id, race_date, analysis, pre_race, review')
            ->where('reviewed_at IS NOT NULL')->orderBy('race_date', 'ASC')->findAll();

        $built = $failed = $skipped = 0;
        foreach ($rows as $row) {
            if (! $all && (int) ($have[$row['id']] ?? 0) >= RaceProfiler::VERSION) {
                $skipped++;

                continue;
            }

            try {
                $race = $feeds->ladbrokesRace((string) $row['race_id'])['race'] ?? null;
                if (! is_array($race) || empty($race['resulted'])) {
                    throw new \RuntimeException('no result in the feed');
                }

                $profile = RaceProfiler::profile(
                    $race,
                    json_decode((string) $row['pre_race'], true) ?: null,
                    json_decode((string) $row['analysis'], true) ?: [],
                );
                $profiles->saveFor($row, $profile);

                // Also on the saved review, so the form guide and the chat show it
                $review = json_decode((string) $row['review'], true);
                if (is_array($review)) {
                    $review['profile'] = $profile;
                    $review['profile_compare'] = RaceProfileModel::compareFor($race, (string) $row['race_id']);
                    $analyses->update($row['id'], ['review' => json_encode($review, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
                }
                $built++;
            } catch (Throwable $e) {
                $failed++;
                CLI::write("  {$row['race_date']} {$row['race_id']}: " . $e->getMessage(), 'yellow');
            }
        }

        CLI::write("Profiles built: {$built}, failed: {$failed}, already up to date: {$skipped}.", $failed ? 'yellow' : 'green');
    }
}
