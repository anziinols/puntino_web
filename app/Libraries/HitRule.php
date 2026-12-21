<?php

namespace App\Libraries;

/**
 * What counts as a HIT, used by the Analysis page (AnalysisStats), the post-race review (RaceReviewService) and
 * the learning stats (ReviewInsightsService), so every hit rate means the same thing.
 *
 * The analysis is a HIT when the race winner is one of its top TOP picks (pick 1 or pick 2); otherwise a MISS.
 * Picks below that, the value tip and the roughie do not count. A dead heat for first counts if any winner is
 * one of the top picks.
 */
final class HitRule
{
    /** How many of the top picks count: the winner must be one of them. */
    public const TOP = 2;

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
     * The score of a saved analysis from its settled outcome (RaceOutcomeService), scratched runners unplaced.
     * Null when there is nothing to score: not settled, abandoned, or no winner known.
     *
     * @return array{hit: bool, winnerPick: int, top: int}|null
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
            ? self::score(self::picks($analysis), $positions)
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

    /**
     * A saved review scored under an older rule re-scored by this one from its saved pick positions: replaces
     * 'score' and sets 'verdict'. Reviews already scored by this rule, or lacking positions, are unchanged.
     */
    public static function rescore(array $review, array $analysis): array
    {
        $picks = self::picks($analysis);
        if (isset($review['score']['winnerPick']) || $picks === [] || ! is_array($review['positions'] ?? null)) {
            return $review;
        }

        $review['score']   = self::score($picks, $review['positions']);
        $review['verdict'] = $review['score']['hit'] ? 'hit' : 'miss';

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
