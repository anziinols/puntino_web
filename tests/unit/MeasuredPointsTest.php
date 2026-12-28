<?php

use App\Libraries\MeasuredPoints;
use CodeIgniter\Test\CIUnitTestCase;

/** Advantages and risks with figures: worked out from the race data, and the check on the AI's own points. */
final class MeasuredPointsTest extends CIUnitTestCase
{
    private function dog(int $n, string $time, string $form, string $prices, string $map = 'Midfield'): array
    {
        return ['number' => $n, 'name' => "Dog {$n}", 'barrier' => $n, 'form' => $form, 'details' => ["Speed map: {$map}", "Price moves: {$prices}", "Best time: {$time}s"]];
    }

    private function dogs(): array
    {
        return ['discipline' => 'G', 'distance' => 425, 'runners' => [
            $this->dog(1, '24.39', '4711213', 'opened $4, now $3 (firmed)', 'Leader'),
            $this->dog(2, '24.44', '5555555', 'opened $5, now $5.1 (steady)'),
            $this->dog(3, '24.60', '78x880', 'opened $10, now $15 (drifted)'),
            $this->dog(4, '24.61', '26', 'opened $8, now $8 (steady)'),
            $this->dog(5, '24.62', '', 'opened $8, now $8 (steady)'),
            $this->dog(6, '24.90', '4343', 'opened $8, now $8 (steady)'),
            ['scratched' => true] + $this->dog(7, '23.00', '1111', 'opened $2, now $2 (steady)', 'Leader'),
        ]];
    }

    public function testMeasuresEachRunnerAgainstTheField(): void
    {
        $m = MeasuredPoints::forField($this->dogs());

        $this->assertSame([
            'time'  => 'Best time 24.39s (62.7 km/h): fastest of 6, 0.05s quicker than the next',
            'form'  => 'Top 3 in 5 of the last 5 starts (3 wins), 3rd last start',
            'price' => 'Price firmed 25%, from $4 to $3',
            'pace'  => 'The only 1 of 6 runners mapped to lead',
            'draw'  => 'Box 1: the innermost of 6 runners',
        ], $m['1']['advantages']);
        $this->assertSame([], $m['1']['risks']);
        $this->assertSame('Top 3 in 0 of the last 5 starts (0 wins), 10th or worse last start', $m['3']['risks']['form']);
        $this->assertSame('Price drifted 50%, from $10 to $15', $m['3']['risks']['price']);
        $this->assertSame('Best time 24.90s (61.4 km/h): 6th of 6, 0.51s slower than the fastest', $m['6']['risks']['time']);
        $this->assertArrayNotHasKey('7', $m); // scratched: its time does not count either
    }

    public function testMeasuresJockeyWeightAndPrizeMoney(): void
    {
        $runners = [];
        foreach ([1 => [12, '54kg', '90,000'], 2 => [4, '58kg', '60,000'], 3 => [5, '59kg', '1,000']] as $n => [$wins, $kg, $prize]) {
            $runners[] = ['number' => $n, 'weight' => $kg, 'details' => ["Prize money: \${$prize}", "Jockey last 50 starts (starts:W-2-3): 50:{$wins}-9-10"]];
        }
        $m = MeasuredPoints::forField(['discipline' => 'T', 'distance' => 1200, 'runners' => $runners]);

        $this->assertSame([
            'jockey' => 'Jockey won 12 of the last 50 rides (24%), field average 14%',
            'weight' => 'Carries 54kg, 3.0kg less than the field average',
            'prize'  => 'Prize money $90,000: highest of 3',
        ], $m['1']['advantages']);
        $this->assertSame('Carries 59kg, 2.0kg more than the field average', $m['3']['risks']['weight']);
    }

    public function testOnlyFiguresFromTheDataCountAsMeasurable(): void
    {
        $data = '{"form":"0x14211","best":"24.39s","prize":"$12,500","odds":7}';
        foreach (['Fastest time 24.39s' => true, 'Won 2 of last 5' => true, 'Earned $12500' => true, 'Drifted in market' => false,
            'Suits G4 and beats #3' => false, 'Fast time 24.10s' => false, 'Won at 1650m' => false, 'Needs luck on Heavy10' => false,
            'Suited by barrier 5' => false, 'Placed 2 of 3 from box 5' => true,
            'Placings of 7,5,4,4 before that' => true, 'Two wins lately (4211)' => true] as $point => $ok) {
            $this->assertSame($ok, MeasuredPoints::isMeasurable($point, $data), $point);
        }
    }

    public function testAppliesToEveryTipWithoutSayingThingsTwice(): void
    {
        $race = $this->dogs();
        $tip  = static fn ($n, $a, $r) => ['number' => (string) $n, 'reason' => 'x', 'advantages' => $a, 'risks' => $r];
        $out  = MeasuredPoints::apply([
            'picks'   => [$tip(1, ['Top-three market standing', 'Clocked 24.39s here', 'Fast time 24.39'], ['May tire'])],
            'value'   => null,
            'roughie' => $tip(3, [], ['Wide']),
        ], MeasuredPoints::forField($race), (string) json_encode($race));

        // Both AI times are the measured best time: said once, with its speed and rank
        $this->assertSame(['Best time 24.39s (62.7 km/h): fastest of 6, 0.05s quicker than the next', 'Top 3 in 5 of the last 5 starts (3 wins), 3rd last start', 'Price firmed 25%, from $4 to $3'], $out['picks'][0]['advantages']);
        $this->assertSame([[], 'x'], [$out['picks'][0]['risks'], $out['picks'][0]['reason']]);
        $this->assertNull($out['value']);

        // The jockey's wins are not the runner's form, so both are said
        $jockey = MeasuredPoints::apply(['picks' => [$tip(1, ['Jockey won 2 of 5'], [])]], MeasuredPoints::forField($race), '');
        $this->assertSame(['Jockey won 2 of 5', 'Best time 24.39s (62.7 km/h): fastest of 6, 0.05s quicker than the next',
            'Top 3 in 5 of the last 5 starts (3 wins), 3rd last start'], $jockey['picks'][0]['advantages']);
        $this->assertCount(2, $out['roughie']['risks']);
        $this->assertTrue($out['measured']);
    }

    public function testTheRaceIsPutBackAsTheAnalysisSawIt(): void
    {
        $line = static fn (string $s): array => ['Speed map: Leader', "Price moves: {$s}", 'Gear: Tongue tie'];
        $race = ['runners' => [
            ['number' => 1, 'odds' => 13, 'scratched' => true, 'details' => $line('opened $10, now $13 (drifted), market mover')],
            ['number' => 2, 'odds' => 11, 'scratched' => false, 'details' => $line('opened $8.50, now $11 (drifted)')],
            ['number' => 3, 'odds' => 9, 'scratched' => false, 'details' => $line('opened $5, now $9 (drifted)')],
        ]];
        $before = MeasuredPoints::beforeRace($race, ['runners' => [['n' => '1', 'odd' => 9], ['n' => '2', 'odd' => 6.5, 'scr' => 1], ['n' => '3']]])['runners'];

        $this->assertSame([9, 6.5, null], array_column($before, 'odds')); // #3 had no price then
        $this->assertSame([false, true, false], array_column($before, 'scratched'));
        $this->assertSame($line('opened $10, now $9 (steady)'), $before[0]['details']);
        $this->assertSame($line('opened $8.5, now $6.5 (firmed)'), $before[1]['details']);
        $this->assertSame(['Speed map: Leader', 'Gear: Tongue tie'], $before[2]['details']);
    }
}
