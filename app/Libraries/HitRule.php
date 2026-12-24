<?php

namespace App\Libraries;

/**
 * What counts as a HIT, used by the Analysis page (AnalysisStats), the post-race review (RaceReviewService) and
 * the learning stats (ReviewInsightsService), so every hit rate means the same thing.
 *
 * The analysis is a HIT when the race winner is one of its top TOP picks (pick 1 or pick 2); otherwise a MISS.
 * Picks below that, the value tip and the roughie do not count. A dead heat for first counts if any winner is
 * one of the top picks.
 * Beside that, missed() says how much of the analysis missed: how far its tips, value and
 * roughie included, failed to fill the first places. The rest of the 100% is the hit % (hitPct()).
 */
final class HitRule
{
    /** How many of the top picks count: the winner must be one of them. */
    public const TOP = 2;

    /** missed() looks at no more places than this: many results stop at fourth. */
    public const PLACES = 4;

    /** Empty totals for addExotics(). */
    public const NO_EXOTICS = ['quinellaRaces' => 0, 'quinella' => 0, 'trifectaRaces' => 0, 'trifecta' => 0, 'trifectaBox' => 0];

    /**
     * @param list<string>              $picks     pick runner numbers, pick 1 first
     * @param array<string, int|string|null> $positions runner number => finishing position (null, 0 or missing = unplaced / scratched)
     *
     * @return array{hit: bool, winnerPick: int, top: int} winnerPick = which pick won (1-based), 0 when none of the picks won
     */
    public static function score(array $picks, array $positions): array
    {
        $winnerPick = 0;

        foreach (array_values($picks) as $i => $n) {
            if ((int) ($positions[(string) $n] ?? 0) === 1) {
                $winnerPick = $i + 1;
                break;
            }
        }

        return ['hit' => $winnerPick >= 1 && $winnerPick <= self::TOP, 'winnerPick' => $winnerPick, 'top' => self::TOP];
    }

    /**
     * How much missed, in %. The tips (tips(): picks, value and roughie) should fill the first places, in any order: as many
     * places as there are tips, at most PLACES. 3 tips in the first four of 4 = 25, 2 in the first three of 3 = 33.3, none = 100.
     * A scratched tip counts as missed. Null = cannot be judged: no tips, or the places are not all in the result.
     *
     * @param list<string>                   $tips      tipped runner numbers, each once
     * @param array<string, int|string|null> $positions every runner's finishing position (null or 0 = unplaced / scratched)
     */
    public static function missed(array $tips, array $positions): ?float
    {
        $places = min(count($tips), self::PLACES);
        $placed = array_filter($positions, static fn ($p) => (int) $p >= 1 && (int) $p <= $places);
        if ($places === 0 || count($placed) < $places) {
            return null;
        }
        $in = min($places, count(array_filter($tips, static fn ($n) => isset($placed[(string) $n])))); // a dead heat can put in one more

        return round(100 * ($places - $in) / $places, 1);
    }

    /** The hit %: how far the tips did fill the first places, i.e. what missed() leaves of 100. */
    public static function hitPct(?float $missed): ?float
    {
        return $missed === null ? null : round(100 - $missed, 1);
    }

    /** The result label: "Hit 75%" or "Missed 75%"; just "Hit" or "Miss" when the % is not known. */
    public static function label(bool $hit, ?float $missed): string
    {
        if ($missed === null) {
            return $hit ? 'Hit' : 'Miss';
        }

        return $hit ? 'Hit ' . self::hitPct($missed) . '%' : "Missed {$missed}%";
    }

    /** missed() as one line for people and the AI. */
    public static function describeMissed(?float $missed): string
    {
        return $missed === null ? 'Hit % and missed %: not known.' : self::hitPct($missed) . "% hit, {$missed}% missed (all tips, value and roughie included, against the first " . self::PLACES . ' places, or the first 3 with 3 tips; any order).';
    }

    /**
     * The exotic bets the picks would have won. Quinella: picks 1 and 2 ran first and second, in any order. Trifecta:
     * picks 1, 2 and 3 ran first, second and third in that order; 'trifectaBox' = the same three in any order.
     * Dead heats count. Null = cannot be judged: too few picks, or the places are not in the result.
     *
     * @param list<string>                   $picks     pick runner numbers, pick 1 first
     * @param array<string, int|string|null> $positions every runner's finishing position (null or 0 = unplaced / scratched)
     *
     * @return array{quinella: ?bool, trifecta: ?bool, trifectaBox: ?bool}
     */
    public static function exotics(array $picks, array $positions): array
    {
        $placed = count(array_filter($positions, static fn ($p) => (int) $p >= 1));

        // The first $n picks' positions, when they fill the first $n places (each at its place or, in a dead heat, above it)
        $fill = static function (int $n) use ($picks, $positions, $placed): ?array {
            if (count($picks) < $n || $placed < $n) {
                return null;
            }
            $ran    = array_map(static fn ($p) => (int) ($positions[(string) $p] ?? 0), array_slice(array_values($picks), 0, $n));
            $sorted = $ran;
            sort($sorted);
            foreach ($sorted as $i => $pos) {
                if ($pos < 1 || $pos > $i + 1) {
                    return ['all' => false, 'inOrder' => false];
                }
            }

            return ['all' => true, 'inOrder' => $ran === $sorted];
        };

        $two   = $fill(2);
        $three = $fill(3);

        return ['quinella' => $two['all'] ?? null, 'trifecta' => $three['inOrder'] ?? null, 'trifectaBox' => $three['all'] ?? null];
    }

    /** The exotic bets won, by name: "Quinella", and "Trifecta" or (right three, wrong order) "Boxed trifecta". */
    public static function bets(array $exotics): array
    {
        return array_values(array_filter([
            ! empty($exotics['quinella']) ? 'Quinella' : '',
            ! empty($exotics['trifecta']) ? 'Trifecta' : (! empty($exotics['trifectaBox']) ? 'Boxed trifecta' : ''),
        ]));
    }

    /** Exotic bets as one line for people and the AI, e.g. "Quinella: hit. Trifecta: miss, but the three placed in another order (boxed trifecta: hit)." */
    public static function describeExotics(array $exotics): string
    {
        $word = static fn (?bool $won) => $won === null ? 'not known' : ($won ? 'hit' : 'miss');

        return 'Quinella: ' . $word($exotics['quinella'] ?? null) . '. Trifecta: ' . $word($exotics['trifecta'] ?? null)
            . (empty($exotics['trifecta']) && ! empty($exotics['trifectaBox']) ? ', but the three placed in another order (boxed trifecta: hit)' : '') . '.';
    }

    /** Adds one race's exotics() to running totals ($sum starts as NO_EXOTICS); *Races = races that could be judged. */
    public static function addExotics(array &$sum, array $exotics): void
    {
        $sum['quinellaRaces'] += $exotics['quinella'] !== null ? 1 : 0;
        $sum['trifectaRaces'] += $exotics['trifecta'] !== null ? 1 : 0;
        foreach (['quinella', 'trifecta', 'trifectaBox'] as $bet) {
            $sum[$bet] += $exotics[$bet] ? 1 : 0;
        }
    }

    /** Hits to misses with the smaller side as 1, e.g. "1.5 : 1" or "1 : 2"; "3 : 0" when one side is 0. */
    public static function ratio(int $hits, int $misses): string
    {
        $low = min($hits, $misses);
        if ($low === 0) {
            return "{$hits} : {$misses}";
        }
        $side = static fn (int $n) => rtrim(rtrim(number_format($n / $low, 1, '.', ''), '0'), '.');

        return $side($hits) . ' : ' . $side($misses);
    }

    /**
     * The score of a saved analysis from its settled outcome (RaceOutcomeService), scratched runners unplaced.
     * Null when there is nothing to score: not settled, abandoned, or no winner known.
     *
     * @return array{hit: bool, winnerPick: int, top: int, missed: ?float, exotics: array}|null missed and exotics as missed() and exotics() give them
     */
    public static function fromOutcome(array $analysis, array $outcome): ?array
    {
        $positions = [];
        foreach ((array) ($outcome['runners'] ?? []) as $r) {
            if (is_array($r) && isset($r['n'])) {
                $positions[(string) $r['n']] = empty($r['scr']) ? (int) ($r['pos'] ?? 0) : 0;
            }
        }

        return ($outcome['status'] ?? '') === 'resulted' && in_array(1, $positions, true)
            ? self::score(self::picks($analysis), $positions) + ['missed' => self::missed(self::tips($analysis), $positions), 'exotics' => self::exotics(self::picks($analysis), $positions)]
            : null;
    }

    /** Pick numbers from a saved analysis (analysis.picks), pick 1 first, at most 4. */
    public static function picks(array $analysis): array
    {
        return array_values(array_filter(array_map(
            static fn ($p) => is_array($p) ? (string) ($p['number'] ?? '') : '',
            array_slice(array_values((array) ($analysis['picks'] ?? [])), 0, 4),
        ), static fn ($n) => $n !== ''));
    }

    /** Every runner the analysis tipped, each once: the picks, then the value and roughie tips. */
    public static function tips(array $analysis): array
    {
        $tips = self::picks($analysis);
        foreach (['value', 'roughie'] as $role) {
            $tips[] = (string) ($analysis[$role]['number'] ?? '');
        }

        return array_values(array_unique(array_filter($tips, static fn ($n) => $n !== '')));
    }

    /**
     * A saved review scored under an older rule re-scored by this one from its saved pick positions: replaces
     * 'score' and sets 'verdict'. Reviews written before 'exotics' was saved get it too. Reviews lacking positions are unchanged.
     * With the settled $outcome, places that were missing when the review was written are filled in.
     */
    public static function rescore(array $review, array $analysis, ?array $outcome = null): array
    {
        $picks = self::picks($analysis);
        if ($picks === [] || ! is_array($review['positions'] ?? null)) {
            return $review;
        }

        if (! isset($review['score']['winnerPick'])) {
            $review['score']   = self::score($picks, $review['positions']);
            $review['verdict'] = $review['score']['hit'] ? 'hit' : 'miss';
        }

        // The stored result knows every place, and may have been completed since the review was written
        $settled = $outcome === null ? null : self::fromOutcome($analysis, $outcome);
        if (($settled['exotics']['quinella'] ?? null) !== null) {
            $places = array_column($outcome['runners'], 'pos', 'n');
            foreach (array_keys($review['positions']) as $n) {
                $review['positions'][$n] = $places[$n] ?? null;
            }
            $review['exotics'] = $settled['exotics'];
        }

        $review['missed'] = $settled['missed'] ?? $review['missed'] ?? self::missed(self::tips($analysis), $review['positions']);

        // Without it only the tipped runners' places are known: what they can't tell stays "not known"
        $review['exotics'] ??= self::exotics($picks, $review['positions']);

        return $review;
    }

    /** Short form for tables, e.g. "Pick 1 won" or "No pick won". */
    public static function short(array $score): string
    {
        $w = (int) ($score['winnerPick'] ?? 0);

        return $w > 0 ? "Pick {$w} won" : 'No pick won';
    }

    /** One line for people and the AI, e.g. "Pick 2 won (the winner must be one of the top 2 picks)". */
    public static function describe(array $score): string
    {
        $top = (int) ($score['top'] ?? self::TOP);

        return self::short($score) . " (the winner must be one of the top {$top} picks)";
    }
}
