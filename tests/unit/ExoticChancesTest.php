<?php

use App\Libraries\ExoticChances;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class ExoticChancesTest extends CIUnitTestCase
{
    /** A race whose win chances are exactly the given ones: runner number => chance. */
    private static function race(array $chances, string $type = 'G'): array
    {
        return ['discipline' => $type, 'runners' => array_map(
            static fn ($n, $p) => ['number' => $n, 'name' => "Runner {$n}", 'odds' => 1 / $p, 'scratched' => false], array_keys($chances), $chances)];
    }

    /** Every order a ticket covers. */
    private static function orders(array $places): array
    {
        $out = [];
        foreach ($places[0] as $x) {
            foreach ($places[1] as $y) {
                foreach ($places[2] as $z) {
                    if (count(array_unique([$x, $y, $z])) === 3) {
                        $out[] = "{$x}-{$y}-{$z}";
                    }
                }
            }
        }

        return $out;
    }

    /** Worked out apart from this code, in the study the powers come from (dev_guide/quinella-trifecta-review.md). */
    public function testChancesMatchTheWorkedExample(): void
    {
        $t = ExoticChances::forRace(self::race([3 => .15, 1 => .40, 6 => .04, 2 => .25, 5 => .06, 4 => .10]));

        $this->assertSame([1, 2, 3, 4, 5, 6], array_column($t['runners'], 'number')); // likeliest first
        $best = array_slice($t['quinella']['pairs'], 0, 3);
        $this->assertSame([[1, 2], [1, 3], [1, 4]], array_column($best, 'runners'));
        $this->assertEqualsWithDelta([.283, .168, .115], array_column($best, 'chance'), .0005);
    }

    /** Worked out apart from this code too (dev_guide/pre-jump-indicators-review.md). */
    public function testFirstThreeChancesAddUpToThreeAndThoseOf80PercentAreBankers(): void
    {
        $race = [3 => .15, 1 => .40, 6 => .04, 2 => .25, 5 => .06, 4 => .10];
        foreach ([
            'T' => [.7924, .6908, .5551, .4401, .3051, .2166],
            'G' => [.7785, .6801, .5517, .4436, .3158, .2303],
            'H' => [.7744, .6770, .5507, .4447, .3190, .2343],
        ] as $type => $first3) {
            $t = ExoticChances::forRace(self::race($race, $type));
            $this->assertEqualsWithDelta($first3, array_column($t['runners'], 'first3'), .0001); // likeliest first
            $this->assertEqualsWithDelta(3.0, array_sum(array_column($t['runners'], 'first3')), 1e-9);
            $this->assertSame([], $t['bankers']); // 79% is not enough
        }

        $two = ExoticChances::forRace(self::race([4 => 1 / 21, 1 => 1 / 1.6, 5 => 1 / 34, 2 => 1 / 3.2, 3 => 1 / 9]));
        $this->assertSame([1, 2], array_column($two['bankers'], 'number'));
        $this->assertEqualsWithDelta([.9080, .8247], array_column($two['bankers'], 'chance'), .0001);
    }

    public function testTheChanceThatTheThreeLikeliestAreTheFirstThree(): void
    {
        foreach (['T' => 0.2489, 'G' => 0.2164, 'H' => 0.2165] as $type => $chance) { // worked out apart from this code, from every order of the race
            $this->assertEqualsWithDelta($chance, ExoticChances::forRace(self::race([3 => .15, 1 => .40, 6 => .04, 2 => .25, 5 => .06, 4 => .10], $type))['top3'], .0001);
        }
    }

    /** Worked out apart from this code too, from every order of the race. */
    public function testTheChancesThatThePlacesGoOutsideOurFive(): void
    {
        $outside = static fn (array $race) => array_diff_key(ExoticChances::forRace($race)['outside'], ['runners' => 0]);
        $place   = static fn (float $chance, array $named) => ['chance' => $chance, 'runners' => array_map(static fn ($n, $p) => ['number' => $n, 'chance' => $p], array_keys($named), $named)];

        foreach (['T' => [.2005, .0337, .0604, .1064], 'G' => [.2299, .0249, .0789, .1261], 'H' => [.2288, .0337, .0765, .1186]] as $type => [$any, $first, $second, $third]) { // of six runners only 6 is neither in the first 3 nor a roughie
            $this->assertEqualsWithDelta(['any' => $any, 'places' => [$place($first, [6 => $first]), $place($second, [6 => $second]), $place($third, [6 => $third])]],
                $outside(self::race([3 => .15, 1 => .40, 6 => .04, 2 => .25, 5 => .06, 4 => .10], $type)), .0001);
        }

        $eight = self::race([1 => .30, 2 => .20, 3 => .15, 4 => .12, 5 => .09, 6 => .07, 7 => .04, 8 => .03], 'T');
        $this->assertEqualsWithDelta(['any' => .4985, 'places' => [$place(.1247, [6 => .0645, 7 => .0348]), $place(.1790, [6 => .0861, 7 => .0525]), $place(.2521, [6 => .1104, 7 => .0777])]], $outside($eight), .0001); // of 6, 7 and 8 the two likeliest

        // With good signs 6 is a roughie, so it is one of the five, and 5 is not
        foreach ($eight['runners'] as &$r) {
            $r['form'] = [5 => '', 6 => '23x2325'][$r['number']] ?? '7777';
        }
        unset($r);
        $this->assertSame([4, 6], array_column(ExoticChances::forRace($eight)['roughies'], 'number'));
        $this->assertEqualsWithDelta($six = ['any' => .5442, 'places' => [$place(.1453, [5 => .0850, 7 => .0348]), $place(.1995, [5 => .1066, 7 => .0525]), $place(.2685, [5 => .1268, 7 => .0777])]], $outside($eight), .0001);
        $this->assertEqualsWithDelta($six, ExoticChances::outside($eight, [['number' => 4], ['number' => 6]]), .0001); // the same from the saved roughies

        // Everyone else comes with what the race card says, as the roughies do
        $others = ExoticChances::forRace($eight)['outside']['runners'];
        $this->assertSame([[5, 'poor', ['never raced']], [7, 'normal', []], [8, 'normal', []]], array_map(static fn ($x) => [$x['number'], $x['mark'], $x['against']], $others));

        $this->assertSame(['any' => 0.0, 'places' => array_fill(0, 3, $place(0.0, []))], $outside(self::race([1 => .4, 2 => .25, 3 => .2, 4 => .1, 5 => .05]))); // in a race of five there is no other
    }

    public function testEveryOrderTogetherIsCertain(): void
    {
        foreach (['T', 'G', 'H'] as $type) {
            // A fifth runner with next to no chance: a ticket on the other four has every order that can happen
            $t = ExoticChances::forRace(self::race([1 => .4, 2 => .3, 3 => .2, 4 => .1 - 1e-12, 5 => 1e-12], $type));
            $this->assertEqualsWithDelta(1.0, array_sum(array_column($t['runners'], 'chance')), 1e-9);
            $this->assertSame([[1, 2, 3, 4], 24], [$t['trifecta']['tickets'][24]['places'][2], $t['trifecta']['tickets'][24]['bets']]);
            $this->assertEqualsWithDelta(1.0, $t['trifecta']['tickets'][24]['chance'], .001);
        }
    }

    public function testAPushMovesSecondAndThirdPlaceButNotTheWinner(): void
    {
        $race   = self::race([1 => .35, 2 => .25, 3 => .20, 4 => .12, 5 => .08]);
        $plain  = ExoticChances::orders($race);
        $pushed = ExoticChances::orders($race, [4 => .3, 2 => -.1]);
        $sum    = static fn (callable $order, callable $wanted) => array_sum(array_map(static fn ($o) => $wanted($o) ? $order(...$o) : 0,
            array_map(static fn ($o) => explode('-', $o), self::orders([[1, 2, 3, 4, 5], [1, 2, 3, 4, 5], [1, 2, 3, 4, 5]]))));

        $this->assertEqualsWithDelta(1.0, $sum($pushed, static fn ($o) => true), 1e-9);
        $this->assertEqualsWithDelta(ExoticChances::chances($race)['top3'], $sum($plain, static fn ($o) => max($o) <= 3), 1e-9);
        foreach ([1, 2, 4] as $n) {
            $this->assertEqualsWithDelta($sum($plain, static fn ($o) => $o[0] == $n), $sum($pushed, static fn ($o) => $o[0] == $n), 1e-9); // it wins as often
        }
        $second = static fn (callable $order, int $n) => $sum($order, static fn ($o) => $o[0] == 1 && $o[1] == $n);
        $this->assertEqualsWithDelta(exp(.4), $second($pushed, 4) / $second($pushed, 2) / ($second($plain, 4) / $second($plain, 2)), 1e-9);
    }

    /** With a push the first 3, the bankers and every ticket go by the odds and the push together. */
    public function testEveryPickGoesByThePushOfARace(): void
    {
        $race  = self::race([1 => .30, 2 => .22, 3 => .19, 4 => .17, 5 => .12]);
        $plain = ExoticChances::forRace($race);
        $push  = [1 => 0, 2 => .1, 3 => -.3, 4 => .3, 5 => 0];
        $with  = ExoticChances::forRace(['push' => $push] + $race);
        $order = ExoticChances::orders($race, $push);

        $this->assertSame([[1, 2, 3, 4, 5], [1, 2, 4, 3, 5]], [array_column($plain['runners'], 'number'), array_column($with['runners'], 'number')]); // 4 comes in for 3
        $this->assertGreaterThan(ExoticChances::orders($race)(1, 2, 4), $order(1, 2, 4));
        $this->assertEqualsWithDelta($order(1, 2, 4) + $order(1, 4, 2) + $order(2, 1, 4) + $order(2, 4, 1) + $order(4, 1, 2) + $order(4, 2, 1), $with['top3'], 1e-9);
        $byNumber = static fn (array $t, string $what) => array_column($t['runners'], $what, 'number');
        foreach ([1, 2, 3, 4, 5] as $n) {
            $this->assertEqualsWithDelta($byNumber($plain, 'chance')[$n], $byNumber($with, 'chance')[$n], 1e-12); // the winner stays with the odds
            $this->assertEqualsWithDelta($byNumber($plain, 'first3')[$n], $byNumber($with, 'said')[$n], 1e-12);
        }
        $this->assertGreaterThan($byNumber($plain, 'first3')[4], $byNumber($with, 'first3')[4]);
        $this->assertLessThan($byNumber($plain, 'first3')[3], $byNumber($with, 'first3')[3]);
        $this->assertArrayNotHasKey('said', $plain['runners'][0]);

        // Each ticket has the chance of its orders, first by the odds and then by strength for second and third
        foreach ($with['trifecta']['tickets'] as $size => $ticket) {
            $orders = array_map(static fn ($o) => array_map('intval', explode('-', $o)), self::orders($ticket['places']));
            $this->assertCount($ticket['bets'], $orders);
            $this->assertEqualsWithDelta(array_sum(array_map(static fn ($o) => $order(...$o), $orders)), $ticket['chance'], 1e-9);
        }
        $this->assertSame([1, 4, 2, 5, 3], $with['trifecta']['tickets'][6]['places'][2]); // 4 is now the strongest for second and third, 3 the weakest
        $this->assertEqualsWithDelta(array_sum(array_map(static fn ($z) => $order(1, 4, $z) + $order(4, 1, $z), [2, 3, 5])), array_column($with['quinella']['pairs'], 'chance', null)[array_search([1, 4], array_column($with['quinella']['pairs'], 'runners'), true)], 1e-9);
    }

    public function testATicketIsOneBetWithinItsSize(): void
    {
        $t = ExoticChances::forRace(self::race([1 => .30, 2 => .20, 3 => .15, 4 => .12, 5 => .09, 6 => .07, 7 => .04, 8 => .03], 'T'))['trifecta']['tickets'];

        $this->assertSame(ExoticChances::TRIFECTA_BETS, array_keys($t));
        foreach ($t as $most => $ticket) {
            [$first, $second, $third] = $ticket['places'];
            $this->assertLessThanOrEqual($most, $ticket['bets']);
            $this->assertCount($ticket['bets'], self::orders($ticket['places']));
            $this->assertSame($first, array_slice($second, 0, count($first)));   // the runners for first are in second and third too
            $this->assertSame($second, array_slice($third, 0, count($second)));
        }
        $this->assertGreaterThan($t[6]['chance'], $t[12]['chance']);
        $this->assertGreaterThan($t[12]['chance'], $t[24]['chance']);
        $this->assertGreaterThan($t[24]['chance'], $t[60]['chance']);
    }

    /** A ticket with every order of its race would hit by itself. */
    public function testNoTicketHoldsMoreThanHalfOfWhatCanHappen(): void
    {
        $odds = [1 => .30, 2 => .22, 3 => .18, 4 => .16, 5 => .14];
        $five = ExoticChances::forRace(self::race($odds));
        $six  = ExoticChances::forRace(self::race([6 => .10] + $odds));

        $this->assertSame([5, 6], [count($five['quinella']['pairs']), count($six['quinella']['pairs'])]); // of 10 and 15 pairs
        $this->assertLessThanOrEqual(30, $five['trifecta']['tickets'][60]['bets']); // of 60 orders
        $this->assertGreaterThan(24, $five['trifecta']['tickets'][60]['bets']);
        $this->assertSame(60, $six['trifecta']['tickets'][60]['bets']); // of 120
    }

    public function testTheTicketsAloneAreThoseOfTheRace(): void
    {
        $race = self::race([1 => .30, 2 => .20, 3 => .15, 4 => .12, 5 => .09, 6 => .07, 7 => .04, 8 => .03], 'T');

        $this->assertEquals(array_intersect_key(ExoticChances::forRace($race), ['top3' => 0, 'quinella' => 0, 'trifecta' => 0]), ExoticChances::tickets($race));
    }

    public function testAScratchedRunnerIsLeftOutAndTheOthersAreRepriced(): void
    {
        $five = self::race([1 => .4, 2 => .25, 3 => .2, 4 => .1, 5 => .05]);
        $race = $five;
        $race['runners'][] = ['number' => 9, 'name' => 'Gone', 'odds' => 1.5, 'scratched' => true]; // the feed keeps its last price

        $this->assertNotNull(ExoticChances::forRace($race));
        $this->assertEquals(ExoticChances::forRace($five), ExoticChances::forRace($race));
    }

    public function testARaceWithoutATicketSaysWhy(): void
    {
        $six = self::race([1 => .3, 2 => .2, 3 => .2, 4 => .1, 5 => .1, 6 => .1]);
        $this->assertNull(ExoticChances::unavailableReason($six));

        $part = $none = $small = $six;
        $part['runners'][5]['odds'] = null; // 5 of 6 priced would do for MarketOdds, not for a ticket
        foreach (array_keys($none['runners']) as $i) {
            $none['runners'][$i]['odds'] = null;
        }
        $small['runners'][0]['scratched'] = $small['runners'][1]['scratched'] = true; // 4 left: a ticket would cover every order

        foreach ([
            '5 of 6 runners have a price now'  => $part,
            'No prices yet'                    => $none,
            'Only 4 runners'                   => $small,
            'The feed has no runners'          => ['discipline' => 'T', 'runners' => []],
            'thoroughbred, greyhound and harn' => ['discipline' => ''] + $six,
        ] as $why => $race) {
            $this->assertNull(ExoticChances::forRace($race));
            $this->assertStringContainsString($why, (string) ExoticChances::unavailableReason($race));
        }
    }
}
