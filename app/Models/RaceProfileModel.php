<?php

namespace App\Models;

use App\Libraries\RaceProfiler;
use App\Shared\Traits\HasUlid;
use CodeIgniter\Model;

/**
 * Race and winner profiles (RaceProfiler), one per reviewed saved analysis, and what past winners of races like
 * one have in common (stats(), promptBlock()). Every user's profiles count: a race analysed by several users is
 * counted once.
 */
class RaceProfileModel extends Model
{
    use HasUlid;

    /** Fewest past races for a comparison to be shown at all, and for a narrower match to be preferred. */
    public const MIN_RACES  = 5;
    public const MIN_NARROW = 8;

    /** Columns profiles can be narrowed by. */
    public const SCOPES = ['discipline', 'meeting', 'distance_band', 'track', 'race_class'];

    protected $table         = 'race_profiles';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $allowedFields = [
        'id', 'race_analysis_id', 'user_id', 'race_id', 'race_date', 'discipline', 'meeting', 'distance_band', 'track', 'race_class',
        'field_size', 'pace', 'winner_number', 'winner_market_rank', 'winner_odds', 'winner_barrier_place',
        'winner_run_style', 'winner_type', 'traits', 'profile', 'version',
    ];

    /** Saves (or replaces) the profile of one saved analysis. */
    public function saveFor(array $row, array $profile): void
    {
        $race = $profile['race'] ?? [];
        $w    = $profile['winner'] ?? [];
        $data = [
            'race_analysis_id'     => $row['id'],
            'user_id'              => $row['user_id'],
            'race_id'              => $row['race_id'],
            'race_date'            => $row['race_date'],
            'discipline'           => ($race['discipline'] ?? '') ?: null,
            'meeting'              => ($race['meeting'] ?? '') !== '' ? mb_substr($race['meeting'], 0, 120) : null,
            'distance_band'        => ($race['distance_band'] ?? '') ?: null,
            'track'                => ($race['track'] ?? '') ?: null,
            'race_class'           => ($race['class'] ?? '') ?: null,
            'field_size'           => $race['field_size'] ?? null,
            'pace'                 => $race['pace'] ?? null,
            'winner_number'        => $w['number'] ?? null,
            'winner_market_rank'   => $w['market_rank'] ?? null,
            'winner_odds'          => $w['odds'] ?? null,
            'winner_barrier_place' => $w['barrier_place'] ?? null,
            'winner_run_style'     => isset($w['run_style']) ? strtolower($w['run_style']) : null,
            'winner_type'          => $w['type'] ?? null,
            'traits'               => ($w['traits'] ?? []) !== [] ? ',' . implode(',', $w['traits']) . ',' : null,
            'profile'              => json_encode($profile, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'version'              => (int) ($profile['v'] ?? RaceProfiler::VERSION),
        ];

        $id = $this->where('race_analysis_id', $row['id'])->select('id')->first()['id'] ?? null;
        $id === null ? $this->insert($data) : $this->update($id, $data);
    }

    /**
     * What the winners of past races matching $scope (discipline, meeting, distance_band, track, race_class: '' = any)
     * had in common, including the winning types (RaceProfiler::winnerType()) with a few example winners each.
     *
     * @return array{races: int, traits: array<string, int>, market: array<string, int>, barrier: array<string, int>,
     *               style: array<string, int>, pace: array<string, int>, median_odds: ?float,
     *               types: list<array{key: string, label: string, wins: int, examples: list<string>}>}
     */
    public function stats(array $scope, string $exceptRaceId = ''): array
    {
        $q = $this->select('race_id, race_date, meeting, winner_market_rank, winner_odds, winner_barrier_place, winner_run_style, winner_type, pace, traits, profile')
            ->where('winner_number IS NOT NULL')
            ->orderBy('race_date', 'DESC')->orderBy('id', 'DESC');
        foreach (self::SCOPES as $k) {
            if (($scope[$k] ?? '') !== '') {
                $q->where($k, $scope[$k]);
            }
        }
        if ($exceptRaceId !== '') {
            $q->where('race_id !=', $exceptRaceId); // never show a race its own result
        }

        $rows = [];
        foreach ($q->findAll(2000) as $r) {
            $rows[$r['race_id']] ??= $r; // a race analysed by several users counts once
        }

        $out   = ['races' => count($rows), 'traits' => [], 'market' => [], 'barrier' => [], 'style' => [], 'pace' => [], 'median_odds' => null, 'types' => [],
            'field_races' => 0, 'edges' => [], 'type_edges' => []];
        $odds  = [];
        $types = [];
        $exp   = $act = $expT = $actT = [];
        foreach ($rows as $r) {
            // Against the field: how many winners had each trait / type, and how many chance alone would give
            // (each runner equally likely: runners with it ÷ starters, summed over races). Profiles from v3 on.
            $field = json_decode((string) $r['profile'], true)['field'] ?? null;
            if (is_array($field) && (int) ($field['runners'] ?? 0) > 0) {
                $out['field_races']++;
                $size = (int) $field['runners'];
                $has  = array_filter(explode(',', (string) $r['traits']));
                foreach (array_keys(RaceProfiler::TRAITS) as $t) {
                    if (in_array($t, RaceProfiler::AI_TRAITS, true)) {
                        continue;
                    }
                    $exp[$t] = ($exp[$t] ?? 0) + (int) ($field['traits'][$t] ?? 0) / $size;
                    $act[$t] = ($act[$t] ?? 0) + (in_array($t, $has, true) ? 1 : 0);
                }
                foreach ((array) ($field['types'] ?? []) as $type => $c) {
                    $expT[$type] = ($expT[$type] ?? 0) + (int) $c / $size;
                }
                if (($r['winner_type'] ?? '') !== '') {
                    $actT[$r['winner_type']] = ($actT[$r['winner_type']] ?? 0) + 1;
                }
            }

            if (($r['winner_type'] ?? '') !== '') {
                $types[$r['winner_type']] ??= ['key' => $r['winner_type'], 'label' => RaceProfiler::typeLabel($r['winner_type']), 'wins' => 0, 'examples' => []];
                $types[$r['winner_type']]['wins']++;
                if (count($types[$r['winner_type']]['examples']) < 3) {
                    $w = json_decode((string) $r['profile'], true)['winner'] ?? [];
                    $types[$r['winner_type']]['examples'][] = trim(($w['name'] ?? '?') . ' (' . ($r['meeting'] ?? '') . ', ' . date('j M', strtotime($r['race_date']))
                        . (isset($w['odds']) ? ', $' . rtrim(rtrim(number_format((float) $w['odds'], 2, '.', ''), '0'), '.') : '') . ')');
                }
            }
            foreach (array_filter(explode(',', (string) $r['traits'])) as $t) {
                $out['traits'][$t] = ($out['traits'][$t] ?? 0) + 1;
            }
            $rank = $r['winner_market_rank'] === null ? 'unknown' : ((int) $r['winner_market_rank'] === 1 ? 'favourite' : ((int) $r['winner_market_rank'] <= 3 ? '2nd-3rd' : '4th or longer'));
            $out['market'][$rank] = ($out['market'][$rank] ?? 0) + 1;
            foreach (['barrier' => 'winner_barrier_place', 'style' => 'winner_run_style', 'pace' => 'pace'] as $key => $col) {
                if ($r[$col] !== null && $r[$col] !== '') {
                    $out[$key][$r[$col]] = ($out[$key][$r[$col]] ?? 0) + 1;
                }
            }
            if ($r['winner_odds'] !== null) {
                $odds[] = (float) $r['winner_odds'];
            }
        }

        sort($odds);
        if ($odds !== []) {
            $mid                = intdiv(count($odds), 2);
            $out['median_odds'] = count($odds) % 2 ? $odds[$mid] : round(($odds[$mid - 1] + $odds[$mid]) / 2, 2);
        }
        foreach (['traits', 'market', 'barrier', 'style', 'pace'] as $k) {
            arsort($out[$k]);
        }
        usort($types, static fn ($a, $b) => $b['wins'] <=> $a['wins'] ?: strcmp($a['label'], $b['label']));
        $out['types'] = $types;

        $out['edges']      = self::edges($act, $exp);
        $out['type_edges'] = self::edges($actT, $expT);

        return $out;
    }

    /** A trait or type wins "more than chance" from this lift up, "less" from EDGE_DOWN down, with at least these counts. */
    public const EDGE_UP        = 1.25;
    public const EDGE_DOWN      = 0.8;
    public const EDGE_MIN_WINS  = 2;   // winners with it, for "more often than chance"
    public const EDGE_MIN_EXPECTED = 2.0; // winners chance would give, for "less often than chance"

    /**
     * Actual winners against chance per key: wins, expected and lift (wins ÷ expected), highest lift first.
     *
     * @return array<string, array{wins: int, expected: float, lift: ?float}>
     */
    public static function edges(array $actual, array $expected): array
    {
        $out = [];
        foreach ($expected + $actual as $k => $_) {
            $e = (float) ($expected[$k] ?? 0);
            $a = (int) ($actual[$k] ?? 0);
            if ($e <= 0 && $a === 0) {
                continue;
            }
            $out[$k] = ['wins' => $a, 'expected' => round($e, 2), 'lift' => $e > 0 ? round($a / $e, 2) : null];
        }
        uasort($out, static fn ($x, $y) => [$y['lift'] ?? 99, $y['wins']] <=> [$x['lift'] ?? 99, $x['wins']]);

        return $out;
    }

    /** 'up' when winners had it clearly more often than chance, 'down' clearly less, null otherwise (or too few races). */
    public static function edgeOf(?array $e): ?string
    {
        return match (true) {
            $e === null || $e['lift'] === null                                         => null,
            $e['lift'] >= self::EDGE_UP && $e['wins'] >= self::EDGE_MIN_WINS             => 'up',
            $e['lift'] <= self::EDGE_DOWN && $e['expected'] >= self::EDGE_MIN_EXPECTED   => 'down',
            default                                                                     => null,
        };
    }

    /**
     * Winning types per course, distance band, track or class (within $scope): each group's races and its most
     * common winning types, biggest groups first.
     *
     * @return list<array{group: string, races: int, types: list<array{label: string, wins: int}>}>
     */
    public function breakdown(array $scope, string $by, int $topTypes = 3): array
    {
        if (! in_array($by, ['meeting', 'distance_band', 'track', 'race_class'], true)) {
            return [];
        }

        $q = $this->select("race_id, {$by} AS grp, winner_type")->where('winner_type IS NOT NULL');
        foreach (self::SCOPES as $k) {
            if (($scope[$k] ?? '') !== '' && $k !== $by) {
                $q->where($k, $scope[$k]);
            }
        }

        $seen   = [];
        $groups = [];
        foreach ($q->findAll(5000) as $r) {
            if (isset($seen[$r['race_id']])) {
                continue; // each race once
            }
            $seen[$r['race_id']] = true;
            $g                   = (string) ($r['grp'] ?? '') !== '' ? (string) $r['grp'] : 'not known';
            $groups[$g]['races'] = ($groups[$g]['races'] ?? 0) + 1;
            $groups[$g]['types'][$r['winner_type']] = ($groups[$g]['types'][$r['winner_type']] ?? 0) + 1;
        }

        $out = [];
        foreach ($groups as $g => $d) {
            arsort($d['types']);
            $out[] = ['group' => $g, 'races' => $d['races'], 'types' => array_map(
                static fn ($k, $n) => ['label' => RaceProfiler::typeLabel($k), 'wins' => $n],
                array_keys(array_slice($d['types'], 0, $topTypes, true)), array_slice($d['types'], 0, $topTypes, true),
            )];
        }
        usort($out, static fn ($a, $b) => $b['races'] <=> $a['races'] ?: strcmp($a['group'], $b['group']));

        return $out;
    }

    /** Distinct values of a column for the filters, with race counts: [value => races]. */
    public function options(string $column, string $discipline = ''): array
    {
        if (! in_array($column, ['meeting', 'distance_band', 'track', 'race_class'], true)) {
            return [];
        }
        $q = $this->select("{$column} AS v, COUNT(DISTINCT race_id) AS n")->where("{$column} IS NOT NULL")->groupBy($column)->orderBy($column);
        if ($discipline !== '') {
            $q->where('discipline', $discipline);
        }

        return array_column($q->findAll(), 'n', 'v');
    }

    /**
     * The narrowest set of past races like this one with enough races: same type, distance band and track, then
     * type and distance band, then type only. Null when even the widest has fewer than MIN_RACES.
     *
     * @return array{scope: array, label: string, stats: array}|null
     */
    public function comparable(array $key, string $exceptRaceId = ''): ?array
    {
        $types  = ['T' => 'Thoroughbred', 'G' => 'Greyhound', 'H' => 'Harness'];
        $tiers  = [
            $key,
            ['discipline' => $key['discipline'], 'distance_band' => $key['distance_band'], 'track' => ''],
            ['discipline' => $key['discipline'], 'distance_band' => '', 'track' => ''],
        ];
        $seen = [];
        foreach ($tiers as $i => $scope) {
            if (($scope['discipline'] ?? '') === '' || in_array($scope, $seen, true)) {
                continue;
            }
            $seen[] = $scope;
            $stats  = $this->stats($scope, $exceptRaceId);
            $last   = $i === count($tiers) - 1;
            if ($stats['races'] >= ($last ? self::MIN_RACES : self::MIN_NARROW)) {
                $label = implode(', ', array_filter([
                    $types[$scope['discipline']] ?? $scope['discipline'],
                    $scope['distance_band'],
                    $scope['track'] !== '' ? $scope['track'] . ' track' : '',
                ]));

                return ['scope' => $scope, 'label' => $label, 'stats' => $stats];
            }
        }

        return null;
    }

    /**
     * Past winners of races like this one, for showing next to a review: what share had each trait. Null when there
     * are too few races. The race itself is left out.
     *
     * @return array{label: string, races: int, traits: array<string, int>, market: array<string, int>}|null
     */
    public static function compareFor(array $race, string $raceId): ?array
    {
        try {
            $c = (new self())->comparable(RaceProfiler::preRaceKey($race), $raceId);
        } catch (\Throwable) {
            return null;
        }

        return $c === null ? null : [
            'label'  => $c['label'],
            'races'  => $c['stats']['races'],
            'traits' => $c['stats']['traits'],
            'market' => $c['stats']['market'],
            'edges'  => $c['stats']['edges'],
            'types'  => array_map(static fn ($t) => ['key' => $t['key'], 'label' => $t['label'], 'wins' => $t['wins']], array_slice($c['stats']['types'], 0, 5)),
        ];
    }

    /**
     * The past-winner comparison as a prompt block for the race analysis, or '' when there are too few races. Says
     * when it had to widen to every distance, and lists only winning types seen more than once.
     */
    public function promptBlock(array $race, string $raceId = ''): string
    {
        $key = RaceProfiler::preRaceKey($race);
        $c   = $this->comparable($key, $raceId);
        if ($c === null) {
            return '';
        }

        $text = self::describe($c['stats'], $c['label']);

        if ($key['distance_band'] !== '' && $c['scope']['distance_band'] === '') {
            $text = "Too few reviewed races at this distance ({$key['distance_band']}): these figures cover every distance of this race type, "
                . "so weigh them lightly.\n" . $text;
        }

        // This course on its own, when it has enough races of this type
        $meeting = trim((string) ($race['meeting'] ?? ''));
        if ($meeting !== '') {
            $course = $this->stats(['discipline' => $key['discipline'], 'meeting' => $meeting], $raceId);
            if ($course['races'] >= self::MIN_RACES && ($list = self::typeList($course)) !== '') {
                $text .= "\nAt {$meeting} ({$course['races']} past reviewed races of this type), winning types seen more than once: {$list}.";
            }
        }

        return $text;
    }

    /**
     * Each runner of $race against the winners of past races like it: its type and traits, and the traits that won
     * clearly more or less often than chance there. Empty when there are too few past races.
     *
     * @return array<string, array{profile: string, match: string}> by runner number
     */
    public function runnerMatches(array $race, string $raceId = ''): array
    {
        $c = $this->comparable(RaceProfiler::preRaceKey($race), $raceId);

        return self::matches(RaceProfiler::runners($race), $c['stats'] ?? null);
    }

    /** A trait's lift counts at most this much either way in the profile match score (log2 4 = 2 points). */
    public const SCORE_LIFT_CAP = 4.0;

    /**
     * Profile match score of every runner of $race: how well its type and traits match the winners of past races
     * like it. Null when there are too few past races. Shown next to the runners and given to the AI as context;
     * it does not change the win chances.
     *
     * @return array{basis: string, races: int, best: ?string, runners: array<string, array{score: float, for: list<string>, against: list<string>}>}|null
     */
    public function profileScores(array $race, string $raceId = ''): ?array
    {
        $c = $this->comparable(RaceProfiler::preRaceKey($race), $raceId);
        if ($c === null || $c['stats']['field_races'] <= 0) {
            return null;
        }

        $runners = [];
        foreach (self::matches(RaceProfiler::runners($race), $c['stats']) as $n => $m) {
            $runners[$n] = ['score' => $m['score'], 'for' => $m['for'], 'against' => $m['against']];
        }

        return ['basis' => $c['label'], 'races' => $c['stats']['races'], 'best' => self::bestMatch($runners, $race), 'runners' => $runners];
    }

    /** The runner with the highest score above 0 (scratched runners left out), or null when none scores above 0. */
    public static function bestMatch(array $runners, array $race = []): ?string
    {
        $scratched = [];
        foreach ($race['runners'] ?? [] as $r) {
            if (! empty($r['scratched']) && isset($r['number'])) {
                $scratched[(string) $r['number']] = true;
            }
        }

        $best = null;
        foreach ($runners as $n => $r) {
            if (! isset($scratched[(string) $n]) && $r['score'] > 0 && ($best === null || $r['score'] > $runners[$best]['score'])) {
                $best = (string) $n;
            }
        }

        return $best;
    }

    /**
     * Profile match score of one trait or type: log2 of its lift (wins ÷ what chance would give), counted only when
     * edgeOf() calls it clearly more or less often than chance, capped at SCORE_LIFT_CAP either way.
     */
    public static function scoreOf(?array $e): float
    {
        $edge = self::edgeOf($e);
        if ($edge === null) {
            return 0.0;
        }
        $lift = max(1 / self::SCORE_LIFT_CAP, min(self::SCORE_LIFT_CAP, (float) $e['lift']));

        return $lift > 0 ? log($lift, 2) : -log(self::SCORE_LIFT_CAP, 2);
    }

    /**
     * @param array<string, array{type: string, type_label: string, traits: list<string>}> $runners RaceProfiler::runners()
     * @param array|null                                                                    $stats   stats() of the past races, or null
     *
     * score: the sum of scoreOf() over the runner's traits and type (0 when there are no past races), for / against:
     * the traits behind it.
     *
     * @return array<string, array{profile: string, match: string, score: float, for: list<string>, against: list<string>}>
     */
    public static function matches(array $runners, ?array $stats): array
    {
        $out = [];
        foreach ($runners as $n => $r) {
            $profile = $r['type_label'] . ($r['traits'] !== [] ? '; ' . implode(', ', array_map(
                static fn ($t) => mb_strtolower(RaceProfiler::TRAITS[$t] ?? $t), $r['traits'])) : '');

            $for = $against = [];
            $score = 0.0;
            if ($stats !== null && $stats['field_races'] > 0) {
                $items = [];
                foreach ($r['traits'] as $t) {
                    $items[] = [$stats['edges'][$t] ?? null, mb_strtolower(RaceProfiler::TRAITS[$t] ?? $t)];
                }
                $items[] = [$stats['type_edges'][$r['type']] ?? null, "type {$r['type_label']}"];

                foreach ($items as [$e, $what]) {
                    $edge   = self::edgeOf($e);
                    $score += self::scoreOf($e);
                    if ($edge === 'up') {
                        $for[] = "{$what} ({$e['lift']}x)";
                    } elseif ($edge === 'down') {
                        $against[] = "{$what} ({$e['lift']}x)";
                    }
                }
            }

            $out[(string) $n] = ['profile' => $profile, 'match' => implode('; ', array_filter([
                $for !== [] ? 'won more often than chance: ' . implode(', ', $for) : '',
                $against !== [] ? 'won less often than chance: ' . implode(', ', $against) : '',
            ])), 'score' => round($score, 1), 'for' => $for, 'against' => $against];
        }

        return $out;
    }

    /** "Favourite · on-pace · in form 4 of 13 (31%), …" for the types that won at least twice ('' when none did). */
    public static function typeList(array $s, int $top = 4): string
    {
        $n     = max(1, $s['races']);
        $types = array_filter($s['types'] ?? [], static fn ($t) => $t['wins'] >= self::EDGE_MIN_WINS);

        return implode(', ', array_map(static function ($t) use ($s, $n): string {
            $e = $s['type_edges'][$t['key']] ?? null;

            return "{$t['label']} {$t['wins']} of {$s['races']} (" . round($t['wins'] * 100 / $n) . '%'
                . ($e !== null && $e['lift'] !== null ? ", {$e['lift']}x chance" : '') . ')';
        }, array_slice(array_values($types), 0, $top)));
    }

    /**
     * Stats as text for the analysis: winning types seen more than once, the traits winners had more or less often
     * than the field (lift = winners with it ÷ what chance gives), and the market, barrier and pace of past winners.
     * How the AI rated past winners is left out: that is about the analysis, not the runners.
     */
    public static function describe(array $s, string $label): string
    {
        $n = max(1, $s['races']);
        // Shares of the races where the item is known (not every race has a speed map or barrier)
        $list = static function (array $counts) use ($n): string {
            $known = max(1, array_sum($counts));
            $parts = [];
            foreach ($counts as $k => $c) {
                $parts[] = $k . ' ' . round($c * 100 / $known) . '%';
            }

            return implode(', ', $parts) . ($known < $n ? " (known for {$known} of {$n} races)" : '');
        };
        $name = static fn (string $t) => RaceProfiler::TRAITS[$t] ?? $t;
        $fmt  = static fn (string $t, array $e) => "{$name($t)}: {$e['wins']} winner" . ($e['wins'] === 1 ? '' : 's') . " vs {$e['expected']} by chance ({$e['lift']}x)";

        $up = $down = $flat = [];
        foreach ($s['edges'] ?? [] as $t => $e) {
            match (self::edgeOf($e)) {
                'up'    => $up[] = '- ' . $fmt($t, $e),
                'down'  => $down[] = '- ' . $fmt($t, $e),
                default => $flat[] = mb_strtolower($name($t)),
            };
        }

        $types = self::typeList($s);
        $fr    = (int) ($s['field_races'] ?? 0);

        return implode("\n", array_filter([
            "Profiles of past winners in {$s['races']} reviewed races like this one ({$label}).",
            $types !== '' ? "Winning types (market standing · run style · recent form) seen more than once: {$types}."
                : 'No winning type has won more than once yet: the types carry no signal.',
            $fr > 0 ? "Compared with the whole field in {$fr} of those races (chance = every runner equally likely; 1.5x = won 1.5 times as often as chance):" : '',
            $up !== [] ? "Winners had these more often than chance:\n" . implode("\n", $up) : '',
            $down !== [] ? "Winners had these less often than chance:\n" . implode("\n", $down) : '',
            $fr > 0 && $up === [] && $down === [] ? 'No trait has won clearly more or less often than chance yet.' : '',
            $flat !== [] && $fr > 0 ? 'About as often as chance, or too few races to tell: ' . implode(', ', $flat) . '.' : '',
            $s['market'] ? 'Winner in the market: ' . $list($s['market']) . '.' : '',
            $s['median_odds'] !== null ? 'Median winning price: $' . rtrim(rtrim(number_format($s['median_odds'], 2, '.', ''), '0'), '.') . '.' : '',
            $s['barrier'] ? 'Winner\'s barrier or box (inside/middle/wide): ' . $list($s['barrier']) . '.' : '',
            $s['style'] ? 'Winner\'s run style (speed map): ' . $list($s['style']) . '.' : '',
            $s['pace'] ? 'Pace of those races: ' . $list($s['pace']) . '.' : '',
        ]));
    }
}
