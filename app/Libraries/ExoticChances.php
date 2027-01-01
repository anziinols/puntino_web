<?php

namespace App\Libraries;

/**
 * Quinella and trifecta chances of a race, worked out from its win odds, the tickets most likely to hit, and its bankers: the
 * runners very likely to finish in the first three. A race can come with a push for some runners, from facts the odds do not
 * hold ('push': runner number => how far up or down for second and third place, as a natural logarithm of its strength there).
 * Then the first 3, the bankers and every ticket go by the odds and these facts together; the chance of winning stays that of the
 * odds. Only UK greyhounds have one so far (DogScore).
 * Pure: no AI, no database, and no form but for the fit of the first 3 (FirstThreeFit) and the roughies (Roughies). Used only
 * for the tickets.
 *
 * The win chance is 1 / odds without the bookmaker's margin (MarketOdds). A runner that does not win runs second or third
 * by its share among the runners left, but favourites fill those places less often than their win chance says, so each
 * place has its own power on the chance ("discounted Harville"). The powers were fitted on 1,107 finished races and
 * checked on 435 others: dev_guide/quinella-trifecta-review.md. A first-three finish has a formula of its own: firstThree().
 */
final class ExoticChances
{
    /** Powers on the win chance for first, second and third place, by race type. */
    private const FIT = ['T' => [1.10, .85, .68], 'G' => [1.27, .60, .46], 'H' => [1.10, .70, .57]];

    /** Power on the win chance for a finish in the first three, by race type: firstThree(). */
    private const FIRST_THREE = ['T' => 1.14, 'G' => 1.07, 'H' => 1.05];

    /** A runner with at least this chance of finishing in the first three is a banker. */
    public const BANKER = .80;

    /** A ticket is strong when its own chance reaches the bar the user chooses, in percent (TicketStats::strong()); BAR until then. */
    public const BARS = [60, 70, 80];
    public const BAR  = 70;

    /** Fewest runners for a ticket: with 3 or 4 it can hold every order, so it always hits and still loses the tote's cut. */
    public const MIN_RUNNERS = 5;

    /** The first 3 are strong when the chance that all three of them come in reaches a bar of its own, in percent; TOP3_BAR until one is chosen. */
    public const TOP3_BARS = [20, 30, 40];
    public const TOP3_BAR  = 30;

    /**
     * Ticket sizes: how many pairs a quinella holds, and the most bets a trifecta may hold. A ticket that grows with the race
     * is the smallest of them that reaches the bar (TicketStats::ticket()). None holds more than half of all the pairs or
     * orders of its race: it would hit by itself.
     */
    public const PAIRS         = [3, 6];
    public const TRIFECTA_BETS = [6, 12, 24, 60];

    /** Runners named for each place as the likeliest to take it from outside our five: places(). */
    private const NAMED = 2;

    /**
     * Chances are fractions. Null when the race has no ticket: unavailableReason() says why.
     *
     * @param array $race RacingFeeds::ladbrokesRace()['race']
     *
     * @return array{
     *     runners: list<array{number: int|string, name: string, odds: float, chance: float, first3: float, said?: float}>,
     *     bankers: list<array{number: int|string, chance: float}>,
     *     top3: float,
     *     quinella: array{pairs: list<array{runners: list<int|string>, chance: float}>},
     *     trifecta: array{tickets: array<int, array{places: list<list<int|string>>, bets: int, chance: float}>},
     *     fit: array{mark: string, score: float},
     *     roughies: list<array{number: int|string, chance: float, said: float, mark: string, for: list<string>, against: list<string>}>,
     *     outside: array{any: float, places: list<array{chance: float, runners: list<array{number: int|string, chance: float}>}>, runners: list<array>}
     * }|null runners likeliest first, with their chances of winning (chance) and of a first-three finish (first3), which is
     *     also a banker's chance; top3 = the chance that all of the three likeliest finish in the first three, in any order
     *     (what TicketStats counts as a hit); with a push the three likeliest are those most likely to fill the first three together,
     *     and said = the first3 by the odds alone; tickets by the most bets they may hold; fit = how well the race card backs these
     *     three (FirstThreeFit); roughies = the two best of the others (Roughies). Only these two are not worked out from the
     *     odds alone. outside = what goes outside our five, the first 3 and the roughies: for first, second and third place the chance
     *     of it and the runners likeliest to take that place, each with its own chance of finishing exactly there (places), the chance
     *     that at least one of the three places does (any), and every runner that is none of the five, as the roughies are given
     *     (runners). In a race of five there is none
     */
    public static function forRace(array $race): ?array
    {
        if (self::unavailableReason($race) !== null) {
            return null;
        }
        ['order' => $order, 'chances' => $chances] = $model = self::model($race);
        $bankers = array_values(array_filter($chances['runners'], static fn ($x) => $x['first3'] >= self::BANKER));

        // Every three of the likeliest runners; the first of them is our first 3. The fit is judged on top of the odds alone
        $trios  = [];
        $odds   = self::orders($race);
        $likely = array_slice($order, 0, FirstThreeFit::RUNNERS);
        foreach ($likely as $i => $x) {
            foreach (array_slice($likely, $i + 1, null, true) as $j => $y) {
                foreach (array_slice($likely, $j + 1) as $z) {
                    $trios[] = ['runners' => [$x, $y, $z], 'chance' => self::anyOrder($odds, [$x, $y, $z])];
                }
            }
        }

        $running  = array_values(self::running($race));
        $others   = Roughies::of($race, $running, $chances['runners']);
        $roughies = array_slice($others, 0, Roughies::COUNT);

        return $chances + [
            'bankers'  => array_map(static fn ($x) => ['number' => $x['number'], 'chance' => $x['first3']], $bankers),
            'fit'      => FirstThreeFit::of($running, $trios),
            'roughies' => $roughies,
            'outside'  => self::places($model, $roughies) + ['runners' => array_slice($others, Roughies::COUNT)],
        ] + self::bets($model);
    }

    /** Only the top3, quinella and trifecta of forRace(), for a race that has tickets: what follows from its odds and its push. */
    public static function tickets(array $race): array
    {
        $model = self::model($race, false);

        return ['top3' => $model['chances']['top3']] + self::bets($model);
    }

    /** Only the outside of forRace(), for a race that has tickets and these roughies, and without its runners: they need the race card. */
    public static function outside(array $race, array $roughies): array
    {
        return self::places(self::model($race, false), $roughies);
    }

    /** The quinella and trifecta of forRace(). */
    private static function bets(array $model): array
    {
        ['order' => $order, 'two' => $two] = $model;

        $pairs = [];
        foreach ($order as $i => $x) {
            foreach (array_slice($order, $i + 1) as $y) {
                $pairs[] = ['runners' => [$x, $y], 'chance' => $two($x, $y) + $two($y, $x)];
            }
        }
        usort($pairs, static fn ($a, $b) => $b['chance'] <=> $a['chance']);

        $n    = count($order);
        $half = intdiv($n * ($n - 1) * ($n - 2), 2);
        $most = array_map(static fn ($bets) => min($bets, $half), array_combine(self::TRIFECTA_BETS, self::TRIFECTA_BETS));

        return [
            'quinella' => ['pairs' => array_slice($pairs, 0, min(max(self::PAIRS), intdiv(count($pairs), 2)))],
            'trifecta' => ['tickets' => self::trifectas($model, $most)],
        ];
    }

    /**
     * Only the runners and top3 of forRace(), without looking for the tickets, which takes most of its time. For a race
     * that has tickets.
     *
     * @param bool $first3 false = without the runners' first3 (null): that takes most of the rest
     */
    public static function chances(array $race, bool $first3 = true): array
    {
        return self::model($race, $first3)['chances'];
    }

    /**
     * The chance of a finishing order: a function that takes the numbers of the first, the second and the third. For a race that has tickets.
     *
     * @param array<int|string, float> $push the push to use, whatever the race comes with. None = by the odds alone
     *
     * @return callable(int|string, int|string, int|string): float
     */
    public static function orders(array $race, array $push = []): callable
    {
        return self::model(['push' => $push] + $race, false)['three'];
    }

    /** Why a race has no ticket, for people; null when it has one. */
    public static function unavailableReason(array $race): ?string
    {
        $field  = self::running($race);
        $count  = count($field);
        $priced = count(array_filter($field, static fn ($r) => MarketOdds::odds($r['odds'] ?? null) !== null));

        return match (true) {
            ! isset(self::FIT[$race['discipline'] ?? '']) => 'Tickets cover thoroughbred, greyhound and harness races only.',
            $count === 0                                  => 'The feed has no runners for this race yet.',
            $count < self::MIN_RUNNERS                    => "Only {$count} runner" . ($count === 1 ? '' : 's') . ': too few for a ticket worth betting.',
            $priced === 0                                 => 'No prices yet. Some races get them only minutes before the start.',
            $priced < $count                              => "{$priced} of {$count} runners have a price now. A ticket needs them all.",
            default                                       => null,
        };
    }

    /**
     * What everything is worked out from: the runner numbers, our first 3 and then the others, each by their chance of winning; the
     * numbers by their strength for each place; the strengths for third place; the chance of two runners as first and second, and
     * of three as first, second and third; and what chances() gives.
     *
     * @return array{order: list<int|string>, places: list<list<int|string>>, strengths: array<int|string, float>, two: callable, three: callable, chances: array}
     */
    private static function model(array $race, bool $first3 = true): array
    {
        $runners = self::running($race);
        $market  = MarketOdds::chances($runners);
        uksort($market, static fn ($a, $b) => $market[$b] <=> $market[$a] ?: $a <=> $b);
        $order = array_keys($market); // likeliest first

        [$first, $second, $third] = self::FIT[$race['discipline']];
        $win  = array_map(static fn ($p) => $p ** $first, $market);
        $sum  = array_sum($win);
        $win  = array_map(static fn ($w) => $w / $sum, $win);
        $w2   = array_map(static fn ($w) => $w ** $second, $win);
        $w3   = array_map(static fn ($w) => $w ** $third, $win);
        foreach ($push = $race['push'] ?? [] as $n => $by) {
            $w2[$n] *= exp($by);
            $w3[$n] *= exp($by);
        }
        $sum2 = array_sum($w2);
        $sum3 = array_sum($w3);

        // $x first and $y second; then $z third
        $two   = static fn ($x, $y) => $win[$x] * $w2[$y] / ($sum2 - $w2[$x]);
        $three = static fn ($x, $y, $z) => $two($x, $y) * $w3[$z] / ($sum3 - $w3[$x] - $w3[$y]);

        // The runners by their strength for each place: the same order for all three without a push
        $by     = static function (array $strengths) use ($order): array {
            usort($order, static fn ($a, $b) => $strengths[$b] <=> $strengths[$a]); // equal ones stay as they are

            return $order;
        };
        $places = $push === [] ? [$order, $order, $order] : [$order, $by($w2), $by($w3)];
        $said   = $first3 ? self::firstThree($market, self::FIRST_THREE[$race['discipline']]) : [];
        $chance = $said;
        if ($push !== []) {
            ['best' => $best, 'in' => $in] = self::trios($three, $order);
            $order  = [...$best, ...array_values(array_diff($order, $best))];
            $chance = $first3 ? self::moved($said, self::trios(self::orders($race), $order)['in'], $in) : [];
        }
        $byNumber = array_column($runners, null, 'number');

        return ['order' => $order, 'places' => $places, 'strengths' => $w3, 'two' => $two, 'three' => $three, 'chances' => [
            'runners' => array_map(static fn ($n) => ['number' => $n, 'name' => (string) ($byNumber[$n]['name'] ?? ''), 'odds' => (float) $byNumber[$n]['odds'], 'chance' => $win[$n], 'first3' => $chance[$n] ?? null]
                + ($push === [] || ! $first3 ? [] : ['said' => $said[$n]]), $order),
            'top3'    => self::anyOrder($three, array_slice($order, 0, 3)),
        ]];
    }

    /**
     * Of every three of the runners: those most likely to fill the first three, in any order, and each runner's chance of being
     * among the ones that do.
     *
     * @return array{best: list<int|string>, in: array<int|string, float>} best in the order of $numbers
     */
    private static function trios(callable $three, array $numbers): array
    {
        $best = [];
        $most = -1.0;
        $in   = array_fill_keys($numbers, 0.0);
        foreach ($numbers as $i => $x) {
            foreach (array_slice($numbers, $i + 1, null, true) as $j => $y) {
                foreach (array_slice($numbers, $j + 1) as $z) {
                    $chance = self::anyOrder($three, [$x, $y, $z]);
                    foreach ([$x, $y, $z] as $n) {
                        $in[$n] += $chance;
                    }
                    if ($chance > $most) {
                        [$best, $most] = [[$x, $y, $z], $chance];
                    }
                }
            }
        }

        return ['best' => $best, 'in' => $in];
    }

    /** The chances of a first-three finish by the odds, moved as far as the push moves them in the ticket formula. */
    private static function moved(array $said, array $before, array $after): array
    {
        $odds = static fn (float $p) => $p / (1 - $p);
        foreach ($said as $n => $p) {
            $x        = $odds($p) * $odds($after[$n]) / $odds($before[$n]);
            $said[$n] = $x / (1 + $x);
        }

        return $said;
    }

    /** The chance that these three runners finish first, second and third, in any order. */
    private static function anyOrder(callable $three, array $trio): float
    {
        [$x, $y, $z] = $trio;

        return $three($x, $y, $z) + $three($x, $z, $y) + $three($y, $x, $z) + $three($y, $z, $x) + $three($z, $x, $y) + $three($z, $y, $x);
    }

    /**
     * The any and the places of outside in forRace(). The odds tell well in which races a place goes outside our five, but hardly
     * to whom: dev_guide/quinella-trifecta-review.md, sections 16 and 17.
     */
    private static function places(array $model, array $roughies): array
    {
        ['order' => $order, 'strengths' => $strengths, 'two' => $two] = $model;

        $others = array_diff(array_slice($order, 3), array_column($roughies, 'number'));
        $places = array_fill(0, 3, $none = array_fill_keys($others, 0.0)); // for each place the chance of each of them
        $all    = array_sum($strengths);
        $ours   = $all - array_sum(array_intersect_key($strengths, $none));
        $within = 0.0; // the chance that all three stay with our five
        foreach ($order as $x) {
            foreach ($order as $y) {
                if ($x === $y) {
                    continue;
                }
                $chance = $two($x, $y);
                $taken  = $strengths[$x] + $strengths[$y];
                $each   = $chance / ($all - $taken); // what one unit of strength gets of third place behind these two, as in model()
                if (isset($none[$x])) {
                    $places[0][$x] += $chance;
                }
                if (isset($none[$y])) {
                    $places[1][$y] += $chance;
                }
                if (! isset($none[$x]) && ! isset($none[$y])) {
                    $within += $each * ($ours - $taken);
                }
                foreach ($others as $z) {
                    $places[2][$z] += $z === $x || $z === $y ? 0 : $each * $strengths[$z];
                }
            }
        }

        return ['any' => $others === [] ? 0.0 : 1 - $within, 'places' => array_map(static function (array $chances): array {
            arsort($chances); // equal ones stay as they are: the likelier winner first
            $named = array_slice($chances, 0, self::NAMED, true);

            return ['chance' => (float) array_sum($chances), 'runners' => array_map(static fn ($n, $p) => ['number' => $n, 'chance' => $p], array_keys($named), $named)];
        }, $places)];
    }

    /** The runners still in the race. */
    private static function running(array $race): array
    {
        return array_filter((array) ($race['runners'] ?? []), static fn ($r) => empty($r['scratched']) && isset($r['number']));
    }

    /**
     * Each runner's chance of finishing in the first three: v / (v + k), with v its win chance to a power, and k the same for
     * the whole race and such that the chances add up to three. Adding up the trifecta chances instead gives favourites too
     * much. On 8,157 finished races the runners put at 80% or more that way made it 83% of the time where it said 87%; with
     * this formula 87% where it said 85%: dev_guide/quinella-trifecta-review.md, section 10.
     *
     * @param array<int|string, float> $market runner number => win chance
     *
     * @return array<int|string, float> in the same order
     */
    private static function firstThree(array $market, float $power): array
    {
        $v       = array_map(static fn ($p) => $p ** $power, $market);
        $chances = static fn (float $k) => array_map(static fn ($x) => $x / ($x + $k), $v);
        $low     = 0.0;
        $high    = 1.0; // always too much: the chances add up to less than one with it

        for ($i = 0; $i < 60; $i++) {
            $k = ($low + $high) / 2;
            array_sum($chances($k)) > 3 ? $low = $k : $high = $k;
        }

        return $chances($high);
    }

    /**
     * The likeliest trifecta ticket of each size, written as one bet: the best $a runners for first, the best $b for second and
     * the best $c for third (each place has the runners of the one before, so it holds a × (b − 1) × (c − 2) orders). It hits
     * nearly as often as the same number of single orders, which would have to be entered one by one.
     *
     * @param array           $model model()
     * @param array<int, int> $most  size => the most bets it may hold in this race
     *
     * @return array<int, array{places: list<list<int|string>>, bets: int, chance: float}> by size
     */
    private static function trifectas(array $model, array $most): array
    {
        ['places' => [$first, $second, $third], 'strengths' => $strengths, 'two' => $two] = $model;

        $best = array_fill_keys(array_keys($most), ['places' => [], 'bets' => 0, 'chance' => 0.0]);
        $n    = count($first);
        $all  = array_sum($strengths);

        for ($a = 1; $a <= $n; $a++) {
            $one    = array_slice($first, 0, $a);
            $others = array_values(array_diff($second, $one));
            for ($b = max($a, 2); $b <= $n && $a * ($b - 1) <= max($most); $b++) {
                $both = [...$one, ...array_slice($others, 0, $b - $a)];
                $rest = array_values(array_diff($third, $both));
                for ($c = max($b, 3); $c <= $n && $a * ($b - 1) * ($c - 2) <= max($most); $c++) {
                    $bets   = $a * ($b - 1) * ($c - 2);
                    $places = [$one, $both, [...$both, ...array_slice($rest, 0, $c - $b)]];
                    $on     = array_sum(array_map(static fn ($z) => $strengths[$z], $places[2]));
                    $chance = 0.0;
                    foreach ($one as $x) {
                        foreach ($both as $y) {
                            $chance += $x === $y ? 0 : $two($x, $y) * ($on - $strengths[$x] - $strengths[$y]) / ($all - $strengths[$x] - $strengths[$y]);
                        }
                    }
                    foreach ($most as $size => $limit) {
                        if ($bets <= $limit && $chance > $best[$size]['chance']) {
                            $best[$size] = ['places' => $places, 'bets' => $bets, 'chance' => $chance];
                        }
                    }
                }
            }
        }

        return $best;
    }
}
