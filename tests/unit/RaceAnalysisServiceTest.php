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

    public function testRaceWithoutOddsUsesTheModelsOwnChances(): void
    {
        // 1 of 4 runners priced: under the 75% a market needs, so its price makes no value tip either
        $out = $this->rate(['ratings' => [
            ['number' => 3, 'chance' => '40%', 'reason' => 'Best form'],
            ['number' => 1, 'chance' => 10],
        ]], [1 => null, 3 => 21.0, 6 => 0, 7 => 'SP']);

        $this->assertSame('ai', $out['baseline']);
        $this->assertTrue(RaceAnalysisService::madeWithoutOdds($out));
        $this->assertSame(['3', '1', '6'], array_column($out['picks'], 'number')); // unrated runners never outrank a rated one
        $this->assertNull($out['picks'][0]['market_pct']);
        $this->assertNull($out['picks'][0]['adjust']);
        $this->assertStringContainsString('no odds', $out['picks'][0]['rank_reason']);
        $this->assertNull($out['value']);
        $this->assertEqualsWithDelta(1.0, array_sum($out['chances']), 1e-9);
    }

    public function testRaceWithoutOddsNeedsChances(): void
    {
        $this->expectException(RuntimeException::class);
        $this->rate(['ratings' => [['number' => 3, 'adjust' => 5]]], [1 => null, 3 => null, 6 => null]);
    }

    public function testLeavingTheOddsOutHidesEveryPrice(): void
    {
        $race = ['discipline' => 'G', 'title' => 'R1', 'runners' => []];
        foreach (self::FIELD as $n => $o) {
            $race['runners'][] = ['number' => $n, 'name' => "R{$n}", 'odds' => $o,
                'details' => ['Speed map: Leader', 'Price moves: opened $26, now $11 (firmed), market mover', 'Best time: 24.39s']];
        }

        $out  = RaceAnalysisService::withoutOdds($race);
        $json = json_encode((new RaceAnalysisService())->raceContext($out));

        $this->assertSame([0], array_values(array_unique(array_column($out['runners'], 'odds'))));
        $this->assertNull(\App\Libraries\MarketOdds::chances($out['runners']));
        $this->assertSame(['Speed map: Leader', 'Best time: 24.39s'], $out['runners'][0]['details']);
        $this->assertStringNotContainsString('market_pct', $json);
        $this->assertStringNotContainsString('$', $json);
    }

    public function testWinnerProfileUsesTheWithheldPrice(): void
    {
        $race = ['discipline' => 'G', 'runners' => [['number' => 1, 'name' => 'A', 'odds' => 9.0], ['number' => 2, 'name' => 'B', 'odds' => 1.5]]];
        $pre  = ['runners' => [['n' => '1', 'held' => 2.0], ['n' => '2', 'held' => 4.0]]];

        $this->assertContains('favourite', \App\Libraries\RaceProfiler::runners($race, $pre)['1']['traits']);
    }

    public function testStatsKeepAnalysesWithoutOddsApart(): void
    {
        $row = static fn (string $id, string $baseline) => [
            'id' => $id, 'source' => 'ladbrokes', 'race_date' => '2026-12-24', 'race_title' => 'R1', 'meeting' => 'M', 'discipline' => 'G', 'model' => 'm',
            'analysis' => json_encode(['baseline' => $baseline, 'picks' => [['number' => '1', 'name' => 'A'], ['number' => '2', 'name' => 'B'], ['number' => '3', 'name' => 'C']]]),
            'pre_race' => null,
            'outcome'  => json_encode(['status' => 'resulted', 'runners' => [['n' => '1', 'pos' => 1, 'odd' => 2.0], ['n' => '2', 'pos' => 2, 'odd' => 3.0], ['n' => '3', 'pos' => 3, 'odd' => 4.0]]]),
        ];
        $stats = (new \App\Libraries\AnalysisStats())->build([$row('A', 'market'), $row('B', 'ai')]);

        $this->assertSame(1, $stats['byOdds']['with']['races']);
        $this->assertSame(1, $stats['byOdds']['none']['hits']);
        $this->assertSame(1, $stats['market']['races']); // only the one that had odds
        $this->assertSame([false, true], array_column($stats['recent'], 'noOdds'));
    }

    public function testAvoidNeverNamesAPick(): void
    {
        $runners = [];
        foreach (self::FIELD as $n => $o) {
            $runners[] = ['number' => (string) $n, 'name' => "R{$n}", 'odds' => $o];
        }
        $data    = ['ratings' => [['number' => 1, 'adjust' => 0]],
            'avoid' => [['number' => 3, 'reason' => 'x'], ['number' => 9, 'reason' => 'y']], 'warnings' => ['Wet track']];
        $service = (new ReflectionClass(RaceAnalysisService::class))->newInstanceWithoutConstructor();
        $out     = (new ReflectionMethod($service, 'clean'))->invoke($service, $data, $runners, $service->rate($data, $runners, new \Config\Ai()));

        $this->assertSame(['Wet track'], $out['warnings']);
        $this->assertSame(['9'], array_column($out['avoid'], 'number')); // #3 is pick 2: dropped
    }

    public function testRatingsForUnknownOrScratchedRunnersAreIgnored(): void
    {
        $this->expectException(RuntimeException::class);
        $this->rate(['ratings' => [['number' => 99, 'adjust' => 5]]], self::FIELD);
    }
}
