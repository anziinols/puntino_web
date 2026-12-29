<?php

namespace App\Libraries;

/**
 * How well the race card backs the first 3 (the three likeliest runners) on top of their odds: a good, normal or poor fit.
 * It says when to trust the three, not which to pick, and changes no chance and no ticket. On trial since 29 December 2026:
 * saved with each ticket, so that it can be judged on new races (TicketStats, the analysis page).
 *
 * The odds price every runner on its own, and miss a little: runners drawn side by side finish together more often than
 * their odds say, runners with few starts or just back from a break finish in the first three less often. Each fact has a
 * weight on top of the odds, learned on 10,483 finished races. The weights of three runners together correct the chance that
 * they fill the first three. The fit is how much that makes the chance of our three grow or shrink, against every other
 * three: dev_guide/quinella-trifecta-review.md, section 12.
 * Pure: no database. The facts are those of RacingFeeds::ladbrokesRace(); one the feed does not give counts as average.
 */
final class FirstThreeFit
{
    /** Every three of this many likeliest runners are set against ours. */
    public const RUNNERS = 7;

    /** A fit is good from the first score and poor under the second: three in ten past races each. */
    private const GOOD = 1.062;
    private const POOR = .954;

    /** Weights of a runner's facts, each counted from the average of its race. */
    private const FIRST_UP  = -.120; // its first run after a break
    private const SECOND_UP = -.148;
    private const RUN       = .058;  // for each run on record, up to four
    private const PLACINGS  = .263;  // times the share of seconds and thirds in its runs, known from four runs
    private const LEADER    = -.104; // the speed map expects it in front
    private const MONEY     = .0255; // times the natural logarithm of its prize money

    /** Weights of each two of the three, by their places in the draw. */
    private const SIDE_BY_SIDE = .082;
    private const FAR_APART    = -.067; // six places or more

    /**
     * @param list<array>                                           $runners the runners in the race
     * @param list<array{runners: list<int|string>, chance: float}> $trios   every three of the RUNNERS likeliest, ours first,
     *                                                                       with the chance from the odds that they fill the
     *                                                                       first three in any order
     *
     * @return array{mark: string, score: float} mark = good, normal or poor; score = the corrected chance of our three
     *     against the one from the odds
     */
    public static function of(array $runners, array $trios): array
    {
        $weights = self::weights($runners);
        $draw    = self::draw($runners);
        $factors = array_map(static fn ($t) => exp(self::three($t['runners'], $weights, $draw)), $trios);

        // The chances of all threes together, corrected; those with a runner outside the likeliest stay as they are
        $all   = 1.0 + array_sum(array_map(static fn ($t, $factor) => $t['chance'] * ($factor - 1), $trios, $factors));
        $score = $factors[0] / $all;

        return ['mark' => $score >= self::GOOD ? 'good' : ($score < self::POOR ? 'poor' : 'normal'), 'score' => $score];
    }

    /** The weights of three runners together: their own facts, and how far apart each two of them are drawn. */
    private static function three(array $three, array $weights, array $draw): float
    {
        [$x, $y, $z] = $three;
        $sum         = $weights[$x] + $weights[$y] + $weights[$z];

        foreach ($draw === [] ? [] : [[$x, $y], [$x, $z], [$y, $z]] as [$a, $b]) {
            $apart = abs($draw[$a] - $draw[$b]);
            $sum += $apart === 1 ? self::SIDE_BY_SIDE : ($apart >= 6 ? self::FAR_APART : 0);
        }

        return $sum;
    }

    /** @return array<int|string, float> runner number => the weights of its facts together, from the average of its race */
    private static function weights(array $runners): array
    {
        $facts = ['form' => [], 'placings' => [], 'leader' => [], 'money' => []]; // each: runner number => its weight, where known
        foreach ($runners as $r) {
            $number = $r['number'];
            $form   = strtolower((string) ($r['form'] ?? '')); // e.g. "x4231": the last run is on the right, x = a break
            $runs   = preg_match_all('/\d/', $form);
            $map    = $r['speed_map'] ?? '';

            $facts['form'][$number] = self::RUN * min($runs, 4)
                + (preg_match('/x$/', $form) ? self::FIRST_UP : 0) + (preg_match('/x\d$/', $form) ? self::SECOND_UP : 0);
            if ($runs >= 4) {
                $facts['placings'][$number] = self::PLACINGS * preg_match_all('/[23]/', $form) / $runs;
            }
            if ($map !== '') {
                $facts['leader'][$number] = $map === 'Leader' ? self::LEADER : 0;
            }
            if (isset($r['prize_money'])) {
                $facts['money'][$number] = self::MONEY * log(1 + $r['prize_money']);
            }
        }

        $weights = array_fill_keys(array_column($runners, 'number'), 0.0);
        foreach ($facts as $known) {
            foreach ($known as $number => $weight) {
                $weights[$number] += $weight - array_sum($known) / count($known);
            }
        }

        return $weights;
    }

    /** @return array<int|string, int> runner number => its place in the draw, from the inside; empty unless every runner has one */
    private static function draw(array $runners): array
    {
        $draw = array_filter(array_map('intval', array_column($runners, 'barrier', 'number')), static fn ($b) => $b > 0);
        asort($draw);

        return count(array_unique($draw)) === count($runners) ? array_flip(array_keys($draw)) : [];
    }
}
