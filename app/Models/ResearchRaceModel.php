<?php

namespace App\Models;

use App\Libraries\RaceProfiler;
use App\Shared\Traits\HasUlid;
use CodeIgniter\Model;

/**
 * Resulted races the Benter model learns from (pulled by ResearchPullService), one per race, shared by every user.
 * Each row keeps every starter (runners JSON), so the model can be trained again without the feed.
 */
class ResearchRaceModel extends Model
{
    use HasUlid;

    /** Bump when starters() keeps more facts: races stored with an older version are pulled again. */
    public const INPUTS_VERSION = 2; // 2: margins, jockeys and trainers

    protected $table         = 'research_races';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $allowedFields = [
        'id', 'race_id', 'race_date', 'start_at', 'discipline', 'country', 'meeting', 'title', 'distance_m', 'distance_band', 'track',
        'race_class', 'field_size', 'winner_number', 'winner_odds', 'inputs_version', 'runners', 'profile',
    ];

    /**
     * Every starter of a race in the compact form stored in `runners`. Also used for races not run yet, so the
     * Benter model sees a race to predict exactly as it saw the races it learnt from.
     *
     * @param array $race RacingFeeds::ladbrokesRace()['race']
     *
     * @return list<array>
     */
    public static function starters(array $race): array
    {
        $byNum = [];
        foreach ($race['runners'] ?? [] as $r) {
            $byNum[(string) ($r['number'] ?? '')] = $r;
        }

        $runners = [];
        foreach (RaceProfiler::runners($race) as $n => $f) {
            $n         = (string) $n; // numeric array keys come back as integers
            $r         = $byNum[$n] ?? [];
            $runners[] = array_filter([
                'n'      => $n,
                'name'   => (string) ($r['name'] ?? ''),
                'pos'    => isset($r['position']) ? (int) $r['position'] : null,
                'mar'    => $r['margin'] ?? null,
                'jock'   => trim((string) ($r['jockey'] ?? '')),
                'train'  => trim((string) ($r['trainer'] ?? '')),
                'odds'   => $f['odds'],
                'open'   => isset($r['open_odds']) && $r['open_odds'] > 1 ? (float) $r['open_odds'] : null,
                'rank'   => $f['rank'],
                'bar'    => is_numeric($r['barrier'] ?? null) ? (int) $r['barrier'] : null,
                'place'  => $f['place'],
                'settle' => $r['settling'] ?? null,
                'style'  => self::style($r['settling'] ?? null),
                'move'   => $f['move'],
                'form'   => $f['form'],
                'prize'  => $f['prize'],
                'best'   => $f['best'],
                'kg'     => $f['weight'],
                'type'   => $f['type'],
                'traits' => $f['traits'],
            ], static fn ($v) => $v !== null && $v !== '' && $v !== []);
        }

        return $runners;
    }

    /** Run style from the speed map's place in running (9 = leading, 1 = last), named as the feed does. */
    private static function style(?int $settling): ?string
    {
        return match (true) {
            $settling === null => null,
            $settling >= 8     => 'leader',
            $settling === 7    => 'pace',
            $settling === 6    => 'off pace',
            $settling >= 4     => 'midfield',
            $settling === 3    => 'off midfield',
            default            => 'backmarker',
        };
    }

    /**
     * The row for one resulted race: RacingFeeds::ladbrokesRace()['race'] plus the meeting's date and country.
     * Null when the race has no winner (abandoned, or no result yet).
     */
    public static function rowFor(string $raceId, array $race, string $date, string $country): ?array
    {
        $profile = RaceProfiler::profile($race, null, []);
        $runners = self::starters($race);

        $winner = $profile['winner'] ?? null;
        if ($winner === null || $runners === []) {
            return null;
        }
        $p = $profile['race'] ?? [];

        return [
            'race_id'       => $raceId,
            'race_date'     => $date,
            'start_at'      => isset($race['start']) && strtotime((string) $race['start']) ? gmdate('Y-m-d H:i:s', strtotime((string) $race['start'])) : null,
            'discipline'    => ($p['discipline'] ?? '') ?: null,
            'country'       => $country !== '' ? mb_substr($country, 0, 10) : null,
            'meeting'       => ($p['meeting'] ?? '') !== '' ? mb_substr($p['meeting'], 0, 120) : null,
            'title'         => ($p['title'] ?? '') !== '' ? mb_substr($p['title'], 0, 200) : null,
            'distance_m'    => $p['distance_m'] ?? null,
            'distance_band' => ($p['distance_band'] ?? '') ?: null,
            'track'         => ($p['track'] ?? '') ?: null,
            'race_class'    => ($p['class'] ?? '') ?: null,
            'field_size'    => $p['field_size'] ?? null,
            'winner_number' => (string) $winner['number'],
            'winner_odds'   => $winner['odds'] ?? null,
            'inputs_version' => self::INPUTS_VERSION,
            'runners'       => json_encode($runners, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'profile'       => json_encode($profile, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
    }

    /** Which of these race ids are stored already, with the Benter model's inputs (races saved before those were kept are pulled again). */
    public function storedIds(array $raceIds): array
    {
        if ($raceIds === []) {
            return [];
        }

        return array_column($this->select('race_id')->whereIn('race_id', $raceIds)->where('inputs_version', self::INPUTS_VERSION)->findAll(), 'race_id');
    }

    /** Saves a rowFor() row, replacing the race if it is stored already. */
    public function store(array $row): void
    {
        $old = $this->select('id')->where('race_id', $row['race_id'])->first();
        $old === null ? $this->insert($row) : $this->update($old['id'], $row);
    }

    /**
     * The newest races of one type in running order (oldest first), for training the Benter model.
     *
     * @return list<array{race_date: string, country: ?string, runners: string}>
     */
    public function trainingRows(string $discipline, int $limit): array
    {
        return array_reverse($this->select('race_date, country, runners')->where('discipline', $discipline)->where('inputs_version', self::INPUTS_VERSION)
            ->orderBy('race_date', 'DESC')->orderBy('start_at', 'DESC')->orderBy('race_id', 'DESC')->findAll($limit));
    }

    /** Races of one type stored with the Benter model's inputs. */
    public function countTraining(string $discipline): int
    {
        return $this->where('discipline', $discipline)->where('inputs_version', self::INPUTS_VERSION)->countAllResults();
    }
}
