<?php

use App\Libraries\RaceAnalysisService;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Market baseline: RaceAnalysisService::rate() turns the model's adjustments into final chances,
 * picks and the value tip.
 *
 * @internal
 */
final class RaceAnalysisServiceTest extends CIUnitTestCase
{
    private function rate(array $data, array $odds, int $max = 10, float $edge = 0.10, int $minChance = 5): array
    {
        $runners = [];
        foreach ($odds as $n => $o) {
            $runners[] = ['number' => (string) $n, 'name' => "R{$n}", 'odds' => $o];
        }

        $config                        = new \Config\Ai();
        $config->raceAnalysisMaxAdjust = $max;
        $config->valueMinEdge          = $edge;
        $config->valueMinChance        = $minChance;

        $service = (new ReflectionClass(RaceAnalysisService::class))->newInstanceWithoutConstructor();

        return $service->rate($data, $runners, $config);
    }

    private const FIELD = [1 => 1.55, 3 => 4.0, 6 => 6.5, 7 => 8.0, 8 => 10.0, 9 => 20.0];

    public function testAdjustmentIsCappedSoTheModelCannotOverturnAClearFavourite(): void
    {
        // the model loves #6 ($6.50) over the $1.55 favourite: +40 is clamped to +10
        $out = $this->rate(['ratings' => [
            ['number' => 6, 'adjust' => 40, 'confidence' => 'High', 'reason' => 'Big run last start'],
            ['number' => 1, 'adjust' => -5, 'reason' => 'Wide draw'],
        ]], self::FIELD);

        $this->assertSame('market', $out['baseline']);
        $this->assertSame(['1', '6', '3'], array_column($out['picks'], 'number'));
        $this->assertSame(10, $out['picks'][1]['adjust']);
        $this->assertSame(-5, $out['picks'][0]['adjust']);
        $this->assertSame('high', $out['picks'][1]['confidence']);
        $this->assertSame(12, $out['picks'][1]['market_pct']);
        $this->assertEqualsWithDelta(1.0, array_sum($out['chances']), 1e-9);
        $this->assertSame('Not rated by the AI: ranked on the market.', $out['picks'][2]['reason']);
    }

    public function testValueIsTheBestExpectedReturnAboveTheMinimumEdge(): void
    {
        $out = $this->rate(['ratings' => [['number' => 6, 'adjust' => 10, 'reason' => 'Big run last start']]], self::FIELD);

        $this->assertSame('6', $out['value']['number']);
        $this->assertGreaterThanOrEqual(10, $out['value']['edge']);
        $this->assertStringContainsString('Big run last start Rated', $out['value']['reason']);
        $this->assertStringContainsString('$6.5 ', $out['value']['reason']);
    }

    public function testNoAdjustmentMeansMarketOrderAndNoValue(): void
    {
        $out = $this->rate(['ratings' => [['number' => 3, 'adjust' => 0, 'reason' => 'Fair chance']]], self::FIELD);

        $this->assertSame(['1', '3', '6'], array_column($out['picks'], 'number'));
        $this->assertNull($out['value']); // the bookmaker's margin makes every runner a negative return
    }

    public function testBigFieldGetsFourPicks(): void
    {
        $odds = array_combine(range(1, 8), [3.0, 4.0, 5.0, 7.0, 9.0, 12.0, 15.0, 21.0]);
        $out  = $this->rate(['ratings' => [['number' => 1, 'adjust' => 0]]], $odds);

        $this->assertCount(4, $out['picks']);
    }

    public function testWithoutOddsTheModelsOwnChancesAreUsed(): void
    {
        $out = $this->rate(['ratings' => [
            ['number' => 3, 'chance' => '40%', 'reason' => 'Best form'],
            ['number' => 1, 'chance' => 20],
        ]], [1 => null, 3 => 'SP', 6 => null, 7 => null]);

        $this->assertSame('ai', $out['baseline']);
        $this->assertSame(['3', '1', '6'], array_column($out['picks'], 'number'));
        $this->assertSame(40, $out['picks'][0]['chance']);
        $this->assertSame(20, $out['picks'][2]['chance']); // 40% left, shared by #6 and #7
        $this->assertNull($out['picks'][0]['market_pct']);
        $this->assertNull($out['value']);
    }

    public function testNoOddsAddsWarningAndAvoidNeverNamesAPick(): void
    {
        $runners = [];
        foreach ([1 => null, 3 => null, 6 => null, 7 => null] as $n => $o) {
            $runners[] = ['number' => (string) $n, 'name' => "R{$n}", 'odds' => $o];
        }
        $data    = ['ratings' => [['number' => 3, 'chance' => 40], ['number' => 1, 'chance' => 30]],
            'avoid' => [['number' => 3, 'reason' => 'x'], ['number' => 7, 'reason' => 'y']], 'warnings' => ['Wet track']];
        $service = (new ReflectionClass(RaceAnalysisService::class))->newInstanceWithoutConstructor();
        $config  = new \Config\Ai();
        $out     = (new ReflectionMethod($service, 'clean'))->invoke($service, $data, $runners, $service->rate($data, $runners, $config));

        $this->assertSame([RaceAnalysisService::NO_MARKET_WARNING, 'Wet track'], $out['warnings']);
        // #3 is pick 1 so it is dropped; #6 and #7 tie on 15% and #6 takes pick 3, so #7 may stay
        $this->assertSame(['7'], array_column($out['avoid'], 'number'));
    }

    public function testRatingsForUnknownOrScratchedRunnersAreIgnored(): void
    {
        $this->expectException(RuntimeException::class);
        $this->rate(['ratings' => [['number' => 99, 'adjust' => 5]]], self::FIELD);
    }
}
