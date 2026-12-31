<?php

namespace App\Libraries;

/**
 * Our own 3 of a UK greyhound race: the three dogs likeliest to fill the first three by the odds and by how each of them ran before.
 *
 * The odds are right about the winner, but not about second and third place. A dog that finishes better than it starts runs into
 * those places more often than its odds say, a fast starter that fades less often. Six such facts push a dog up or down for second
 * and third place, on top of the ticket formula (ExoticChances); its chance of winning stays as it is. Their weights were learned
 * on 59,519 races up to 30 December 2026 and stay as they are during the trial. Always predicting forward, in 46,311 races, all of
 * our 3 finished in the first three in 19.7% of the races, those by the odds alone in 19.2%: dev_guide/own-indicators-review.md.
 * Pure: no database (DogHistory has it).
 */
final class DogScore
{
    /** How a dog runs is taken from its last ten runs in these many days, each counting this much of the one after it. */
    private const LAST = 10;
    private const DAYS = 130;
    private const FADE = .8;

    /** Its times are steady or not by the last eight of those, from four known times on. */
    private const STEADY_OF   = 8;
    private const STEADY_FROM = 4;

    /**
     * The facts: the weight of one step from the average of the race, how big a step is, and what to call a dog that is better and
     * one that is worse than the average.
     */
    private const FACTS = [
        'style'    => [.0692, 1.2651, 'finishes better than it starts', 'starts better than it finishes'],
        'placings' => [.0613, .0949, 'often 2nd or 3rd', 'seldom 2nd or 3rd'],
        'runs'     => [.0655, .7006, 'more runs than most', 'fewer runs than most'],
        'steady'   => [.0360, .3164, 'steady times', 'its times go up and down'],
        'rest'     => [-.0358, 6.0646, 'ran lately', 'has not run for a while'],
        'trap'     => [.0333, .0238, 'the trap does well here', 'the trap does badly here'],
    ];

    /** No fact counts for more steps than this. */
    private const MOST = 5;

    /** A fact is named when it pushes a dog at least this far: about one point of its chance. */
    private const NAMED = .045;

    /**
     * @param array                          $race    RacingFeeds::ladbrokesRace()['race']
     * @param list<array>                    $chances ExoticChances::forRace()['runners'] of it
     * @param array<int|string, list<array>> $runs    runner number => what it did before (DogRunModel::before())
     * @param array<int, array>              $traps   what each trap did on this course (DogRunModel::traps()): in the UK a runner's number is its trap
     * @param string                         $day     the day of the race
     *
     * @return array{chance: float, runners: list<array{number: int|string, chance: float, said: float, new: bool, for: list<string>, against: list<string>}>, out: list<array{number: int|string, against: list<string>}>, push: array<int|string, float>}
     *     chance = that all of our own 3 finish in the first three; runners = these three, likeliest first; their chance = of a
     *     first-three finish, by the odds and the facts, said = the same by the odds alone; new = the odds do not have it in the
     *     first 3, out = whose place it took; for and against = the facts that count, the one that counts most first; push = of
     *     every runner, for ExoticChances::orders()
     */
    public static function of(array $race, array $chances, array $runs, array $traps, string $day): array
    {
        $said = array_column($chances, 'first3', 'number');
        $push = $for = $against = array_fill_keys(array_keys($said), []);

        foreach (self::facts(array_keys($said), $runs, $traps, $day) as $fact => $known) {
            [$weight, $step, $better, $worse] = self::FACTS[$fact];
            $average = array_sum($known) / count($known);

            foreach ($known as $number => $value) {
                $by = $weight * max(-self::MOST, min(self::MOST, ($value - $average) / $step));

                $push[$number][] = $by;
                if (abs($by) >= self::NAMED) {
                    $by > 0 ? $for[$number][$better] = $by : $against[$number][$worse] = -$by;
                }
            }
        }
        $push = array_map(static fn ($all) => round(array_sum($all), 4), $push);

        ['best' => $best, 'chance' => $chance, 'in' => $in] = self::trios(ExoticChances::orders($race, $push), array_keys($said));
        ['in' => $before]                                   = self::trios(ExoticChances::orders($race), array_keys($said));

        // The chance by the odds, moved as far as the push moves it in the ticket formula
        $odds    = static fn (float $p) => $p / (1 - $p);
        $moved   = static fn ($n) => $odds($said[$n]) * $odds($in[$n]) / $odds($before[$n]);
        $words   = static function (array $facts): array {
            arsort($facts);

            return array_keys($facts);
        };
        $first   = array_slice(array_keys($said), 0, 3);
        $runners = array_map(static fn ($n) => ['number' => $n, 'chance' => $moved($n) / (1 + $moved($n)), 'said' => $said[$n],
            'new' => ! in_array($n, $first, true), 'for' => $words($for[$n]), 'against' => $words($against[$n])], $best);
        usort($runners, static fn ($a, $b) => $b['chance'] <=> $a['chance']);
        $out     = array_map(static fn ($n) => ['number' => $n, 'against' => $words($against[$n])], array_values(array_diff($first, $best)));

        return ['chance' => $chance, 'runners' => $runners, 'out' => $out, 'push' => $push];
    }

    /**
     * Every three of the runners: the likeliest to fill the first three, in any order, the chance of that, and each runner's chance
     * of being among those who do.
     *
     * @param callable         $order   ExoticChances::orders()
     * @param list<int|string> $numbers
     *
     * @return array{best: list<int|string>, chance: float, in: array<int|string, float>}
     */
    private static function trios(callable $order, array $numbers): array
    {
        $best = ['best' => [], 'chance' => -1.0];
        $in   = array_fill_keys($numbers, 0.0);

        foreach ($numbers as $i => $x) {
            foreach (array_slice($numbers, $i + 1, null, true) as $j => $y) {
                foreach (array_slice($numbers, $j + 1) as $z) {
                    $chance = $order($x, $y, $z) + $order($x, $z, $y) + $order($y, $x, $z) + $order($y, $z, $x) + $order($z, $x, $y) + $order($z, $y, $x);
                    foreach ([$x, $y, $z] as $n) {
                        $in[$n] += $chance;
                    }
                    if ($chance > $best['chance']) {
                        $best = ['best' => [$x, $y, $z], 'chance' => $chance];
                    }
                }
            }
        }

        return $best + ['in' => $in];
    }

    /**
     * What is known of each dog; one is left out of a fact that is not known for it.
     *
     * @return array<string, array<int|string, float>> fact => runner number => its value
     */
    private static function facts(array $numbers, array $runs, array $traps, string $day): array
    {
        $facts = [];
        foreach ($numbers as $number) {
            $all   = $runs[$number] ?? [];
            $count = count($all);
            $ago   = static fn (array $run) => (int) round((strtotime($day) - strtotime($run['race_date'])) / DAY);
            $last  = array_filter(array_slice($all, 0, self::LAST), static fn ($run) => $ago($run) <= self::DAYS);
            $trap  = $traps[$number] ?? ['runs' => 0, 'more' => 0];

            $facts['runs'][$number] = min(log(1 + $count), 4.6); // 4.6 = about 100 runs
            $facts['trap'][$number] = $trap['more'] / ($trap['runs'] + 60);
            if ($count > 0) {
                $facts['placings'][$number] = (count(array_filter($all, static fn ($run) => in_array((int) $run['position'], [2, 3], true))) + 1.32) / ($count + 4); // a third of its places, until it has run more often
            }
            if ($last !== []) {
                $facts['rest'][$number] = min($ago($last[0]), 40);
            }

            $style = $weights = 0.0;
            foreach ($last as $i => $run) {
                if ($run['style'] !== null) {
                    $style   += self::FADE ** $i * $run['style'];
                    $weights += self::FADE ** $i;
                }
            }
            if ($weights > 0) {
                $facts['style'][$number] = $style / $weights;
            }

            $speeds = array_filter(array_column(array_slice($last, 0, self::STEADY_OF), 'speed'), static fn ($s) => $s !== null);
            if (count($speeds) >= self::STEADY_FROM) {
                $average                  = array_sum($speeds) / count($speeds);
                $facts['steady'][$number] = -sqrt(array_sum(array_map(static fn ($s) => ($s - $average) ** 2, $speeds)) / count($speeds));
            }
        }

        return $facts;
    }
}
