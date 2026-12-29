<?php

use App\Libraries\ExoticChances;
use App\Libraries\Roughies;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The roughies of a race, as the Tickets page gets them: through ExoticChances::forRace().
 *
 * @internal
 */
final class RoughiesTest extends CIUnitTestCase
{
    /** Win chances of eight runners: the first 3 are 1, 2 and 3. */
    private const CHANCES = [1 => .30, 2 => .20, 3 => .15, 4 => .12, 5 => .09, 6 => .07, 7 => .04, 8 => .03];

    /** What forRace() gives for a race. $facts = runner number => its facts, $all = those of the other runners, $race = those of the race. */
    private static function race(array $facts = [], array $all = [], array $race = [], array $chances = self::CHANCES): array
    {
        return ExoticChances::forRace($race + ['discipline' => 'T', 'runners' => array_map(
            static fn ($n, $p) => ($facts[$n] ?? $all) + ['number' => $n, 'odds' => 1 / $p, 'scratched' => false], array_keys($chances), $chances)]);
    }

    /** What speaks for and against runner 4, which is always one of the roughies here. */
    private static function signsOf4(array $facts, array $all = [], array $race = []): array
    {
        $x = array_column(self::race($facts, $all, $race)['roughies'], null, 'number')[4];

        return [$x['for'], $x['against']];
    }

    /** Worked out apart from this code, from the notes of the study. */
    public function testTheRoughiesMatchTheWorkedExample(): void
    {
        $roughies = self::race([
            1 => ['form' => '2321', 'speed_map' => 'Leader', 'prize_money' => 90000.0, 'barrier' => 4, 'age' => 4],
            2 => ['form' => 'x5324', 'speed_map' => 'Pace', 'prize_money' => 40000.0, 'barrier' => 1, 'age' => 5],
            3 => ['form' => '13x', 'speed_map' => 'Leader', 'prize_money' => 5000.0, 'barrier' => 8, 'age' => 3],
            4 => ['form' => '76x4', 'speed_map' => 'Midfield', 'prize_money' => null, 'barrier' => 5, 'age' => 6, 'gear' => 'Blinkers OFF, Tongue Tie'],
            5 => ['form' => '22345x3425', 'speed_map' => 'Backmarker', 'prize_money' => 20000.0, 'barrier' => 3, 'age' => 4],
            6 => ['form' => '0', 'speed_map' => '', 'prize_money' => 0.0, 'barrier' => 7, 'age' => 4],
            7 => ['form' => '11234', 'speed_map' => 'Off Pace', 'prize_money' => 15000.0, 'barrier' => 2, 'age' => 4],
            8 => ['form' => '9180', 'speed_map' => 'Midfield', 'prize_money' => 300000.0, 'barrier' => 6, 'age' => 7],
        ], race: ['surface' => 'turf', 'country' => 'AUS', 'comment' => 'FIVE (5) will go close. ONE (1) is the danger.'])['roughies'];

        $this->assertSame([[5, 'good'], [4, 'poor']], array_map(static fn ($x) => [$x['number'], $x['mark']], $roughies)); // their odds have 4 before 5
        $this->assertEqualsWithDelta([.40445, .35031], array_column($roughies, 'chance'), .00001);
        $this->assertEqualsWithDelta([.33380, .41021], array_column($roughies, 'said'), .00001);
        $this->assertSame([ // the sign that counts most first
            ['drawn in the middle', '4th to 6th run after a break', 'more runs than most', 'settles behind the leaders'], ["the expert's first choice"],
            ['drawn in the middle', 'settles behind the leaders'], ['blinkers off', 'second run after a break', 'older than most'],
        ], [$roughies[0]['for'], $roughies[0]['against'], $roughies[1]['for'], $roughies[1]['against']]);
    }

    public function testWithoutSignsTheyAreTheNextTwoInTheOdds(): void
    {
        $race = self::race();

        $this->assertSame([4, 5], array_column($race['roughies'], 'number'));
        $this->assertEqualsWithDelta(array_slice(array_column($race['runners'], 'first3'), 3, 2), array_column($race['roughies'], 'chance'), 1e-12);
        $this->assertSame(array_slice(array_column($race['runners'], 'first3'), 3, 2), array_column($race['roughies'], 'said'));
        $this->assertSame([['normal', [], []], ['normal', [], []]], array_map(static fn ($x) => [$x['mark'], $x['for'], $x['against']], $race['roughies']));
        $this->assertEquals($race['roughies'], self::race(all: ['form' => '1234x567', 'speed_map' => 'Pace', 'prize_money' => 5000.0, 'age' => 5])['roughies']); // the same for all
    }

    public function testSignsCanBringInAnotherRunnerButNeverOneOfTheFirst3(): void
    {
        $this->assertSame([4, 6], array_column(self::race([5 => ['form' => ''], 6 => ['form' => '23x2325']], ['form' => '7777'])['roughies'], 'number'));
        $this->assertSame([4, 5], array_column(self::race([1 => ['form' => ''], 2 => ['form' => ''], 3 => ['form' => '7x']], ['form' => '23x2325'])['roughies'], 'number'));
        $this->assertSame([4, 5], array_column(self::race(chances: [1 => .4, 2 => .25, 3 => .15, 4 => .12, 5 => .08])['roughies'], 'number')); // five runners: there are only two
        $this->assertCount(Roughies::COUNT, self::race()['roughies']);
    }

    public function testEachSignIsNamedForOrAgainst(): void
    {
        $form = static fn (string $its, string $others) => self::signsOf4([4 => ['form' => $its]], ['form' => $others]);

        $this->assertSame([[], ['never raced']], $form('', '7777'));
        $this->assertSame([[], ['3 runs or fewer']], $form('777', '7777'));
        $this->assertSame([['more runs than most'], []], $form('7777', ''));
        $this->assertSame([['many 2nds and 3rds'], []], $form('2327', '7777'));
        $this->assertSame([[], ['few 2nds and 3rds']], $form('7777', '2327'));
        $this->assertSame([['first four in 4 of its last 5'], []], $form('44447', '77777'));
        $this->assertSame([['4th to 6th last start'], []], $form('7775', '7777'));
        $this->assertSame([[], ['last win 2 or 3 starts ago']], $form('7177', '1777'));
        $this->assertSame([[], []], $form('1777', '7777')); // that win is too long ago
        $this->assertSame([[], []], $form('7070', '7777')); // 0 = tenth
        $this->assertSame([[], ['first run after a break']], $form('7777x', '7777'));
        $this->assertSame([[], ['second run after a break']], $form('777x7', '7777'));
        $this->assertSame([[], []], $form('77x77', '7777'));
        $this->assertSame([['4th to 6th run after a break'], []], $form('7x7777', '77777'));
        $this->assertSame([['not just back from a break'], []], $form('7777', '7777x'));

        $map = static fn (string $its, string $others, array $more = []) => self::signsOf4([4 => ['speed_map' => $its]] + $more, ['speed_map' => $others]);
        $this->assertSame([[], ['runs near the lead']], $map('Pace', 'Midfield'));
        $this->assertSame([[], ['runs near the lead']], $map('Leader', 'Midfield')); // the only leader
        $this->assertSame([[], ['one of several leaders']], $map('Leader', 'Midfield', [1 => ['speed_map' => 'Leader']]));
        $this->assertSame([['settles behind the leaders'], []], $map('Backmarker', 'Pace'));

        $this->assertSame([['younger than most'], []], self::signsOf4([4 => ['age' => 3]], ['age' => 5]));
        $this->assertSame([[], ['older than most']], self::signsOf4([4 => ['age' => 9]], ['age' => 5]));
        $this->assertSame([['more prize money than most'], []], self::signsOf4([4 => ['prize_money' => 1e6]], ['prize_money' => 1e3]));
        $money = static fn (float $its) => array_map(static fn ($m) => ['prize_money' => $m], [1 => 8e3, 2 => 7e3, 3 => 6e3, 4 => $its, 5 => 5e3, 6 => 4500.0, 7 => 4e3, 8 => 3500.0]);
        $this->assertSame([[], ['least prize money']], self::signsOf4($money(3e3)));
        $this->assertSame([[], []], self::signsOf4($money(4200.0)));

        $this->assertSame([[], ["the expert's first choice"]], self::signsOf4([], race: ['comment' => 'NINE (9) is out. FOUR (4) goes well, as does ONE (1).'])); // 9 does not run
        $this->assertSame([[], []], self::signsOf4([], race: ['comment' => 'ONE (1) goes well, as does FOUR (4).']));
        $this->assertSame([[], ['blinkers off']], self::signsOf4([4 => ['gear' => 'Tongue Tie, Blinkers OFF FIRST TIME']]));
        $this->assertSame([[], []], self::signsOf4([4 => ['gear' => 'Tongue Tie OFF [Blinkers]']])); // the tongue tie is off, the blinkers are worn
    }

    public function testWhatTheDrawIsWorthDependsOnTheKindOfRace(): void
    {
        // Runner 4 at this gate, the others in number order from 1 on; for harness races all in the front row
        $drawn = static function (int $gate, array $race): array {
            $gates = array_values(array_diff(range(1, 8), [$gate]));
            $facts = [];
            foreach (array_diff(range(1, 8), [4]) as $i => $n) {
                $facts[$n] = ['barrier' => $gates[$i < 3 ? $i : $i - 1]];
            }
            $facts[4] = ['barrier' => $gate];

            return self::signsOf4(array_map(static fn ($f) => $f + ['barrier_position' => ($race['discipline'] ?? '') === 'H' ? "Fr{$f['barrier']}" : ''], $facts), race: $race);
        };

        $this->assertSame([['trap 1'], []], $drawn(1, ['discipline' => 'G', 'country' => 'UK']));
        $this->assertSame([['trap 1'], []], $drawn(1, ['discipline' => 'G', 'country' => 'IRE']));
        $this->assertSame([['drawn inside'], []], $drawn(1, ['discipline' => 'G', 'country' => 'AUS']));
        $this->assertSame([[], ['drawn on the rail']], $drawn(1, ['surface' => 'turf']));
        $this->assertSame([['drawn in the middle'], []], $drawn(4, ['surface' => 'turf']));
        $this->assertSame([['drawn inside'], []], $drawn(1, ['surface' => 'dirt']));
        $this->assertSame([['not drawn wide'], []], $drawn(4, ['surface' => 'dirt'])); // the two widest are worse off
        $this->assertSame([[], ['drawn wide']], $drawn(7, ['surface' => 'dirt']));
        $this->assertSame([[], []], $drawn(7, ['surface' => '']));
        $this->assertSame([[], ['drawn wide']], $drawn(6, ['discipline' => 'H']));
        $this->assertSame([['not drawn wide'], []], $drawn(5, ['discipline' => 'H']));
        $this->assertSame([['drawn inside'], []], $drawn(1, ['discipline' => 'H']));
        $this->assertSame([[], []], self::signsOf4([4 => ['barrier' => 1]], race: ['surface' => 'turf'])); // the draw of the others is not known
    }

    public function testAScratchedRunnerDoesNotCount(): void
    {
        $facts = [4 => ['form' => '2323', 'barrier' => 2], 5 => ['form' => '8', 'barrier' => 1]];
        $race  = static fn (array $more, array $chances) => ExoticChances::forRace(['discipline' => 'T', 'surface' => 'turf', 'comment' => 'NINE (9), then FOUR (4)', 'runners' => array_map(
            static fn ($n, $p) => ($facts[$n] ?? ['form' => '7777', 'barrier' => $n]) + ($more[$n] ?? []) + ['number' => $n, 'odds' => 1 / $p, 'scratched' => false], array_keys($chances), $chances)])['roughies'];
        $five  = [3 => .40, 6 => .25, 7 => .15, 4 => .12, 5 => .08];

        $this->assertEquals($race([], $five), $race([9 => ['scratched' => true]], $five + [9 => .50]));
    }
}
