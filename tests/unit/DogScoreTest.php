<?php

use App\Libraries\DogScore;
use App\Libraries\ExoticChances;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Our own 3 of a UK greyhound race.
 *
 * @internal
 */
final class DogScoreTest extends CIUnitTestCase
{
    private const ODDS = [1 => 2.5, 2 => 4.0, 3 => 5.0, 4 => 6.0, 5 => 12.0];

    /** What each dog did before, its last run first: day, place, speed, style. */
    private const RUNS = [
        1 => [['2027-01-04', 1, 1.0, -2.0], ['2026-12-28', 5, -1.0, -3.0], ['2026-12-20', 1, 2.0, -1.0], ['2026-12-10', 4, 0.0, null]],
        2 => [['2027-01-02', 2, .5, .5], ['2026-12-20', 3, .4, 1.0], ['2026-12-01', 2, .6, 0.0], ['2026-11-20', 3, .5, .5], ['2026-11-01', 2, .5, 1.5]],
        3 => [],
        4 => [['2027-01-08', 2, .2, 3.0], ['2027-01-01', 3, .1, 2.5], ['2026-12-24', 2, .3, 2.0], ['2026-08-01', 1, null, 9.0]], // the last one is too long ago to say how it runs now
        5 => [['2026-11-30', 6, null, null]],
    ];
    private const TRAPS = [1 => ['runs' => 300, 'more' => 9.0], 2 => ['runs' => 310, 'more' => -6.2], 3 => ['runs' => 305, 'more' => 0.0], 4 => ['runs' => 290, 'more' => 12.0], 5 => ['runs' => 300, 'more' => -15.0]];

    private static function own(array $runs = self::RUNS, array $traps = self::TRAPS): array
    {
        $race = ['discipline' => 'G', 'runners' => array_map(static fn ($n, $o) => ['number' => $n, 'odds' => $o], array_keys(self::ODDS), self::ODDS)];
        $runs = array_map(static fn ($all) => array_map(static fn ($r) => array_combine(['race_date', 'position', 'speed', 'style'], $r), $all), $runs);

        return DogScore::of($race, ExoticChances::forRace($race)['runners'], $runs, $traps, '2027-01-10') + ['top3' => ExoticChances::chances($race)['top3']];
    }

    /** Worked out apart from this code, from the notes of the study. */
    public function testOurOwnThreeMatchTheWorkedExample(): void
    {
        $own = self::own();

        $this->assertEqualsWithDelta([1 => -.2315, 2 => .3306, 3 => -.1069, 4 => .3611, 5 => -.3532], $own['push'], .00011);
        $this->assertSame([[2, false], [1, false], [4, true]], array_map(static fn ($x) => [$x['number'], $x['new']], $own['runners']));
        $this->assertSame([['number' => 3, 'against' => ['fewer runs than most']]], $own['out']); // whose place 4 took
        $this->assertEqualsWithDelta([.75136, .71060, .67263], array_column($own['runners'], 'chance'), .00003);
        $this->assertEqualsWithDelta([.66819, .76904, .56615], array_column($own['runners'], 'said'), .00001);
        $this->assertEqualsWithDelta([.27025, .22295], [$own['chance'], $own['top3']], .00001);
    }

    public function testTheFactThatCountsMostIsNamedFirst(): void
    {
        [$two, $one, $four] = self::own()['runners'];

        $this->assertSame([['often 2nd or 3rd', 'more runs than most', 'steady times'], []], [$two['for'], $two['against']]);
        $this->assertSame([['ran lately'], ['seldom 2nd or 3rd', 'starts better than it finishes', 'its times go up and down']], [$one['for'], $one['against']]);
        $this->assertSame([['finishes better than it starts', 'often 2nd or 3rd', 'ran lately', 'the trap does well here'], []], [$four['for'], $four['against']]);
    }

    public function testWithoutAHistoryTheyAreTheThreeOfTheOdds(): void
    {
        $own = self::own(array_fill_keys(array_keys(self::ODDS), []), []);

        $this->assertSame([1, 2, 3], array_column($own['runners'], 'number'));
        $this->assertSame(array_fill_keys(array_keys(self::ODDS), 0.0), $own['push']);
        $this->assertEqualsWithDelta(array_column($own['runners'], 'said'), array_column($own['runners'], 'chance'), 1e-12);
        $this->assertEqualsWithDelta($own['top3'], $own['chance'], 1e-12);
        $this->assertSame([[], [], []], [$own['runners'][0]['for'], $own['runners'][0]['against'], $own['out']]);
    }

    public function testOneOddFigureDoesNotDecideARace(): void
    {
        $far  = [3 => [['2027-01-08', 4, null, 26.0]]] + array_fill_keys(array_keys(self::ODDS), [['2027-01-08', 4, null, 0.0]]); // a slip of the clock
        $push = self::own($far, [])['push'];

        $this->assertEqualsWithDelta(5 * .0692, $push[3], .0001); // five steps at most
    }
}
