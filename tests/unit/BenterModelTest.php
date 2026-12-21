<?php

use App\Libraries\BenterModel;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class BenterModelTest extends CIUnitTestCase
{
    /** The worked example in dev_guide/Benter-Model.md. */
    public function testMatchesTheGuidesWorkedExample(): void
    {
        $f = BenterModel::softmax([1.2, 0.8, 0.4, 0.1]);
        foreach ([0.408, 0.273, 0.183, 0.136] as $i => $want) {
            $this->assertEqualsWithDelta($want, $f[$i], 0.001);
        }
        $c = BenterModel::combine($f, [0.5, 0.25, 0.15, 0.1], 0.4, 0.7);
        foreach ([0.489, 0.257, 0.152, 0.102] as $i => $want) {
            $this->assertEqualsWithDelta($want, $c[$i], 0.002);
        }
        $this->assertEqualsWithDelta(0.173, BenterModel::ev(0.102, 11.5), 0.0001);
        $this->assertEqualsWithDelta(0.01648, BenterModel::kelly(0.102, 11.5), 0.0001);
        $this->assertSame(0.0, BenterModel::kelly(0.082, 11.5)); // no edge, no stake
    }

    public function testFitRecoversTheWeightsThatMadeTheRaces(): void
    {
        mt_srand(7);
        $u     = static fn () => mt_rand() / mt_getrandmax();
        $races = [];
        for ($r = 0; $r < 3000; $r++) {
            $x = array_map(static fn () => [2 * $u() - 1, 2 * $u() - 1], range(1, 7));
            $races[] = ['x' => $x, 'y' => self::draw(BenterModel::softmax(array_map(static fn ($v) => 1.0 * $v[0] - 0.5 * $v[1], $x)), $u())];
        }
        $w = BenterModel::fit($races, 1e-6);
        $this->assertEqualsWithDelta(1.0, $w[0], 0.12);
        $this->assertEqualsWithDelta(-0.5, $w[1], 0.12);
    }

    public function testFindsAnEdgeOnlyWhenTheMarketMissesSomething(): void
    {
        // Form decides these races. A market blind to it is beaten; a market that knows it all is not.
        $blind = BenterModel::train(self::races(1200, false), 'T');
        $this->assertSame(['all' => 1200, 'train' => 600, 'blend' => 300, 'holdout' => 300], $blind['races']);
        $this->assertTrue($blind['holdout']['proven']);
        $this->assertGreaterThan(0.5, $blind['alpha']);
        $this->assertGreaterThan(0, $blind['weights']['prize']);
        $this->assertGreaterThan(0, $blind['holdout']['roi']);

        $sharp = BenterModel::train(self::races(1200, true), 'T');
        $this->assertFalse($sharp['holdout']['proven']);
        $this->assertGreaterThan($sharp['alpha'], $sharp['beta']);

        $p = BenterModel::predict($blind, json_decode(self::races(1, false)[0]['runners'], true));
        $this->assertEqualsWithDelta(1.0, array_sum(array_column($p, 'combined')), 1e-9);
        $this->assertGreaterThanOrEqual($p[1]['combined'], $p[0]['combined']);

        // A starter without a price: only the fundamental chances
        $p = BenterModel::predict($blind, [['n' => '1', 'odds' => 2.0], ['n' => '2']]);
        $this->assertNull($p[0]['combined']);
        $this->assertEqualsWithDelta(1.0, array_sum(array_column($p, 'fundamental')), 1e-9);
    }

    public function testTooFewRacesAreRefused(): void
    {
        $this->expectException(RuntimeException::class);
        BenterModel::train(self::races(50, true), 'T');
    }

    public function testReadsEachWayTheFeedGivesMargins(): void
    {
        $race = static fn (array $margins) => array_map(static fn ($m, $i) => ['pos' => $i + 1, 'mar' => $m], $margins, array_keys($margins));

        $this->assertSame([0.0, 0.5, 0.63, 2.88], BenterModel::behind($race([0.5, 0.5, 0.63, 2.88]), 'AUS'));      // behind the winner
        $this->assertEqualsWithDelta([0.0, 5.26, 5.31, 5.77], BenterModel::behind($race([0, 5.26, 0.05, 0.46]), 'UK'), 1e-9); // gaps
        $this->assertEqualsWithDelta([0.0, 0.5, 1.5], BenterModel::behind($race([0, 0.5, 1.0]), 'IRE'), 1e-9);     // gaps that happen to grow
        $this->assertSame([null, null, null], BenterModel::behind($race([0, 0, 0]), 'TUR'));                       // not recorded
        $this->assertSame([0.0, 1.5, 2.5, null], BenterModel::behind($race([0, 1.5, 2.5, 0]), 'CHI'));             // only the first few
        $this->assertNull(BenterModel::behind([['pos' => 1, 'mar' => 0.0], ['pos' => 2, 'mar' => 3.0], []], 'AUS')[2]); // did not finish
    }

    public function testTrainerRecordsUseEarlierDaysOnly(): void
    {
        // Trainer "Ace" wins every race: known the next day, not on the day itself
        $rows = [];
        for ($i = 0; $i < 450; $i++) {
            $run = [];
            for ($n = 1; $n <= 5; $n++) {
                $run[] = ['n' => (string) $n, 'pos' => $n === 1 ? 1 : 2, 'odds' => 4.5, 'train' => $n === 1 ? 'Ace' : "T{$n}"];
            }
            $rows[] = ['race_date' => '2026-12-14', 'runners' => json_encode($run)];
        }
        $sameDay = BenterModel::train($rows, 'G');
        $this->assertEqualsWithDelta(0.0, $sameDay['weights']['trainer'], 1e-6); // no earlier day to learn from
        $this->assertSame(450, $sameDay['history']['trainer']['ace'][1]);        // but kept for predicting

        foreach ($rows as $i => &$row) {
            $row['race_date'] = $i < 200 ? '2026-12-13' : '2026-12-14';
        }
        unset($row);
        $model = BenterModel::train($rows, 'G');
        $this->assertGreaterThan(0, $model['weights']['trainer']);
        $p = BenterModel::predict($model, [['n' => '1', 'train' => 'T2'], ['n' => '2', 'train' => 'ACE']]);
        $this->assertSame('2', $p[0]['n']);
    }

    private static function draw(array $p, float $u): array
    {
        $y = array_fill(0, count($p), 0.0);
        foreach ($p as $i => $v) {
            if (($u -= $v) <= 0) {
                $y[$i] = 1.0;

                return $y;
            }
        }
        $y[count($p) - 1] = 1.0;

        return $y;
    }

    /** Races decided by a score prize money shows; the prices know it exactly and prize money only roughly ($sharp), or the prices are the same for everyone. */
    private static function races(int $count, bool $sharp): array
    {
        mt_srand(11);
        $rows = [];
        for ($r = 0; $r < $count; $r++) {
            $s   = array_map(static fn () => 2.5 * mt_rand() / mt_getrandmax(), range(1, 8));
            $p   = BenterModel::softmax($s);
            $y   = self::draw($p, mt_rand() / mt_getrandmax());
            $run = [];
            foreach ($s as $i => $v) {
                $run[] = ['n' => (string) ($i + 1), 'pos' => $y[$i] > 0 ? 1 : 2, 'prize' => exp(8 + $v + ($sharp ? 2 * mt_rand() / mt_getrandmax() : 0)), 'odds' => $sharp ? 1 / (1.1 * $p[$i]) + 0.01 : 7.2,
                    'form' => ['last' => mt_rand(1, 8), 'wins5' => mt_rand(0, 2), 'places5' => 2, 'starts' => 5]];
            }
            $rows[] = ['race_date' => '2026-12-14', 'runners' => json_encode($run)];
        }

        return $rows;
    }
}
