<?php

namespace App\Libraries;

/**
 * What counts as a HIT, used by the Analysis page (AnalysisStats), the post-race review (RaceReviewService) and
 * the learning stats (ReviewInsightsService), so every hit rate means the same thing.
 *
 * Only the picks count (not the value tip or roughie). With N picks (3, or 4 in fields of 8+), the analysis is a
 * HIT when at least half of them (SHARE, rounded up) finish in the first N places: 2 of 3 picks in the top 3, or
 * 2 of 4 picks in the top 4. A scratched or unplaced pick counts as outside.
 */
final class HitRule
{
    /** Share of the picks that must finish within the first N places (N = number of picks). */
    public const SHARE = 0.5;

    /**
     * @param list<string>              $picks     pick runner numbers, pick 1 first
     * @param array<string, int|string|null> $positions runner number => finishing position (null, 0 or missing = unplaced / scratched)
     *
     * @return array{hit: bool, inTop: int, needed: int, places: int}
     */
    public static function score(array $picks, array $positions): array
    {
        $places = count($picks);
        $needed = $places > 0 ? max(1, (int) ceil($places * self::SHARE)) : 0;
        $inTop  = 0;

        foreach ($picks as $n) {
            $pos = (int) ($positions[(string) $n] ?? 0);
            $inTop += $pos >= 1 && $pos <= $places ? 1 : 0;
        }

        return ['hit' => $places > 0 && $inTop >= $needed, 'inTop' => $inTop, 'needed' => $needed, 'places' => $places];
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
     * A saved review scored under the old rule (winner named by any tip) re-scored by this one from its saved pick
     * positions: adds 'score' and sets 'verdict'. Reviews that already have a score, or lack positions, are unchanged.
     */
    public static function rescore(array $review, array $analysis): array
    {
        $picks = self::picks($analysis);
        if (isset($review['score']) || $picks === [] || ! is_array($review['positions'] ?? null)) {
            return $review;
        }

        $review['score']   = self::score($picks, $review['positions']);
        $review['verdict'] = $review['score']['hit'] ? 'hit' : 'miss';

        return $review;
    }

    /** One line for people and the AI, e.g. "2 of 3 picks finished in the top 3 (2 needed)". */
    public static function describe(array $score): string
    {
        return "{$score['inTop']} of {$score['places']} picks finished in the top {$score['places']} ({$score['needed']} needed)";
    }
}
