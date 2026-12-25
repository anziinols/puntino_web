<?php

namespace App\Libraries;

use App\Models\RaceAnalysisModel;

/**
 * Hit / miss statistics for the Analysis page, worked out from settled saved analyses
 * (RaceAnalysisModel::settledFor). Pure: no database or feed access.
 *
 * One verdict per analysis (HitRule): a HIT when the winner is pick 1 or pick 2; lower picks, value and
 * roughie do not count. Otherwise a MISS.
 * Beside it, 'missed' averages how far all the tips, value and roughie included, missed the first places (HitRule::missed), hits included.
 * Separately, caughtBy says which call (if any) named the winner, and the profiles compare the winners the AI
 * named with the ones it did not (profile keys 'hit' = named, 'miss' = not named).
 */
class AnalysisStats
{
    public const DISCIPLINES = ['T' => 'Thoroughbred', 'G' => 'Greyhound', 'H' => 'Harness'];
    public const ROLES       = ['p1' => 'Pick 1', 'p2' => 'Pick 2', 'p3' => 'Pick 3', 'p4' => 'Pick 4', 'value' => 'Value', 'roughie' => 'Roughie'];
    public const BUCKETS     = ['1' => '1st', '2' => '2nd', '3' => '3rd', '4' => '4th', 'out' => 'Unplaced', 'scr' => 'Scratched'];

    /** Whether the race had odds when it was analysed (analysis 'baseline'); older analyses did not record it. */
    public const ODDS = ['with' => 'With odds', 'none' => 'No odds', 'merger' => 'Merger', 'unknown' => 'Not recorded (older)'];

    /** Fewest shared races before compare() calls one kind of analysis clearly better. */
    public const MIN_COMPARED = 30;

    public function build(array $rows): array
    {
        $out = [
            'races' => 0, 'hits' => 0, 'misses' => 0, 'abandoned' => 0, 'unavailable' => 0,
            'named' => 0, 'notNamed' => 0,                                           // the winner was / was not one of the calls
            'topWon' => 0,
            'missed' => ['sum' => 0.0, 'races' => 0],                                // sum of missed %; races = those that could be judged
            'caughtBy' => array_fill_keys(array_keys(self::ROLES), 0),               // which call named the winner
            'tally'    => array_fill_keys(array_keys(self::ROLES), array_fill_keys(array_keys(self::BUCKETS), 0)),
            'byModel' => [], 'byDiscipline' => [], 'byOdds' => [], 'byVariant' => [],
            'profiles' => ['all' => ['hit' => [], 'miss' => []]],
            'recent' => [],
            // Only analyses that had odds; mergers only when there is nothing else, or their races would count twice. The market alone under the same hit rule: its market order as the picks, so a hit when the winner was one of its top 2
            'market' => ['races' => 0, 'hits' => 0, 'favWon' => 0, 'aiHits' => 0, 'aiTopWon' => 0, 'preRace' => 0,
                // Races with other top 2 picks than the market: hits only one side had
                'differ' => 0, 'aiOnly' => 0, 'mktOnly' => 0,
                'aiExotics' => HitRule::NO_EXOTICS, 'mktExotics' => HitRule::NO_EXOTICS,
                // Runners the AI moved up / down from their market chance: how many won, and how many the market expected
                'up' => ['runners' => 0, 'won' => 0, 'expected' => 0.0], 'down' => ['runners' => 0, 'won' => 0, 'expected' => 0.0],
                // Return on one unit on the win of each, at the odds the AI saw
                'bets' => ['ai' => ['bets' => 0, 'back' => 0.0], 'fav' => ['bets' => 0, 'back' => 0.0], 'value' => ['bets' => 0, 'back' => 0.0]]],
            // Exotic bets the picks would have won (HitRule::exotics); races = those that could be judged
            'exotics' => HitRule::NO_EXOTICS,
        ];

        $variantOf   = static fn (array $row): string => $row['variant'] ?? RaceAnalysisModel::variantOf(json_decode((string) $row['analysis'], true) ?: []);
        $onlyMergers = array_unique(array_map($variantOf, $rows)) === ['merger'];

        foreach ($rows as $row) {
            $outcome = json_decode((string) $row['outcome'], true) ?: [];
            $field   = $this->field($outcome['runners'] ?? []);
            $winner  = $this->winner($field);

            if (($outcome['status'] ?? '') !== 'resulted' || $winner === null) {
                $out[($outcome['status'] ?? '') === 'abandoned' ? 'abandoned' : 'unavailable']++;
                continue;
            }

            $analysis = json_decode((string) $row['analysis'], true) ?: [];
            $disc     = $row['discipline'] ?: '?';
            $roles    = $this->roles($analysis);

            // Where every call finished
            foreach ($roles as $role => $p) {
                $out['tally'][$role][$this->bucket($field[(string) $p['number']] ?? null)]++;
            }

            // The verdict: the winner is pick 1 or pick 2 (HitRule)
            $score = HitRule::score(HitRule::picks($analysis), array_map(static fn ($r) => empty($r['scr']) ? ($r['pos'] ?? null) : null, $field));
            $hit   = $score['hit'];

            // Which call (if any) named the winner. Picks first, then value, then roughie.
            $caughtBy = null;
            foreach ($roles as $role => $p) {
                if ((string) $p['number'] === (string) $winner['n']) {
                    $caughtBy = $role;
                    break;
                }
            }
            $topWon = isset($roles['p1']) && (string) $roles['p1']['number'] === (string) $winner['n'];

            $out['races']++;
            $out[$hit ? 'hits' : 'misses']++;
            $out[$caughtBy !== null ? 'named' : 'notNamed']++;
            $out['topWon'] += $topWon ? 1 : 0;
            if ($caughtBy !== null) {
                $out['caughtBy'][$caughtBy]++;
            }

            // The market's own picks, from the odds the AI saw (pre-race snapshot) or else the final odds. An analysis made
            // without odds is compared with the final odds in its groups only, and kept out of "AI against the market"
            $noOdds    = RaceAnalysisService::madeWithoutOdds($analysis);
            $variant   = $variantOf($row);
            $vsMarket  = ! $noOdds && ($variant !== 'merger' || $onlyMergers);
            $positions = array_map(static fn ($r) => empty($r['scr']) ? ($r['pos'] ?? null) : null, $field);
            $market    = self::marketPicks($noOdds ? [] : (json_decode((string) ($row['pre_race'] ?? ''), true) ?: []), $field, count(HitRule::picks($analysis)));
            if ($market !== null) {
                $mHit = HitRule::score($market['picks'], $positions)['hit'];
            }
            if ($market !== null && $vsMarket) {
                $out['market']['races']++;
                $out['market']['hits']     += $mHit ? 1 : 0;
                $out['market']['favWon']   += in_array((string) $winner['n'], $market['favourites'], true) ? 1 : 0;
                $out['market']['aiHits']   += $hit ? 1 : 0;
                $out['market']['aiTopWon'] += $topWon ? 1 : 0;
                $out['market']['preRace']  += $market['preRace'] ? 1 : 0;
            }

            $missed  = HitRule::missed(HitRule::tips($analysis), $positions);
            $exotics = HitRule::exotics(HitRule::picks($analysis), $positions);
            if ($market !== null && $vsMarket) {
                HitRule::addExotics($out['market']['aiExotics'], $exotics);
                HitRule::addExotics($out['market']['mktExotics'], HitRule::exotics($market['picks'], $positions));
                if (array_diff(array_slice(HitRule::picks($analysis), 0, HitRule::TOP), array_slice($market['picks'], 0, HitRule::TOP)) !== []) {
                    $out['market']['differ']++;
                    $out['market']['aiOnly']  += $hit && ! $mHit ? 1 : 0;
                    $out['market']['mktOnly'] += $mHit && ! $hit ? 1 : 0;
                }
                $this->addPrices($out['market'], json_decode((string) ($row['pre_race'] ?? ''), true) ?: [], $field, $analysis, $market['picks'][0]);
            }
            HitRule::addExotics($out['exotics'], $exotics);
            if ($missed !== null) {
                $out['missed']['sum'] += $missed;
                $out['missed']['races']++;
            }

            foreach (['byModel' => $row['model'], 'byDiscipline' => $disc, 'byVariant' => $variant,
                'byOdds' => $noOdds ? 'none' : ($variant === 'merger' ? 'merger' : (isset($analysis['baseline']) ? 'with' : 'unknown'))] as $group => $key) {
                $g = &$out[$group][$key];
                $g ??= ['races' => 0, 'hits' => 0, 'misses' => 0, 'topWon' => 0, 'missed' => ['sum' => 0.0, 'races' => 0], 'odds' => [], 'mktRaces' => 0, 'mktHits' => 0, 'exotics' => HitRule::NO_EXOTICS];
                $g['races']++;
                HitRule::addExotics($g['exotics'], $exotics);
                $g[$hit ? 'hits' : 'misses']++;
                $g['topWon'] += $topWon ? 1 : 0;
                if ($market !== null) {
                    $g['mktRaces']++;
                    $g['mktHits'] += $mHit ? 1 : 0;
                }
                if ($missed !== null) {
                    $g['missed']['sum'] += $missed;
                    $g['missed']['races']++;
                }
                if (isset($winner['odd'])) {
                    $g['odds'][] = $winner['odd'];
                }
                unset($g);
            }

            // Profile of the winner: named by a call ('hit' side) or not ('miss' side)
            $named  = $caughtBy !== null;
            $traits = $this->traits($winner, $named ? $roles[$caughtBy] : null, $row['source'], $outcome['distance'] ?? null);
            $out['profiles']['all'][$named ? 'hit' : 'miss'][] = $traits;
            $out['profiles'][$disc][$named ? 'hit' : 'miss'][] = $traits;

            $top = $roles['p1'] ?? null;
            $out['recent'][] = [
                'id' => $row['id'], 'raceId' => $row['race_id'] ?? $row['id'], 'variant' => $variant, 'date' => $row['race_date'], 'race' => $row['race_title'], 'meeting' => $row['meeting'], 'discipline' => $disc,
                'model' => $row['model'], 'noOdds' => $noOdds, 'hit' => $hit, 'score' => $score, 'missed' => $missed, 'exotics' => $exotics, 'caughtBy' => $caughtBy,
                'winner' => ['number' => $winner['n'], 'name' => $winner['nm'] ?? '', 'odds' => $winner['odd'] ?? null],
                'top' => $top, 'topPos' => $top ? $this->bucket($field[(string) $top['number']] ?? null) : null,
            ];
        }

        foreach (['byModel', 'byDiscipline', 'byOdds', 'byVariant'] as $group) {
            foreach ($out[$group] as &$g) {
                $g['odds'] = $this->median($g['odds']);
            }
            unset($g);
            uasort($out[$group], static fn ($a, $b) => $b['races'] <=> $a['races']);
        }

        foreach ($out['profiles'] as $key => $sides) {
            $out['profiles'][$key] = ['hit' => $this->profile($sides['hit'] ?? []), 'miss' => $this->profile($sides['miss'] ?? [])];
        }

        return $out;
    }

    /**
     * The analyses with odds, without odds and the merger against each other, on the same races only: over different
     * races an easy set would look like a better analysis. Uses the races that have all three; until there are any,
     * those with the first two.
     *
     * @param list<array> $rows   settled analyses of every variant
     * @param list<array> $recent build($rows)['recent']
     *
     * @return array{variants: list<string>, races: int, groups: array<string, array>, alone: array<string, int>,
     *               lead: ?array{best: string, next: string, diff: int, clear: bool}, list: list<array<string, array>>}
     */
    public function compare(array $rows, array $recent): array
    {
        $races = [];
        foreach ($recent as $r) {
            $races[$r['raceId']][$r['variant']] = $r;
        }

        foreach ([array_keys(RaceAnalysisModel::VARIANTS), ['odds', 'no_odds']] as $variants) {
            $same = array_filter($races, static fn ($r) => array_diff($variants, array_keys($r)) === []);
            if ($same !== []) {
                break;
            }
        }

        $groups = $this->build(array_values(array_filter($rows, static fn ($row) => isset($same[$row['race_id'] ?? '']) && in_array($row['variant'], $variants, true))))['byVariant'];
        $groups = array_replace(array_flip(array_keys(array_intersect_key(RaceAnalysisModel::VARIANTS, $groups))), $groups);
        $hits   = array_map(static fn ($g) => $g['hits'], $groups);
        $alone  = array_fill_keys(array_keys($groups), 0); // races only this one hit
        foreach ($same as $r) {
            $hit = array_keys(array_filter($variants, static fn ($v) => $r[$v]['hit']));
            if (count($hit) === 1) {
                $alone[$variants[$hit[0]]]++;
            }
        }

        $lead = null;
        if ($same !== []) {
            arsort($hits);
            [$best, $next] = array_keys($hits);
            $diff   = $hits[$best] - $hits[$next];
            $differ = count(array_filter($same, static fn ($r) => $r[$best]['hit'] !== $r[$next]['hit'])); // only these can tell them apart
            $lead   = ['best' => $best, 'next' => $next, 'diff' => $diff, 'clear' => count($same) >= self::MIN_COMPARED && $diff > 0 && $diff ** 2 >= 4 * $differ];
        }

        // The list shows every race with at least two of them
        return ['variants' => $variants, 'races' => count($same), 'groups' => $groups, 'alone' => $alone, 'lead' => $lead,
            'list' => array_values(array_filter($races, static fn ($r) => count($r) > 1))];
    }

    /** Average missed % of a 'missed' total; null when no race could be judged. */
    public static function averageMissed(array $missed): ?float
    {
        return $missed['races'] > 0 ? $missed['sum'] / $missed['races'] : null;
    }

    // ---------------- per race ----------------

    /**
     * Adds one race to the market comparison's 'up', 'down' and 'bets', from the prices the AI saw (none without a
     * pre-race snapshot). Runners scratched since are left out: their bets are refunded.
     */
    private function addPrices(array &$m, array $preRace, array $field, array $analysis, string $favourite): void
    {
        $odds = $seen = [];
        foreach ((array) ($preRace['runners'] ?? []) as $r) {
            $n = (string) ($r['n'] ?? '');
            if (isset($field[$n]) && empty($field[$n]['scr']) && is_numeric($r['odd'] ?? null) && $r['odd'] > 0) {
                $odds[$n] = (float) $r['odd'];
                $seen[$n] = $r;
            }
        }
        $won   = static fn (string $n): bool => (int) ($field[$n]['pos'] ?? 0) === 1;
        $total = array_sum(array_column($seen, 'mkt'));

        foreach ($total > 0 ? $seen : [] as $n => $r) {
            if (! empty($r['adj']) && isset($r['mkt'])) {
                $side = $r['adj'] > 0 ? 'up' : 'down';
                $m[$side]['runners']++;
                $m[$side]['won']      += $won((string) $n) ? 1 : 0;
                $m[$side]['expected'] += $r['mkt'] / $total;
            }
        }

        foreach (['ai' => HitRule::picks($analysis)[0] ?? '', 'fav' => $favourite, 'value' => (string) ($analysis['value']['number'] ?? '')] as $bet => $n) {
            if (isset($odds[$n])) {
                $m['bets'][$bet]['bets']++;
                $m['bets'][$bet]['back'] += $won($n) ? $odds[$n] : 0;
            }
        }
    }

    /**
     * The market's top $n runners, shortest price first (ties by runner number), and its favourite(s). Uses the odds
     * the analysis was made on (pre-race snapshot) when it has them, else the final odds in the result. Null when
     * there are no odds or no picks to match.
     *
     * @return array{picks: list<string>, favourites: list<string>, preRace: bool}|null
     */
    public static function marketPicks(array $preRace, array $field, int $n): ?array
    {
        if ($n <= 0) {
            return null;
        }

        $odds = [];
        foreach ((array) ($preRace['runners'] ?? []) as $r) {
            if (is_array($r) && isset($r['n']) && is_numeric($r['odd'] ?? null) && $r['odd'] > 0) {
                $odds[(string) $r['n']] = (float) $r['odd'];
            }
        }
        $pre = $odds !== [];

        if (! $pre) {
            foreach ($field as $num => $r) {
                if (empty($r['scr']) && is_numeric($r['odd'] ?? null) && $r['odd'] > 0) {
                    $odds[(string) $num] = (float) $r['odd'];
                }
            }
        }
        if ($odds === []) {
            return null;
        }

        uksort($odds, static fn ($a, $b) => [$odds[$a], (int) $a] <=> [$odds[$b], (int) $b]);
        $min = min($odds);

        return [
            'picks'      => array_map('strval', array_slice(array_keys($odds), 0, $n)),
            'favourites' => array_map('strval', array_keys(array_filter($odds, static fn ($o) => abs($o - $min) < 0.0001))),
            'preRace'    => $pre,
        ];
    }

    /**
     * What the reviewed analyses relied on, for the Guidelines page: 'references' = each guideline, the past-race case
     * notes and the winner profiles they cited, and how those races went (countReferences()); 'learning' = analyses that
     * were shown case notes (race_analyses.case_ids) against those that were not.
     *
     * @param list<array> $rows reviewed analyses (RaceAnalysisModel::reviewed)
     *
     * @return array{references: list<array>, learning: array{with: array, without: array}}
     */
    public static function citations(array $rows): array
    {
        $refs     = [];
        $none     = ['races' => 0, 'hits' => 0, 'topWon' => 0];
        $learning = ['with' => $none, 'without' => $none];

        foreach ($rows as $row) {
            $analysis  = json_decode((string) $row['analysis'], true) ?: [];
            $review    = json_decode((string) $row['review'], true) ?: [];
            $positions = (array) ($review['positions'] ?? []);
            $hit       = ReviewInsightsService::hit($review, $analysis);

            self::countReferences($refs, $analysis, $review, $hit, $positions);

            $l = &$learning[self::hadCases($row['case_ids'] ?? null) ? 'with' : 'without'];
            $l['races']++;
            $l['hits']   += $hit ? 1 : 0;
            $l['topWon'] += (int) ($positions[HitRule::picks($analysis)[0] ?? ''] ?? 0) === 1 ? 1 : 0;
            unset($l);
        }

        uasort($refs, static fn ($a, $b) => [$b['analyses'], $a['label']] <=> [$a['analyses'], $b['label']]);

        return ['references' => array_values($refs), 'learning' => $learning];
    }

    /**
     * Adds one analysis's cited references to $refs. A guideline is counted by its text (the same wording in two
     * guideline versions is one row); case notes and winner profiles are one row each. Per row: analyses citing it and
     * their hits, picks citing it and how many finished in the top N (N = number of picks), and the post-race review's
     * verdicts on it (helped / hurt / no effect).
     *
     * @param array<string, int|string|null> $positions runner number => finishing position
     */
    public static function countReferences(array &$refs, array $analysis, array $review, bool $hit, array $positions): void
    {
        $places = count(HitRule::picks($analysis));
        $keys   = [];   // ref id => row key
        $once   = [];   // row keys already counted for this analysis (C1 and C2 are both "case")

        foreach ((array) ($analysis['references'] ?? []) as $r) {
            if (! is_array($r) || ! isset($r['ref'], $r['kind'])) {
                continue;
            }
            [$key, $label] = match ($r['kind']) {
                'guideline' => ['g:' . mb_strtolower((string) $r['text']), (string) $r['text']],
                'case'      => ['case', 'Past race reviews (case notes)'],
                default     => ['profiles', 'Winner profiles of past races'],
            };
            $keys[$r['ref']] = $key;

            $refs[$key] ??= ['label' => $label, 'kind' => $r['kind'], 'analyses' => 0, 'hits' => 0, 'picks' => 0, 'picksPlaced' => 0,
                'helped' => 0, 'hurt' => 0, 'noEffect' => 0];
            if (! isset($once[$key])) {
                $once[$key] = true;
                $refs[$key]['analyses']++;
                $refs[$key]['hits'] += $hit ? 1 : 0;
            }
        }

        // Picks that cited each reference, and whether they finished in the top N
        $cited = [];
        foreach (array_slice(array_values((array) ($analysis['picks'] ?? [])), 0, 4) as $p) {
            foreach (is_array($p) ? (array) ($p['refs'] ?? []) : [] as $ref) {
                if (isset($keys[$ref]) && ! isset($cited[$keys[$ref] . '|' . $p['number']])) {
                    $cited[$keys[$ref] . '|' . $p['number']] = true;
                    $pos = (int) ($positions[(string) $p['number']] ?? 0);
                    $refs[$keys[$ref]]['picks']++;
                    $refs[$keys[$ref]]['picksPlaced'] += $pos >= 1 && $pos <= $places ? 1 : 0;
                }
            }
        }

        foreach ((array) ($review['references_check'] ?? []) as $c) {
            $key = is_array($c) ? ($keys[$c['ref'] ?? ''] ?? null) : null;
            $v   = ['helped' => 'helped', 'hurt' => 'hurt', 'no_effect' => 'noEffect'][$c['verdict'] ?? ''] ?? null;
            if ($key !== null && $v !== null) {
                $refs[$key][$v]++;
            }
        }
    }

    /** True when the analysis was shown case notes (race_analyses.case_ids holds a non-empty JSON list). */
    public static function hadCases(?string $caseIds): bool
    {
        $ids = json_decode((string) $caseIds, true);

        return is_array($ids) && $ids !== [];
    }

    /** The AI's calls in order: picks 1–4, then value and roughie. */
    private function roles(array $analysis): array
    {
        $roles = [];
        foreach (array_slice(array_values($analysis['picks'] ?? []), 0, 4) as $i => $p) {
            $roles['p' . ($i + 1)] = $p;
        }
        foreach (['value', 'roughie'] as $r) {
            if (! empty($analysis[$r]['number'])) {
                $roles[$r] = $analysis[$r];
            }
        }

        return $roles;
    }

    /** Runners by number, each with its market rank (1 = favourite) and the field size. */
    private function field(array $runners): array
    {
        $byNumber = [];
        foreach ($runners as $r) {
            if (isset($r['n'])) {
                $byNumber[(string) $r['n']] = $r;
            }
        }

        $priced = array_filter($byNumber, static fn ($r) => empty($r['scr']) && isset($r['odd']) && $r['odd'] > 0);
        uasort($priced, static fn ($a, $b) => $a['odd'] <=> $b['odd']);
        $rank = 0;
        foreach (array_keys($priced) as $n) {
            $byNumber[$n]['rank'] = ++$rank;
        }
        $size = count(array_filter($byNumber, static fn ($x) => empty($x['scr'])));

        return array_map(static fn ($r) => $r + ['fieldSize' => $size], $byNumber);
    }

    private function winner(array $field): ?array
    {
        foreach ($field as $r) {
            if ((int) ($r['pos'] ?? 0) === 1) {
                return $r;
            }
        }

        return null;
    }

    private function bucket(?array $run): string
    {
        if ($run === null || ! empty($run['scr'])) {
            return 'scr';
        }
        $pos = (int) ($run['pos'] ?? 0);

        return $pos >= 1 && $pos <= 4 ? (string) $pos : 'out';
    }

    /** The winner's characteristics; $call is the AI call that named it (null when missed). */
    private function traits(array $run, ?array $call, string $source, ?int $distance): array
    {
        $recent = $this->recentPlaces((string) ($run['frm'] ?? ''), $source);
        $last5  = array_slice($recent, 0, 5);

        return [
            'odds'       => $run['odd'] ?? null,
            'rank'       => $run['rank'] ?? null,
            'barrier'    => isset($run['bar']) && is_numeric($run['bar']) ? (int) $run['bar'] : null,
            'last'       => $recent[0] ?? null,                       // 0 = unplaced
            'wins5'      => $last5 ? count(array_filter($last5, static fn ($p) => $p === 1)) : null,
            'confidence' => $call['confidence'] ?? '',
            'age'        => isset($run['age']) && is_numeric($run['age']) ? (int) $run['age'] : null,
            'weight'     => isset($run['wt']) && is_numeric($w = rtrim((string) $run['wt'], 'kg')) ? (float) $w : null,
            'fieldSize'  => $run['fieldSize'] ?? null,
            'distance'   => $distance,
            'jockey'     => trim((string) ($run['j'] ?? '')),
            'trainer'    => trim((string) ($run['t'] ?? '')),
        ];
    }

    /**
     * Finishing places from a form string, most recent first (0 = unplaced / fell / DQ).
     * Ladbrokes (AU) form reads oldest → newest ("x" = spell, 0 = tenth or worse);
     * PMU "musique" reads newest → oldest, as place + discipline pairs, with "(24)" year marks.
     */
    private function recentPlaces(string $form, string $source): array
    {
        if ($source === 'pmu') {
            preg_match_all('/([0-9A-Z])[a-z]/', preg_replace('/\(\d+\)/', '', $form), $m);

            return array_map(static fn ($c) => ctype_digit($c) ? (int) $c : 0, $m[1]);
        }

        $runs = str_split(preg_replace('/[^0-9a-wyz]/i', '', $form)); // drop spells (x) and separators

        return array_reverse(array_map(static fn ($c) => ctype_digit($c) ? (int) $c : 0, $runs === [''] ? [] : $runs));
    }

    // ---------------- aggregates ----------------

    private function profile(array $list): array
    {
        $n = count($list);
        if ($n === 0) {
            return ['n' => 0];
        }

        $col  = static fn (string $k) => array_values(array_filter(array_column($list, $k), static fn ($v) => $v !== null && $v !== ''));
        $avg  = static fn (array $v) => $v ? array_sum($v) / count($v) : null;
        $pct  = static fn (array $v, callable $test) => $v ? 100 * count(array_filter($v, $test)) / count($v) : null;
        $bar  = $col('barrier');
        $last = $col('last');
        $conf = $col('confidence');

        return [
            'n'          => $n,
            'odds'       => $this->median($col('odds')),
            'favourite'  => $pct($col('rank'), static fn ($r) => $r === 1),
            'rank'       => $avg($col('rank')),
            'barInside'  => $pct($bar, static fn ($b) => $b <= 3),
            'barMiddle'  => $pct($bar, static fn ($b) => $b >= 4 && $b <= 6),
            'barWide'    => $pct($bar, static fn ($b) => $b >= 7),
            'lastWon'    => $pct($last, static fn ($p) => $p === 1),
            'lastPlaced' => $pct($last, static fn ($p) => $p >= 1 && $p <= 3),
            'wins5'      => $avg($col('wins5')),
            'confHigh'   => $pct($conf, static fn ($c) => $c === 'high'),
            'confMedium' => $pct($conf, static fn ($c) => $c === 'medium'),
            'confLow'    => $pct($conf, static fn ($c) => $c === 'low'),
            'age'        => $avg($col('age')),
            'weight'     => $avg($col('weight')),
            'fieldSize'  => $avg($col('fieldSize')),
            'distance'   => $avg($col('distance')),
            'jockeys'    => $this->top($col('jockey')),
            'trainers'   => $this->top($col('trainer')),
        ];
    }

    /** The three most frequent names with their counts. */
    private function top(array $names): array
    {
        $counts = array_count_values($names);
        arsort($counts);

        return array_map(static fn ($name, $c) => ['name' => $name, 'count' => $c], array_keys(array_slice($counts, 0, 3, true)), array_slice($counts, 0, 3));
    }

    private function median(array $v): ?float
    {
        if ($v === []) {
            return null;
        }
        sort($v);
        $mid = intdiv(count($v), 2);

        return count($v) % 2 ? (float) $v[$mid] : ($v[$mid - 1] + $v[$mid]) / 2;
    }
}
