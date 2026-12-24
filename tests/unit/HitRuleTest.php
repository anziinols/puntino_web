<?php

use App\Libraries\HitRule;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class HitRuleTest extends CIUnitTestCase
{
    public function testFromOutcomeSaysHitOrMissAndWhichPickWon(): void
    {
        $analysis = ['picks' => [['number' => 4], ['number' => '7'], ['number' => 2]]];
        $outcome  = static fn (int $winner) => ['status' => 'resulted', 'runners' => array_map(
            static fn ($n) => ['n' => (string) $n, 'pos' => $n === $winner ? 1 : 5], [1, 2, 4, 7],
        )];

        foreach ([[4, true, 1], [7, true, 2], [2, false, 3], [1, false, 0]] as [$winner, $hit, $pick]) {
            $score = HitRule::fromOutcome($analysis, $outcome($winner));
            $this->assertSame([$hit, $pick], [$score['hit'], $score['winnerPick']], "winner {$winner}");
        }
    }

    public function testFromOutcomeHasNoScoreWithoutAWinner(): void
    {
        $analysis = ['picks' => [['number' => 4]]];

        $this->assertNull(HitRule::fromOutcome($analysis, []));
        $this->assertNull(HitRule::fromOutcome($analysis, ['status' => 'abandoned', 'runners' => []]));
        $this->assertNull(HitRule::fromOutcome($analysis, ['status' => 'resulted', 'runners' => [['n' => '4', 'scr' => 1, 'pos' => 1]]]));
    }

    public function testQuinellaAndTrifecta(): void
    {
        // positions of picks 1, 2, 3 (runners a, b, c; d and e are others) => quinella, exact trifecta, boxed trifecta
        foreach ([
            'in order'               => [[1, 2, 3, 4, 5], [true, true, true]],
            'first two swapped'      => [[2, 1, 3, 4, 5], [true, false, true]],
            'any order'              => [[3, 1, 2, 4, 5], [false, false, true]],
            'pick 3 fourth'          => [[1, 2, 4, 3, 5], [true, false, false]],
            'winner not picked'      => [[2, 3, 4, 1, 5], [false, false, false]],
            'pick 2 scratched'       => [[1, null, 2, 3, 4], [false, false, false]],
            'dead heat for first'    => [[1, 1, 3, 4, 5], [true, true, true]],
            'dead heat for second'   => [[1, 2, 2, 4, 5], [true, true, true]],
            'both second, not first' => [[2, 2, 4, 1, 5], [false, false, false]],
            'only the winner known'  => [[1, null, null, 0, null], [null, null, null]],
            'only two places known'  => [[1, 2, null, null, null], [true, null, null]],
        ] as $case => [$pos, $expected]) {
            $this->assertSame($expected, array_values(HitRule::exotics(['a', 'b', 'c'], array_combine(['a', 'b', 'c', 'd', 'e'], $pos))), $case);
        }

        $this->assertSame([true, null, null], array_values(HitRule::exotics(['a', 'b'], ['a' => 1, 'b' => 2, 'c' => 3]))); // two picks only
    }

    public function testMissedIsTheShareOfPicksOutsideAsManyPlaces(): void
    {
        foreach ([
            'four in the first four'  => [['a', 'b', 'c', 'd'], [3, 1, 4, 2, 5], 0.0],
            'three in the first four' => [['a', 'b', 'c', 'e'], [4, 1, 2, 3, 5], 25.0],
            'one in the first four'   => [['a', 'x', 'y', 'z'], [4, 1, 2, 3, 5], 75.0],
            'two in the first three'  => [['a', 'b', 'd'], [3, 1, 2, 4, 5], 33.3],
            'one in the first three'  => [['a', 'd', 'e'], [1, 2, 3, 4, 5], 66.7],
            'five, four in top four'  => [['a', 'b', 'c', 'd', 'e'], [3, 1, 4, 2, 5], 0.0],
            'five, three in top four' => [['a', 'b', 'c', 'e', 'x'], [3, 1, 4, 2, 5], 25.0],
            'none'                    => [['d', 'e'], [1, 2, 3, 4, null], 100.0],
            'scratched pick missed'   => [['a', 'e'], [1, 2, 3, 4, null], 50.0],
            'dead heat for second'    => [['b', 'c'], [1, 2, 2, 4, 5], 0.0],
            'fourth place not known'  => [['a', 'b', 'c', 'd'], [1, 2, 3, null, null], null],
            'places not known'      => [['a', 'b'], [1, null, null, 0, null], null],
            'no picks'              => [[], [1, 2, 3, 4, 5], null],
        ] as $case => [$picks, $pos, $expected]) {
            $this->assertSame($expected, HitRule::missed($picks, array_combine(['a', 'b', 'c', 'd', 'e'], $pos)), $case);
        }

        $this->assertSame(['Hit 25%', 'Hit 66.7%', 'Hit', 'Missed 75%', 'Missed 33.3%', 'Miss'], [HitRule::label(true, 75), HitRule::label(true, 33.3), HitRule::label(true, null), HitRule::label(false, 75), HitRule::label(false, 33.3), HitRule::label(false, null)]);
    }

    public function testMissedReachesSettledRacesAndOldReviews(): void
    {
        $analysis = ['picks' => [['number' => '4'], ['number' => '7']]];
        $outcome  = ['status' => 'resulted', 'runners' => [['n' => '1', 'pos' => 1], ['n' => '4', 'pos' => 2], ['n' => '2', 'pos' => 3], ['n' => '7', 'pos' => 4]]];
        $review   = ['positions' => ['4' => 2, '7' => 4]];

        $this->assertSame(50.0, HitRule::fromOutcome($analysis, $outcome)['missed']);
        $this->assertSame(50.0, HitRule::rescore($review, $analysis, $outcome)['missed']);
        $this->assertNull(HitRule::rescore($review, $analysis)['missed']); // the other places are not in the review
    }

    public function testMissedCountsTheValueAndRoughieTips(): void
    {
        // Picks 6, 1, 2 and roughie 3 ran 2nd, 3rd, 4th and 1st; the value tip is one of the picks and counts once
        $analysis = ['picks' => [['number' => '6'], ['number' => '1'], ['number' => '2']], 'value' => ['number' => 1], 'roughie' => ['number' => '3']];
        $outcome  = ['status' => 'resulted', 'runners' => [['n' => '1', 'pos' => 3], ['n' => '2', 'pos' => 4], ['n' => '3', 'pos' => 1], ['n' => '4'], ['n' => '6', 'pos' => 2]]];

        $this->assertSame(['6', '1', '2', '3'], HitRule::tips($analysis));
        $this->assertSame([false, 0.0], [HitRule::fromOutcome($analysis, $outcome)['hit'], HitRule::fromOutcome($analysis, $outcome)['missed']]);
    }

    public function testRatioOfHitsToMisses(): void
    {
        foreach ([[15, 10, '1.5 : 1'], [10, 25, '1 : 2.5'], [7, 7, '1 : 1'], [20, 10, '2 : 1'], [3, 0, '3 : 0'], [0, 0, '0 : 0']] as [$h, $m, $text]) {
            $this->assertSame($text, HitRule::ratio($h, $m));
        }
    }

    public function testExoticsReachSettledRacesAndOldReviews(): void
    {
        $analysis = ['picks' => [['number' => '4'], ['number' => '7'], ['number' => '2']]];
        $outcome  = ['status' => 'resulted', 'runners' => [['n' => '7', 'pos' => 1], ['n' => '4', 'pos' => 2], ['n' => '2', 'pos' => 3], ['n' => '1', 'pos' => 4]]];
        $this->assertSame(['Quinella', 'Boxed trifecta'], HitRule::bets(HitRule::fromOutcome($analysis, $outcome)['exotics']));

        // a review saved before exotics existed: worked out from the tipped runners' positions
        $old = ['verdict' => 'hit', 'score' => ['hit' => true, 'winnerPick' => 2, 'top' => 2], 'positions' => ['4' => 2, '7' => 1, '2' => null]];
        $new = HitRule::rescore($old, $analysis);
        $this->assertSame(['quinella' => true, 'trifecta' => null, 'trifectaBox' => null], $new['exotics']); // third place not known

        // The stored result fills in the places the review did not have yet
        $early = ['verdict' => 'hit', 'score' => $old['score'], 'positions' => ['4' => null, '7' => 1, '2' => null], 'exotics' => ['quinella' => null, 'trifecta' => null, 'trifectaBox' => null]];
        $full  = HitRule::rescore($early, $analysis, $outcome);
        $this->assertSame([['quinella' => true, 'trifecta' => false, 'trifectaBox' => true], [2, 1, 3]], [$full['exotics'], array_values($full['positions'])]);
        $winnerOnly = ['status' => 'resulted', 'runners' => [['n' => '7', 'pos' => 1], ['n' => '4'], ['n' => '2']]];
        $this->assertNull(HitRule::rescore($early, $analysis, $winnerOnly)['exotics']['quinella']);
        $this->assertSame($old['score'], $new['score']);

        $this->assertSame(['Trifecta'], HitRule::bets(['quinella' => null, 'trifecta' => true, 'trifectaBox' => true]));
        $this->assertSame('Quinella: miss. Trifecta: miss, but the three placed in another order (boxed trifecta: hit).',
            HitRule::describeExotics(['quinella' => false, 'trifecta' => false, 'trifectaBox' => true]));
    }
}
