<?php

namespace App\Libraries;

use App\Models\RaceAnalysisModel;

/**
 * Which measured advantages and risks (MeasuredPoints) really go with winning, counted over every settled race against
 * what the odds at analysis time already expected, and whether analysing closer to the jump makes better tips.
 *
 * A single race always has an explanation afterwards; only a count over many races shows if a pattern is worth using.
 * With some 40 patterns tested at once a few look good by luck, so "proven" asks for a lot (see verdict()), and only
 * proven patterns are given to the race analysis (promptBlock()).
 */
class PatternStats
{
    public const LABELS = [
        'time'   => ['Among the fastest best times', 'Among the slowest best times'],
        'form'   => ['Good recent placings', 'Poor recent placings'],
        'jockey' => ['Jockey wins more than the field\'s average', 'Jockey wins less than the field\'s average'],
        'price'  => ['Price firmed 10% or more', 'Price drifted 10% or more'],
        'weight' => ['Carries 1.5kg+ less than average', 'Carries 1.5kg+ more than average'],
        'pace'   => ['Only likely leader', 'One of 3+ likely leaders'],
        'draw'   => ['Drawn in the 2 inside places', 'Drawn in the 2 widest places'],
        'prize'  => ['Top third on prize money', 'Bottom third on prize money'],
    ];

    /** Runners a pattern needs before it is judged, and how far from luck it must be (standard errors). */
    public const MIN_RUNNERS = 100;
    public const MIN_Z       = 3.0;

    /** Minutes to the jump when analysed: label => [from, to]. */
    public const TIMING = ['0-5 min' => [0, 5], '6-15 min' => [6, 15], 'Over 15 min' => [16, PHP_INT_MAX]];

    private const CACHE_KEY = 'pattern_stats_prompt_';
    private const CACHE_TTL = 3600;

    /**
     * @param list<array> $rows settled race_analyses rows: race_id, race_date, discipline, analysis, pre_race, outcome, minutes_to_jump
     *
     * @return array{races: int, unmeasured: int, patterns: list<array>, timing: list<array>, timingTest: ?array, sameRaces: array{races: int, then: int, final: int}}
     */
    public static function build(array $rows): array
    {
        usort($rows, static fn ($a, $b) => [$a['race_date'], $a['race_id']] <=> [$b['race_date'], $b['race_id']]);

        $races = $seen = $timing = [];
        $same  = ['races' => 0, 'then' => 0, 'final' => 0];
        $unmeasured = 0;
        foreach ($rows as $row) {
            if (($row['variant'] ?? '') === 'merger') {
                continue; // made from the other two: it would count the same analysis twice
            }
            $race = self::race($row);
            if ($race === null) {
                continue;
            }
            self::addTiming($timing, $race, $row);
            if (isset($seen[$row['race_id']])) {
                continue; // analysed by several users: the runners count once
            }
            $seen[$row['race_id']] = true;
            self::addSameRace($same, $race, $row);
            if ($race['measured']) {
                $races[] = $race;
            } else {
                $unmeasured++;
            }
        }

        $sum  = [];
        $half = intdiv(count($races), 2);
        foreach ($races as $i => $race) {
            foreach ($race['runners'] as $r) {
                foreach ([0 => $r['up'], 1 => $r['dn']] as $side => $topics) {
                    foreach ($topics as $topic) {
                        foreach (['', $race['type']] as $type) {
                            $s = &$sum[$type][$topic][$side];
                            $s ??= ['runners' => 0, 'wins' => 0, 'expected' => 0.0, 'var' => 0.0, 'halves' => [0.0, 0.0]];
                            $s['runners']++;
                            $s['wins']     += $r['won'];
                            $s['expected'] += $r['p'];
                            $s['var']      += $r['p'] * (1 - $r['p']);
                            $s['halves'][$i < $half ? 0 : 1] += $r['won'] - $r['p'];
                            unset($s);
                        }
                    }
                }
            }
        }

        $patterns = [];
        foreach ($sum as $type => $topics) {
            foreach ($topics as $topic => $sides) {
                foreach ($sides as $side => $s) {
                    if (! isset(self::LABELS[$topic])) {
                        continue;
                    }
                    $z          = $s['var'] > 0 ? ($s['wins'] - $s['expected']) / sqrt($s['var']) : 0.0;
                    $patterns[] = [
                        'type' => (string) $type, 'topic' => $topic, 'side' => $side === 0 ? 'advantage' : 'risk', 'label' => self::LABELS[$topic][$side],
                        'runners' => $s['runners'], 'wins' => $s['wins'], 'expected' => round($s['expected'], 1),
                        'rate' => round($s['wins'] / $s['runners'] * 100, 1), 'expectedRate' => round($s['expected'] / $s['runners'] * 100, 1),
                        'z' => round($z, 1), 'verdict' => self::verdict($s['runners'], $z, $s['halves']),
                    ];
                }
            }
        }
        usort($patterns, static fn ($a, $b) => abs($b['z']) <=> abs($a['z']));

        return ['races' => count($races), 'unmeasured' => $unmeasured, 'patterns' => $patterns, 'sameRaces' => $same] + self::timing($timing);
    }

    /**
     * proven = enough runners, further from the odds than luck explains even with this many patterns tested, and the
     * same way in the earlier and the later half of the races. Otherwise "few" (too few runners) or "none".
     */
    public static function verdict(int $runners, float $z, array $halves): string
    {
        if ($runners < self::MIN_RUNNERS) {
            return 'few';
        }

        return abs($z) >= self::MIN_Z && $halves[0] * $z > 0 && $halves[1] * $z > 0 ? 'proven' : 'none';
    }

    /**
     * The proven patterns of this race type for the analysis prompt, or '' when there are none: the AI is told nothing
     * then, so luck cannot steer the tips.
     */
    public static function promptBlock(string $type): string
    {
        $key  = self::CACHE_KEY . preg_replace('/\W/', '', $type);
        $text = cache($key);
        if (! is_string($text)) {
            $rows = (new RaceAnalysisModel())->select('race_id, variant, race_date, discipline, analysis, pre_race, outcome, minutes_to_jump')
                ->where('discipline', $type)->where('settled_at IS NOT NULL')->findAll();
            $text = self::describe(self::build($rows)['patterns'], $type);
            cache()->save($key, $text, self::CACHE_TTL);
        }

        return $text;
    }

    /** The proven patterns of one race type, one line each. */
    public static function describe(array $patterns, string $type): string
    {
        $lines = [];
        foreach ($patterns as $p) {
            if ($p['type'] === $type && $p['verdict'] === 'proven') {
                $lines[] = "- {$p['label']} (\"measured\" {$p['side']}): {$p['runners']} runners won {$p['rate']}%, the odds expected {$p['expectedRate']}%.";
            }
        }

        return implode("\n", $lines);
    }

    /** Forget the saved prompt texts: past races were measured. */
    public static function clearCache(): void
    {
        foreach (array_keys(AnalysisStats::DISCIPLINES) as $type) {
            cache()->delete(self::CACHE_KEY . $type);
        }
    }

    /** One settled race with its runners' chance by the odds when analysed; null without a winner or a usable market. */
    private static function race(array $row): ?array
    {
        $out  = json_decode((string) $row['outcome'], true) ?: [];
        $snap = json_decode((string) $row['pre_race'], true) ?: [];
        $pre  = array_column((array) ($snap['runners'] ?? []), null, 'n');

        $field = $ran = [];
        foreach ((array) ($out['runners'] ?? []) as $r) {
            if (isset($r['n']) && empty($r['scr'])) {
                $n       = (string) $r['n'];
                $ran[$n] = (int) ($r['pos'] ?? 0);
                $field[] = ['number' => $n, 'odds' => $pre[$n]['odd'] ?? null]; // runners scratched since are left out of the market
            }
        }
        $market  = MarketOdds::chances($field);
        $winners = count(array_filter($ran, static fn ($p) => $p === 1));
        if ($market === null || $winners === 0) {
            return null;
        }

        $runners = [];
        foreach ($market as $n => $p) {
            $n = (string) $n;
            // A dead heat is shared, so every race still has one winner
            $runners[$n] = ['p' => $p, 'won' => $ran[$n] === 1 ? 1 / $winners : 0, 'up' => $pre[$n]['up'] ?? [], 'dn' => $pre[$n]['dn'] ?? []];
        }

        return ['type' => (string) $row['discipline'], 'runners' => $runners, 'measured' => ! empty($snap['measured']), 'positions' => $ran,
            'final' => MarketOdds::chances(array_map(static fn ($r) => ['number' => $r['n'] ?? null, 'odds' => $r['odd'] ?? null, 'scratched' => ! empty($r['scr'])], (array) $out['runners']))];
    }

    /**
     * Races analysed 6+ minutes before the start: did the two shortest prices then, and at the end, include the winner?
     * The same races on both sides, so this shows what waiting itself is worth.
     */
    private static function addSameRace(array &$same, array $race, array $row): void
    {
        if (! is_numeric($row['minutes_to_jump'] ?? null) || (int) $row['minutes_to_jump'] < 6 || $race['final'] === null) {
            return;
        }
        $hit = static function (array $chances) use ($race): int {
            arsort($chances);

            return HitRule::score(array_map('strval', array_keys(array_slice($chances, 0, HitRule::TOP, true))), $race['positions'])['hit'] ? 1 : 0;
        };
        $same['races']++;
        $same['then']  += $hit(array_map(static fn ($r) => $r['p'], $race['runners']));
        $same['final'] += $hit($race['final']);
    }

    private static function addTiming(array &$timing, array $race, array $row): void
    {
        $min = $row['minutes_to_jump'] ?? null;
        if (! is_numeric($min) || (int) $min < 0) {
            return; // not known, or analysed after the start
        }
        $picks = HitRule::picks(json_decode((string) $row['analysis'], true) ?: []);
        if ($picks === []) {
            return;
        }
        $expected = 0.0; // the chance the odds gave these two picks: some races are simply easier
        foreach (array_slice($picks, 0, HitRule::TOP) as $n) {
            $expected += $race['runners'][(string) $n]['p'] ?? 0;
        }
        foreach (self::TIMING as $label => [$from, $to]) {
            if ((int) $min >= $from && (int) $min <= $to) {
                foreach (['', $race['type']] as $type) {
                    $t = &$timing[$type][$label];
                    $t ??= ['races' => 0, 'hits' => 0, 'expected' => 0.0, 'var' => 0.0];
                    $t['races']++;
                    $t['hits']     += HitRule::score($picks, $race['positions'])['hit'] ? 1 : 0;
                    $t['expected'] += $expected;
                    $t['var']      += $expected * (1 - $expected);
                    unset($t);
                }
            }
        }
    }

    /** Hit rate by minutes to the jump, against the chance the odds gave the same picks. */
    private static function timing(array $timing): array
    {
        $list = [];
        foreach (['', 'T', 'G', 'H'] as $type) {
            foreach (array_keys(self::TIMING) as $label) {
                if (isset($timing[$type][$label])) {
                    $t      = $timing[$type][$label];
                    $list[] = ['type' => $type, 'label' => $label, 'races' => $t['races'], 'hits' => $t['hits'],
                        'rate' => round($t['hits'] / $t['races'] * 100, 1), 'expectedRate' => round($t['expected'] / $t['races'] * 100, 1)];
                }
            }
        }

        // Is close to the jump better than 6-15 minutes before, once the difficulty of the races is taken out?
        $test = null;
        [$a, $b] = [$timing['']['0-5 min'] ?? null, $timing['']['6-15 min'] ?? null];
        if ($a !== null && $b !== null && $a['races'] >= 30 && $b['races'] >= 30) {
            $extra = static fn (array $t) => ($t['hits'] - $t['expected']) / $t['races'] * 100;
            $se    = sqrt($a['var'] / $a['races'] ** 2 + $b['var'] / $b['races'] ** 2) * 100;
            $diff  = $extra($a) - $extra($b);
            $test  = ['raw' => round($a['hits'] / $a['races'] * 100 - $b['hits'] / $b['races'] * 100, 1), 'diff' => round($diff, 1),
                'z' => $se > 0 ? round($diff / $se, 1) : 0.0, 'clear' => $se > 0 && abs($diff / $se) >= self::MIN_Z, 'hint' => $se > 0 && abs($diff / $se) >= 2];
        }

        return ['timing' => $list, 'timingTest' => $test];
    }
}
