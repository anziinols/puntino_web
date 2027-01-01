<?php

namespace App\Libraries;

/**
 * The roughies of a race: the two runners outside our first 3 with the best chance of finishing in the first three, and the
 * signs on the race card that speak for and against them and the other runners outside our first 3. They change no pick, no ticket and no other chance. On trial since
 * 29 December 2026: saved with each ticket, so that they can be judged on new races (TicketStats, the analysis page).
 *
 * The odds are fair to outsiders on the whole, but a little too kind to some (few runs, just back from a break, a wide gate)
 * and too hard on others (many seconds and thirds, a few runs after a break, trap 1). Each of these signs has a weight on top
 * of the odds, learned on 11,033 finished races. Of two outsiders at the same odds the one with the better signs comes in
 * more often, but who the best two are hardly changes: dev_guide/quinella-trifecta-review.md, section 13.
 * Pure: no database. The facts are those of RacingFeeds::ladbrokesRace(); one the feed does not give counts as average.
 */
final class Roughies
{
    /** The roughies are the best so many of of(). */
    public const COUNT = 2;

    /** With good signs the chance is at least this many times the one from the odds, with poor signs less than this many times. */
    private const GOOD = 1.05;
    private const POOR = .95;

    /** A sign is named when it moves a runner this far from the average of its race: about one point of its chance. */
    private const NAMED = .035;

    /** Weights of the signs, on the log-odds of a finish in the first three. */
    private const RUN         = .110;  // for each run on record, up to four
    private const PLACINGS    = .258;  // times the share of seconds and thirds in its runs, known from four runs
    private const STEADY      = .084;  // in the first four in 4 or 5 of its last 5
    private const LAST_4_TO_6 = .065;  // fourth to sixth in its last run
    private const WON_BEFORE  = -.093; // its last win was 2 or 3 starts ago
    private const FIRST_UP    = -.099; // its first run after a break
    private const SECOND_UP   = -.131;
    private const RACE_FIT    = .079;  // its fourth to sixth
    private const INSIDE      = .080;  // times its place in the draw: a half for the inside runner, down to minus a half for the widest
    private const TRAP_1      = .259;  // greyhounds in the UK and Ireland
    private const WIDE_GATE   = -.297; // harness: front row, gate 6 or wider
    private const WIDE_DIRT   = -.183; // the widest quarter on dirt
    private const TURF_RAIL   = -.283; // the inside runner on turf
    private const TURF_MIDDLE = .103;  // the middle half on turf
    private const FRONT       = -.081; // the speed map has it in front or just behind
    private const RIVALS      = -.116; // on top of that: one of several leaders
    private const YEAR        = -.042; // for each year of its age
    private const MONEY       = .015;  // times the natural logarithm of its prize money
    private const POOREST     = -.060; // in the fifth of the field with the least prize money
    private const EXPERT      = -.179; // the first runner in the expert's comment
    private const BLINKERS    = -.309; // blinkers, or other gear on the head, off today

    /**
     * @param array       $race    RacingFeeds::ladbrokesRace()['race']
     * @param list<array> $runners the runners still in it
     * @param list<array> $chances the same runners, likeliest first, as ExoticChances gives them
     *
     * @return list<array{number: int|string, chance: float, said: float, mark: string, for: list<string>, against: list<string>}>
     *     every runner outside our first 3, best first, the roughies before the others; chance = of a finish in the first three, by the odds and the signs; said = the same without the signs (by
     *     the odds, for UK greyhounds by the odds and our own formula), which the mark and the hits are set against; mark = good,
     *     normal or poor signs; for and against = the signs that count, the one that counts most first
     */
    public static function of(array $race, array $runners, array $chances): array
    {
        $signs  = self::signs($race, $runners);
        $others = [];

        foreach (array_slice($chances, 3) as ['number' => $number, 'first3' => $said]) {
            ['weight' => $weight, 'for' => $for, 'against' => $against] = $signs[$number];

            $chance   = 1 / (1 + (1 / $said - 1) * exp(-$weight));
            $mark     = $chance >= self::GOOD * $said ? 'good' : ($chance < self::POOR * $said ? 'poor' : 'normal');
            $others[] = ['number' => $number, 'chance' => $chance, 'said' => $said, 'mark' => $mark, 'for' => $for, 'against' => $against];
        }
        usort($others, static fn ($a, $b) => $b['chance'] <=> $a['chance']);

        return $others;
    }

    /**
     * The signs of each runner, every fact counted from the average of its race.
     *
     * @return array<int|string, array{weight: float, for: list<string>, against: list<string>}> by runner number
     */
    private static function signs(array $race, array $runners): array
    {
        $signs = array_fill_keys(array_column($runners, 'number'), ['weight' => 0.0, 'for' => [], 'against' => []]);

        foreach (self::facts($race, $runners) as $known) {
            $average = array_sum(array_column($known, 0)) / count($known);
            foreach ($known as $number => [$weight, $for, $against]) {
                $moved = $weight - $average;
                $signs[$number]['weight'] += $moved;

                [$side, $words] = $moved > 0 ? ['for', $for] : ['against', $against];
                if ($words !== '' && abs($moved) >= self::NAMED) {
                    $signs[$number][$side][$words] = abs($moved);
                }
            }
        }
        foreach ($signs as &$s) {
            arsort($s['for']);
            arsort($s['against']);
            $s = ['weight' => $s['weight'], 'for' => array_keys($s['for']), 'against' => array_keys($s['against'])];
        }

        return $signs;
    }

    /**
     * What the race card says of each runner. A runner is left out of a fact that is not known for it.
     *
     * @return array<string, array<int|string, array{0: float, 1: string, 2: string}>> fact => runner number => its weight, and
     *     what to call it when it is better, and when it is worse than the average of the race ('' = not named)
     */
    private static function facts(array $race, array $runners): array
    {
        $field  = count($runners);
        $draw   = FirstThreeFit::draw($runners);
        $maps   = array_filter(array_column($runners, 'speed_map', 'number'));
        $rivals = count(array_keys($maps, 'Leader', true)) > 1 && count($maps) >= .6 * $field;
        $expert = self::expertsFirst((string) ($race['comment'] ?? ''), array_column($runners, 'number'));

        $money = array_filter(array_column($runners, 'prize_money'), static fn ($m) => $m !== null);
        sort($money);
        $least = count($money) < 4 ? -1 : $money[(int) round(.2 * count($money)) - 1];

        $facts = [];
        foreach ($runners as $r) {
            $number = $r['number'];
            $form   = strtolower((string) ($r['form'] ?? '')); // e.g. "x4230": the last run is on the right, x = a break, 0 = tenth or worse
            $runs   = array_map(static fn ($place) => (int) $place ?: 10, str_split((string) preg_replace('/\D/', '', $form)));
            $count  = count($runs);
            $last   = $runs[$count - 1] ?? 0;
            $back   = str_contains($form, 'x') ? preg_match_all('/\d/', strrchr($form, 'x')) : null; // runs since its last break
            $map    = $maps[$number] ?? '';
            $prize  = $r['prize_money'] ?? null;

            $facts['runs'][$number] = [self::RUN * min($count, 4), 'more runs than most', $count === 0 ? 'never raced' : '3 runs or fewer'];
            if ($count >= 4) {
                $facts['placings'][$number] = [self::PLACINGS * count(array_intersect($runs, [2, 3])) / $count, 'many 2nds and 3rds', 'few 2nds and 3rds'];
            }
            if ($count >= 5) {
                $steady                   = count(array_filter(array_slice($runs, -5), static fn ($place) => $place <= 4)) >= 4;
                $facts['steady'][$number] = [$steady ? self::STEADY : 0, 'first four in 4 of its last 5', ''];
            }
            $facts['last'][$number]  = [$last >= 4 && $last <= 6 ? self::LAST_4_TO_6 : 0, '4th to 6th last start', ''];
            $facts['won'][$number]   = [$count >= 3 && $last !== 1 && in_array(1, array_slice($runs, -3, 2), true) ? self::WON_BEFORE : 0, '', 'last win 2 or 3 starts ago'];
            $facts['break'][$number] = match ($back) {
                0       => [self::FIRST_UP, '', 'first run after a break'],
                1       => [self::SECOND_UP, '', 'second run after a break'],
                3, 4, 5 => [self::RACE_FIT, '4th to 6th run after a break', ''],
                default => [0, 'not just back from a break', ''],
            };
            $facts['draw'][$number] = self::drawn($race, $r, $draw === [] ? null : $draw[$number] / ($field - 1));
            if ($map !== '') {
                $facts['pace'][$number] = match (true) {
                    $map === 'Leader' && $rivals              => [self::FRONT + self::RIVALS, '', 'one of several leaders'],
                    in_array($map, ['Leader', 'Pace'], true) => [self::FRONT, '', 'runs near the lead'],
                    default                                   => [0, 'settles behind the leaders', ''],
                };
            }
            if ((int) ($r['age'] ?? 0) > 0) {
                $facts['age'][$number] = [self::YEAR * (int) $r['age'], 'younger than most', 'older than most'];
            }
            if ($prize !== null) {
                $facts['money'][$number] = [self::MONEY * log(1 + $prize), 'more prize money than most', ''];
            }
            $facts['poorest'][$number] = [$prize !== null && $prize <= $least ? self::POOREST : 0, '', 'least prize money'];
            if ($expert !== null) {
                $facts['expert'][$number] = [$number === $expert ? self::EXPERT : 0, '', "the expert's first choice"];
            }
            $off                        = preg_match('/(?:blink|visor|wink|hood|cheek|pacif)[^,;]*\boff\b/i', (string) ($r['gear'] ?? ''));
            $facts['blinkers'][$number] = [$off ? self::BLINKERS : 0, '', 'blinkers off'];
        }

        return $facts;
    }

    /**
     * What a runner's draw is worth, as in facts().
     *
     * @param ?float $place from 0 for the inside runner to 1 for the widest; null = the draw is not known for every runner
     *
     * @return array{0: float, 1: string, 2: string}
     */
    private static function drawn(array $race, array $r, ?float $place): array
    {
        $type    = $race['discipline'] ?? '';
        $surface = $place === null ? '' : ($race['surface'] ?? '');
        $place ??= .5;
        $trap = $type === 'G' && in_array($race['country'] ?? '', ['UK', 'IRE'], true) ? (int) ($r['barrier'] ?? 0) : 0;
        $gate = $type === 'H' && preg_match('/^Fr\D*(\d+)$/', (string) ($r['barrier_position'] ?? ''), $m) ? (int) $m[1] : 0;

        [$weight, $for, $against] = match (true) {
            $trap === 1                                         => [self::TRAP_1, 'trap 1', ''],
            $gate >= 6                                          => [self::WIDE_GATE, '', 'drawn wide'],
            $surface === 'dirt' && $place >= .75                => [self::WIDE_DIRT, '', 'drawn wide'],
            $surface === 'turf' && $place <= 0                  => [self::TURF_RAIL, '', 'drawn on the rail'],
            $surface === 'turf' && $place > .25 && $place < .75 => [self::TURF_MIDDLE, 'drawn in the middle', ''],
            default                                             => [0, $place < .34 ? 'drawn inside' : 'not drawn wide', $place > .66 ? 'drawn wide' : ''],
        };

        return [$weight + self::INSIDE * (.5 - $place), $for, $against];
    }

    /**
     * The runner an expert's comment names first, which is its pick: "LAND CRUISER (2) latest effort finished 4th …".
     *
     * @param list<int|string> $numbers the runners in the race
     */
    private static function expertsFirst(string $comment, array $numbers): int|string|null
    {
        preg_match_all('/\((\d{1,2})\)/', $comment, $named);
        foreach ($named[1] as $number) {
            $i = array_search($number, array_map('strval', $numbers), true);
            if ($i !== false) {
                return $numbers[$i];
            }
        }

        return null;
    }
}
