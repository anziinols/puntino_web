<?php

use App\Libraries\ExoticChances;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The fit of the first 3, as the Tickets page gets it: through ExoticChances::forRace().
 *
 * @internal
 */
final class FirstThreeFitTest extends CIUnitTestCase
{
    private const CHANCES = [1 => .30, 2 => .20, 3 => .15, 4 => .12, 5 => .09, 6 => .07, 7 => .04, 8 => .03];

    /** The fit of a race with these win chances, and these facts of some runners: number => facts. The first 3 are 1, 2 and 3. */
    private static function fit(array $facts, array $chances = self::CHANCES, array $all = []): array
    {
        return ExoticChances::forRace(['discipline' => 'G', 'runners' => array_map(
            static fn ($n, $p) => ($facts[$n] ?? []) + $all + ['number' => $n, 'odds' => 1 / $p, 'scratched' => false], array_keys($chances), $chances)])['fit'];
    }

    /** Worked out apart from this code, over every order of the race. */
    public function testTheFitMatchesTheWorkedExample(): void
    {
        $fit = self::fit([
            1 => ['form' => '2321', 'speed_map' => 'Leader', 'prize_money' => 9000.0, 'barrier' => 1],
            2 => ['form' => 'x5324', 'speed_map' => 'Pace', 'prize_money' => 4000.0, 'barrier' => 2],
            3 => ['form' => '13x', 'speed_map' => 'Leader', 'prize_money' => 500.0, 'barrier' => 8],
            4 => ['form' => '76x4', 'speed_map' => 'Off Pace', 'prize_money' => null, 'barrier' => 4],
            5 => ['form' => '2', 'speed_map' => 'Midfield', 'prize_money' => 100.0, 'barrier' => 5],
            6 => ['form' => '', 'speed_map' => '', 'prize_money' => 0.0, 'barrier' => 7],
        ], [1 => .36, 2 => .24, 3 => .15, 4 => .10, 5 => .08, 6 => .07]);

        $this->assertSame('good', $fit['mark']);
        $this->assertEqualsWithDelta(1.12223, $fit['score'], .00001);
    }

    public function testWithoutFactsTheFitIsNormal(): void
    {
        $this->assertSame(['normal', 1.0], array_values(self::fit([])));
        $this->assertEqualsWithDelta(1.0, self::fit([], all: ['form' => '1234', 'speed_map' => 'Pace', 'prize_money' => 5000.0])['score'], 1e-9); // the same for all
    }

    public function testEachFactCountsForOrAgainstOurThree(): void
    {
        $ours  = static fn (array $fact, array $others) => self::fit([1 => $fact, 2 => $fact, 3 => $fact], all: $others)['mark'];
        $raced = ['form' => '5555'];

        $this->assertSame(['good', 'poor'], [$ours(['form' => '2323'], $raced), $ours($raced, ['form' => '2323'])]);   // seconds and thirds
        $this->assertSame(['good', 'poor'], [$ours($raced, ['form' => '5']), $ours(['form' => '5'], $raced)]);         // starts
        $this->assertSame(['poor', 'poor'], [$ours(['form' => '5555x'], $raced), $ours(['form' => '555x5'], $raced)]); // first and second run after a break
        $this->assertSame('normal', $ours(['form' => '55x55'], $raced)); // the third is a run like any other
        $this->assertSame(['poor', 'good'], [$ours(['speed_map' => 'Leader'], ['speed_map' => 'Pace']), $ours(['speed_map' => 'Pace'], ['speed_map' => 'Leader'])]);
        $this->assertSame(['good', 'poor'], [$ours(['prize_money' => 90000.0], ['prize_money' => 900.0]), $ours(['prize_money' => 0.0], ['prize_money' => 9000.0])]);
    }

    public function testRunnersDrawnSideBySideFitAndThoseFarApartDoNot(): void
    {
        $drawn = static fn (array $places) => self::fit(array_map(static fn ($b) => ['barrier' => $b], $places))['score'];

        $near = $drawn([1 => 3, 2 => 4, 3 => 5, 4 => 1, 5 => 2, 6 => 6, 7 => 7, 8 => 8]);
        $far  = $drawn([1 => 1, 2 => 8, 3 => 4, 4 => 2, 5 => 3, 6 => 5, 7 => 6, 8 => 7]);
        $this->assertGreaterThan(1.05, $near);
        $this->assertLessThan(.95, $far);

        $this->assertSame($near, $drawn([1 => 5, 2 => 7, 3 => 9, 4 => 1, 5 => 3, 6 => 11, 7 => 13, 8 => 15])); // empty boxes between do not count
        $this->assertSame(1.0, $drawn([1 => 3, 2 => 4, 3 => 5]));                                             // the draw of the others is not known
        $this->assertSame(1.0, $drawn(array_fill(1, 8, 0)));
    }

    public function testAScratchedRunnerDoesNotCount(): void
    {
        $facts = [1 => ['form' => '2323', 'barrier' => 1], 2 => ['form' => '23', 'barrier' => 2], 3 => ['form' => '1x', 'barrier' => 4], 4 => ['form' => '8', 'barrier' => 5], 5 => ['form' => '777', 'barrier' => 6]];
        $five  = array_slice(self::CHANCES, 0, 5, true);
        $six   = [1 => .30, 2 => .20, 3 => .15, 4 => .12, 5 => .09, 9 => .50];

        $this->assertEqualsWithDelta(self::fit($facts, $five)['score'], self::fit($facts + [9 => ['form' => '1111', 'barrier' => 3, 'scratched' => true]], $six)['score'], 1e-9);
    }
}
