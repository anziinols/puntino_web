<?php

namespace App\Libraries;

/**
 * Profiles of a resulted race and of its winner, made when a saved analysis is reviewed.
 *
 * Facts only, worked out from the race data (no AI): the conditions, the market and the pace of the race, and who won
 * it (barrier, market rank, price move, run style, recent form, class, AI rank). Each winner also gets "traits": short
 * comparable tags such as "favourite" or "led", so profiles of many races can be counted against each other
 * (RaceProfileModel::stats()) and shown to the AI before it analyses a similar race.
 *
 * Odds are the pre-race prices the analysis saw (race_analyses.pre_race) when there is a snapshot, because the live
 * feed holds post-race prices once a race has run.
 */
class RaceProfiler
{
    /** Bump when the profile shape changes, so old profiles can be rebuilt (spark profiles:build). */
    public const VERSION = 4; // 3: field base rates (profile.field) for comparing winners with the whole field; 4: every speed map label read, in the right order

    /**
     * The parts of a winning type (winnerType()): market standing, run style and recent form. Barrier is left out of
     * the type on purpose (it is counted separately), so types stay few enough to compare across a handful of races.
     */
    public const TYPE_PARTS = [
        'market' => ['favourite' => 'Favourite', 'fancied' => 'Fancied (2nd-3rd in market)', 'mid' => 'Mid-priced', 'outsider' => 'Outsider ($15+)', 'unpriced' => 'Unpriced'],
        'style'  => ['on_pace' => 'on-pace', 'midfield' => 'midfield', 'closer' => 'closer (behind midfield)', 'unknown' => 'run style unknown'],
        'form'   => ['in_form' => 'in form', 'out_of_form' => 'out of form', 'unraced' => 'first start or no form'],
    ];

    /**
     * Run styles from the speed map, from the front of the field to the back. "Off pace" is just behind the pace, ahead of
     * midfield: the feed's settling_lengths run leader 8-9, pace 7, off pace 6, midfield 4-5, off midfield 3, backmarker 1-2.
     */
    public const RUN_STYLES = ['leader' => 'Leader', 'on pace' => 'On pace', 'off pace' => 'Off pace', 'midfield' => 'Midfield', 'off midfield' => 'Off midfield', 'backmarker' => 'Backmarker'];

    /** Trait labels, also the order they are listed in. */
    public const TRAITS = [
        'favourite'        => 'Favourite',
        'market_top3'      => 'Top 3 in the market',
        'outsider'         => 'Outsider ($15+)',
        'firmed'           => 'Firmed in the market',
        'drifted'          => 'Drifted in the market',
        'inside'           => 'Inside barrier or box',
        'wide'             => 'Wide barrier or box',
        'led'              => 'Leader on the speed map',
        'on_pace'          => 'On pace on the speed map',
        'back'             => 'Behind midfield on the speed map',
        'last_start_win'   => 'Won its last start',
        'last_start_place' => 'Placed (2nd-3rd) last start',
        'in_form'          => '2+ wins in its last 5',
        'first_up'         => 'First start or no form',
        'top_earner'       => 'Top-3 prize money in the field',
        'fastest'          => 'Fastest best time in the field',
        'ai_top'           => 'The AI rated it 1st',
        'ai_tipped'        => 'Tipped by the AI',
    ];

    /**
     * @param array      $race     RacingFeeds::ladbrokesRace()['race'], resulted
     * @param array|null $preRace  decoded race_analyses.pre_race (odds and AI chances when analysed)
     * @param array      $analysis decoded race_analyses.analysis
     *
     * @return array{v: int, race: array, winner: array|null}
     */
    public static function profile(array $race, ?array $preRace, array $analysis): array
    {
        $disc = (string) ($race['discipline'] ?? '');
        $ctx  = self::field($race, $preRace);

        $field   = $ctx['field'];
        $size    = $ctx['size'];
        $market  = $ctx['market'];
        $prizes  = $ctx['prizes'];
        $times   = $ctx['times'];
        $snap    = $ctx['snap'];
        $aiRanks = self::ranks(array_map(static fn ($f) => $f['ai'], $field), false);
        $styles  = array_count_values(array_filter(array_column($field, 'style')));

        // Every starter's traits and type, counted over the field: the base rates winners are compared with
        $runners = [];
        foreach (array_keys($field) as $n) {
            $runners[(string) $n] = self::runnerFacts((string) $n, $ctx, $disc);
        }
        $fieldCounts = ['runners' => $size, 'traits' => [], 'types' => []];
        foreach ($runners as $f) {
            foreach ($f['traits'] as $t) {
                $fieldCounts['traits'][$t] = ($fieldCounts['traits'][$t] ?? 0) + 1;
            }
            $fieldCounts['types'][$f['type']] = ($fieldCounts['types'][$f['type']] ?? 0) + 1;
        }

        $favs    = array_keys(array_filter($market, static fn ($rank) => $rank === 1));
        $favOdds = $favs !== [] ? $field[$favs[0]]['odds'] : null;
        $leaders = $styles['leader'] ?? 0;

        $finish = [];
        foreach ($field as $n => $f) {
            if (! empty($f['r']['position'])) {
                $finish[(int) $f['r']['position']][] = (string) $n;
            }
        }
        ksort($finish);
        $winners = $finish[1] ?? [];
        $winner  = $winners[0] ?? null;
        $second  = $finish[2][0] ?? null;

        $favPlace = null;
        foreach ($favs as $fav) {
            $p        = $field[$fav]['r']['position'] ?? null;
            $favPlace = $p ? min($favPlace ?? 99, (int) $p) : $favPlace;
        }

        $info = self::info($race['info'] ?? []);

        $raceProfile = array_filter([
            'discipline'     => $disc,
            'meeting'        => (string) ($race['meeting'] ?? ''),
            'title'          => (string) ($race['title'] ?? ''),
            'distance_m'     => self::num($race['distance'] ?? null) !== null ? (int) $race['distance'] : null,
            'distance_band'  => self::distanceBand($disc, self::num($race['distance'] ?? null)),
            'track'          => $info['track'],
            'start'          => $info['start'],
            'class'          => self::raceClass((string) ($race['title'] ?? '')),
            'field_size'     => $size,
            'favourite'      => $favs !== [] ? array_map(static fn ($n) => '#' . $n . ' ' . $field[$n]['r']['name'], $favs) : null,
            'favourite_odds' => $favOdds,
            'market'         => $favOdds === null ? null : ($favOdds <= 2.0 ? 'strong favourite' : ($favOdds <= 3.5 ? 'clear favourite' : 'open')),
            'under_10'       => count(array_filter($field, static fn ($f) => $f['odds'] !== null && $f['odds'] < 10)),
            'speed_map'      => $styles !== [] ? self::styleCounts($styles) : null,
            'pace'           => $styles === [] ? null : ($leaders >= 3 ? 'hot' : ($leaders === 2 ? 'genuine' : 'soft')),
            'favourite_finished' => $favPlace,
            'winner_odds'    => $winner !== null ? $field[$winner]['odds'] : null,
            'margin'         => $second !== null ? ($field[$second]['r']['note'] ?? '') : null,
            'dead_heat'      => count($winners) > 1 ?: null,
            'odds_from'      => $snap !== [] ? 'pre-race snapshot' : 'post-race feed',
        ], static fn ($v) => $v !== null && $v !== '' && $v !== []);

        if ($winner === null) {
            return ['v' => self::VERSION, 'race' => $raceProfile, 'winner' => null, 'field' => $fieldCounts];
        }

        $w     = $field[$winner];
        $form  = $runners[$winner]['form'];
        $role  = self::tippedAs($analysis, $winner);
        $rank  = $market[$winner] ?? null;
        $place = $runners[$winner]['place'];

        // The runner's own traits, then how the AI rated it (kept for the review, never shown back to the analysis)
        $traits = [...$runners[$winner]['traits'], ...array_keys(array_filter([
            'ai_top'    => ($aiRanks[$winner] ?? null) === 1,
            'ai_tipped' => $role !== null,
        ]))];

        $winnerProfile = array_filter([
            'number'        => $winner,
            'name'          => (string) ($w['r']['name'] ?? ''),
            'barrier'       => self::num($w['r']['barrier'] ?? null) !== null ? (int) $w['r']['barrier'] : null,
            'barrier_place' => $place,
            'age'           => self::num($w['r']['age'] ?? null) !== null ? (int) $w['r']['age'] : null,
            'sex'           => (string) ($w['r']['sex'] ?? ''),
            'weight_kg'     => $w['weight'],
            'weight_rank'   => $w['weight'] !== null ? (self::ranks(array_map(static fn ($f) => $f['weight'], $field), false)[$winner] ?? null) : null,
            'jockey'        => (string) ($w['r']['jockey'] ?? ''),
            'trainer'       => (string) ($w['r']['trainer'] ?? ''),
            'sire'          => self::sire($w['r']['details'] ?? []),
            'odds'          => $w['odds'],
            'market_rank'   => $rank,
            'price_move'    => $w['move'],
            'run_style'     => $w['style'] !== null ? self::RUN_STYLES[$w['style']] : null,
            'form'          => (string) ($w['r']['form'] ?? ''),
            'last_start'    => $form['last'],
            'wins_last5'    => $form['wins5'],
            'places_last5'  => $form['places5'],
            'best_time'     => $w['best'],
            'best_time_rank' => $times[$winner] ?? null,
            'prize_money'   => $w['prize'],
            'prize_rank'    => $prizes[$winner] ?? null,
            'ai_chance'     => $w['ai'],
            'ai_rank'       => $aiRanks[$winner] ?? null,
            'tipped_as'     => $role,
            'traits'        => $traits,
        ], static fn ($v) => $v !== null && $v !== '' && $v !== []);

        $winnerProfile['type']       = $runners[$winner]['type'];
        $winnerProfile['type_label'] = $runners[$winner]['type_label'];

        return ['v' => self::VERSION, 'race' => $raceProfile, 'winner' => $winnerProfile, 'field' => $fieldCounts];
    }

    /** Traits about how the AI rated a winner: kept in reviews, but never compared with the field or shown to the analysis. */
    public const AI_TRAITS = ['ai_top', 'ai_tipped'];

    /**
     * Before the race: every starter's type and traits, worked out the same way as a winner's, by runner number,
     * plus the facts behind them (odds, market rank, barrier place, run style, price move).
     * Odds are the current feed prices unless a pre-race snapshot is given.
     *
     * @return array<string, array{type: string, type_label: string, traits: list<string>, odds: ?float, rank: ?int, place: ?string, style: ?string, move: ?string, form: array, prize: ?float, best: ?float, weight: ?float}>
     */
    public static function runners(array $race, ?array $preRace = null): array
    {
        $ctx = self::field($race, $preRace);
        $out = [];
        foreach ($ctx['field'] as $n => $field) {
            $f               = self::runnerFacts((string) $n, $ctx, (string) ($race['discipline'] ?? ''));
            $out[(string) $n] = ['type' => $f['type'], 'type_label' => $f['type_label'], 'traits' => $f['traits'],
                'odds' => $field['odds'], 'rank' => $ctx['market'][$n] ?? null, 'place' => $f['place'], 'style' => $field['style'], 'move' => $field['move'],
                'form' => $f['form'], 'prize' => $field['prize'], 'best' => $field['best'], 'weight' => $field['weight']];
        }

        return $out;
    }

    /**
     * The starters (not scratched) with the facts profiles use, and their ranks within the field.
     *
     * @return array{field: array<string, array>, size: int, market: array, prizes: array, times: array, snap: array}
     */
    private static function field(array $race, ?array $preRace): array
    {
        $snap = [];
        foreach ((array) ($preRace['runners'] ?? []) as $s) {
            if (isset($s['n'])) {
                $snap[(string) $s['n']] = $s;
            }
        }

        $field = [];
        foreach ($race['runners'] ?? [] as $r) {
            if (! empty($r['scratched']) || ! isset($r['number'])) {
                continue;
            }
            $n         = (string) $r['number'];
            $odds      = $snap !== [] ? self::num($snap[$n]['odd'] ?? null) : self::num($r['odds'] ?? null);
            $field[$n] = [
                'r'      => $r,
                'odds'   => $odds !== null && $odds > 1 ? $odds : null,
                'ai'     => self::num($snap[$n]['prob'] ?? null),
                'style'  => self::style($r['details'] ?? []),
                'move'   => self::move($r['details'] ?? []),
                'best'   => self::bestTime($r['details'] ?? []),
                'prize'  => self::prize($r['details'] ?? []),
                'weight' => self::num(str_replace('kg', '', (string) ($r['weight'] ?? ''))),
            ];
        }

        return [
            'field'  => $field,
            'size'   => count($field),
            'market' => self::ranks(array_map(static fn ($f) => $f['odds'], $field), true),
            'prizes' => self::ranks(array_map(static fn ($f) => $f['prize'], $field), false),
            'times'  => self::ranks(array_map(static fn ($f) => $f['best'], $field), true),
            'snap'   => $snap,
        ];
    }

    /**
     * One starter's traits (without the AI ones), type, form and barrier place.
     *
     * @return array{traits: list<string>, type: string, type_label: string, form: array, place: ?string}
     */
    private static function runnerFacts(string $n, array $ctx, string $disc): array
    {
        $f     = $ctx['field'][$n];
        $form  = self::form((string) ($f['r']['form'] ?? ''));
        $rank  = $ctx['market'][$n] ?? null;
        $place = self::barrierPlace($disc, self::num($f['r']['barrier'] ?? null), $ctx['size']);

        $traits = array_keys(array_filter([
            'favourite'        => $rank === 1,
            'market_top3'      => $rank !== null && $rank <= 3,
            'outsider'         => $f['odds'] !== null && $f['odds'] >= 15,
            'firmed'           => $f['move'] === 'firmed',
            'drifted'          => $f['move'] === 'drifted',
            'inside'           => $place === 'inside',
            'wide'             => $place === 'wide',
            'led'              => self::styleTrait($f['style']) === 'led',
            'on_pace'          => self::styleTrait($f['style']) === 'on_pace',
            'back'             => self::styleTrait($f['style']) === 'back',
            'last_start_win'   => $form['last'] === 1,
            'last_start_place' => in_array($form['last'], [2, 3], true),
            'in_form'          => $form['wins5'] >= 2,
            'first_up'         => $form['starts'] === 0,
            'top_earner'       => isset($ctx['prizes'][$n]) && $ctx['prizes'][$n] <= 3 && $ctx['size'] > 3,
            'fastest'          => ($ctx['times'][$n] ?? null) === 1,
        ]));
        $type = self::winnerType($rank, $f['odds'], $f['style'], $form);

        return ['traits' => $traits, 'type' => $type['key'], 'type_label' => $type['label'], 'form' => $form, 'place' => $place];
    }

    /**
     * The winning type: market standing | run style | recent form, e.g. "favourite|on_pace|in_form" labelled
     * "Favourite · on-pace · in form". In form = finished in the first 3 last start, or won 2+ of its last 5.
     *
     * @param array{last: ?int, wins5: int, places5: int, starts: int} $form
     *
     * @return array{key: string, label: string}
     */
    public static function winnerType(?int $marketRank, ?float $odds, ?string $style, array $form): array
    {
        $market = match (true) {
            $marketRank === null      => 'unpriced',
            $marketRank === 1         => 'favourite',
            $marketRank <= 3          => 'fancied',
            $odds !== null && $odds >= 15 => 'outsider',
            default                   => 'mid',
        };
        $run = match ($style) {
            'leader', 'on pace', 'pace', 'off pace' => 'on_pace',
            'midfield'                              => 'midfield',
            'off midfield', 'backmarker'            => 'closer',
            default                                 => 'unknown',
        };
        $shape = match (true) {
            $form['starts'] === 0                                          => 'unraced',
            ($form['last'] !== null && $form['last'] <= 3) || $form['wins5'] >= 2 => 'in_form',
            default                                                        => 'out_of_form',
        };

        return [
            'key'   => "{$market}|{$run}|{$shape}",
            'label' => self::typeLabel("{$market}|{$run}|{$shape}"),
        ];
    }

    /** The trait a run style gives, or null (off pace and midfield have none of their own). */
    public static function styleTrait(?string $style): ?string
    {
        return match ($style) {
            'leader'                     => 'led',
            'on pace', 'pace'            => 'on_pace',
            'off midfield', 'backmarker' => 'back',
            default                      => null,
        };
    }

    /** "favourite|on_pace|in_form" → "Favourite · on-pace · in form" (unknown run style left out). */
    public static function typeLabel(string $key): string
    {
        [$market, $run, $shape] = array_pad(explode('|', $key), 3, '');
        $parts = [self::TYPE_PARTS['market'][$market] ?? $market];
        if ($run !== 'unknown') {
            $parts[] = self::TYPE_PARTS['style'][$run] ?? $run;
        }
        $parts[] = self::TYPE_PARTS['form'][$shape] ?? $shape;

        return implode(' · ', array_filter($parts));
    }

    /** The parts of a race's profile known before it runs: used to find past races like it. */
    public static function preRaceKey(array $race): array
    {
        $disc = (string) ($race['discipline'] ?? '');

        return [
            'discipline'    => $disc,
            'distance_band' => self::distanceBand($disc, self::num($race['distance'] ?? null)),
            'track'         => self::info($race['info'] ?? [])['track'],
        ];
    }

    /** Distance bands per race type, upper limit in metres => label. */
    private static function bands(string $disc): array
    {
        return match ($disc) {
            'G'     => [350 => 'short (to 350m)', 450 => 'middle (351-450m)', 99999 => 'long (451m+)'],
            'H'     => [1800 => 'sprint (to 1800m)', 2300 => 'middle (1801-2300m)', 99999 => 'long (2301m+)'],
            default => [1100 => 'short sprint (to 1100m)', 1400 => 'sprint (1101-1400m)', 1800 => 'middle (1401-1800m)', 99999 => 'staying (1801m+)'],
        };
    }

    /**
     * Short band names for one race type (T, H, G), short name => full label, e.g. 'staying' => 'staying (1801m+)'.
     * Guidelines limited to a distance band store the short name.
     */
    public static function bandNames(string $disc): array
    {
        if (! in_array($disc, ['T', 'H', 'G'], true)) {
            return [];
        }
        $out = [];
        foreach (self::bands($disc) as $label) {
            $out[self::bandKey($label)] = $label;
        }

        return $out;
    }

    /** 'staying (1801m+)' => 'staying'; '' stays ''. */
    public static function bandKey(string $label): string
    {
        return trim(preg_replace('/\s*\(.*$/', '', $label) ?? '');
    }

    /** Distance bands per race type; '' when unknown. */
    public static function distanceBand(string $disc, ?float $m): string
    {
        if ($m === null || $m <= 0) {
            return '';
        }

        foreach (self::bands($disc) as $max => $label) {
            if ($m <= $max) {
                return $label;
            }
        }

        return '';
    }

    /**
     * Inside, middle or wide. Greyhound boxes 1-2 are inside and 7-8 wide; for horses and harness the field is split
     * in thirds by barrier (barriers above the field size, after scratchings, count as wide).
     */
    public static function barrierPlace(string $disc, ?float $barrier, int $size): ?string
    {
        if ($barrier === null || $barrier < 1 || $size < 2) {
            return null;
        }
        if ($disc === 'G') {
            return $barrier <= 2 ? 'inside' : ($barrier >= 7 ? 'wide' : 'middle');
        }

        return $barrier <= ceil($size / 3) ? 'inside' : ($barrier > ceil($size * 2 / 3) ? 'wide' : 'middle');
    }

    /** Class from the race name, e.g. "maiden", "benchmark 58", "grade 5", or ''. */
    public static function raceClass(string $title): string
    {
        $t = strtolower($title);

        return match (true) {
            (bool) preg_match('/\bgroup\s*([123])\b/', $t, $m)                            => 'group ' . $m[1],
            str_contains($t, 'listed')                                                    => 'listed',
            (bool) preg_match('/\b(mdn|maiden)\b/', $t)                                   => 'maiden',
            (bool) preg_match('/\b(bm|benchmark)\s*(\d{2,3})\b/', $t, $m)                 => 'benchmark ' . $m[2],
            (bool) preg_match('/\b(class|cl)\s*(\d)\b/', $t, $m)                          => 'class ' . $m[2],
            (bool) preg_match('/\b(grade|gr)\s*(\d)\b/', $t, $m)                          => 'grade ' . $m[2],
            (bool) preg_match('/\b(nov|novice)\b/', $t)                                   => 'novice',
            (bool) preg_match('/\b(rest|restricted)\b/', $t)                              => 'restricted',
            (bool) preg_match('/\b(hcp|handicap)\b/', $t)                                 => 'handicap',
            default                                                                       => '',
        };
    }

    /**
     * Recent form from an Australian form string, most recent start on the right: last finishing position
     * (0 = 10th or worse), wins and top-3 finishes in the last 5 starts, and the number of starts shown.
     * Letters (x = spell, f = fell, etc.) are skipped.
     *
     * @return array{last: ?int, wins5: int, places5: int, starts: int}
     */
    public static function form(string $form): array
    {
        $clean  = (string) preg_replace('/\D/', '', $form);
        $digits = $clean === '' ? [] : array_map('intval', str_split($clean));
        $last5  = array_slice($digits, -5);
        $last   = $digits !== [] ? end($digits) : null;

        return [
            'last'    => $last === null ? null : ($last === 0 ? 10 : $last),
            'wins5'   => count(array_filter($last5, static fn ($d) => $d === 1)),
            'places5' => count(array_filter($last5, static fn ($d) => $d >= 1 && $d <= 3)),
            'starts'  => count($digits),
        ];
    }

    /**
     * Rank 1..n of each value (lowest first when $lowFirst); equal values share a rank, nulls get none.
     *
     * @param array<string, float|null> $values
     *
     * @return array<string, int>
     */
    public static function ranks(array $values, bool $lowFirst): array
    {
        $known = array_filter($values, static fn ($v) => $v !== null);
        $ranks = [];
        foreach ($known as $k => $v) {
            $ranks[$k] = 1 + count(array_filter($known, static fn ($o) => $lowFirst ? $o < $v - 1e-9 : $o > $v + 1e-9));
        }

        return $ranks;
    }

    /** Track condition (first word, e.g. good, soft, heavy) and harness start type from the race info lines. */
    private static function info(array $info): array
    {
        $out = ['track' => '', 'start' => ''];
        foreach ($info as $line) {
            if (preg_match('/^Track:\s*([A-Za-z]+)/', (string) $line, $m)) {
                $out['track'] = strtolower($m[1]);
            } elseif (preg_match('/^Start:\s*(.+)$/', (string) $line, $m)) {
                $out['start'] = strtolower(trim($m[1]));
            }
        }

        return $out;
    }

    private static function style(array $details): ?string
    {
        foreach ($details as $d) {
            if (preg_match('/^Speed map:\s*(.+)$/i', (string) $d, $m)) {
                $s = strtolower(trim($m[1]));
                $s = $s === 'pace' ? 'on pace' : $s; // the feed says "Pace"

                return isset(self::RUN_STYLES[$s]) ? $s : null;
            }
        }

        return null;
    }

    private static function styleCounts(array $styles): array
    {
        $out = [];
        foreach (self::RUN_STYLES as $key => $label) {
            if (! empty($styles[$key])) {
                $out[$label] = $styles[$key];
            }
        }

        return $out;
    }

    private static function move(array $details): ?string
    {
        foreach ($details as $d) {
            if (preg_match('/^Price moves:.*\((firmed|drifted|steady)\)/i', (string) $d, $m)) {
                return strtolower($m[1]);
            }
        }

        return null;
    }

    private static function bestTime(array $details): ?float
    {
        foreach ($details as $d) {
            if (preg_match('/^Best time:\s*([\d.]+)s/i', (string) $d, $m)) {
                return (float) $m[1];
            }
        }

        return null;
    }

    private static function prize(array $details): ?float
    {
        foreach ($details as $d) {
            if (preg_match('/^Prize money:\s*\$([\d,]+)/i', (string) $d, $m)) {
                return (float) str_replace(',', '', $m[1]);
            }
        }

        return null;
    }

    private static function sire(array $details): string
    {
        foreach ($details as $d) {
            if (preg_match('/^Breeding:\s*(.+?)\s+–/u', (string) $d, $m)) {
                return mb_substr(trim($m[1]), 0, 80);
            }
        }

        return '';
    }

    /** The call that named this runner: "pick 1".."pick 4", "value", "roughie", or null. */
    private static function tippedAs(array $analysis, string $number): ?string
    {
        foreach ($analysis['picks'] ?? [] as $i => $p) {
            if ((string) ($p['number'] ?? '') === $number) {
                return 'pick ' . ($i + 1);
            }
        }
        foreach (['value', 'roughie'] as $role) {
            if ((string) ($analysis[$role]['number'] ?? '') === $number) {
                return $role;
            }
        }

        return null;
    }

    private static function num(mixed $v): ?float
    {
        return is_numeric($v) ? (float) $v : null;
    }
}
