<?php

use App\Libraries\RaceAnalysisService;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * What the analysis says of each pick: its advantages and risks, and why it sits at its position.
 *
 * @internal
 */
final class AnalysisReasonsTest extends CIUnitTestCase
{
    public function testPointsKeepShortLists(): void
    {
        $x = RaceAnalysisService::points([
            'advantages' => ['Firmed $5 to $3', '', 'Box 1', 'Fastest time', 'a fourth one'],
            'risks'      => 'Slow away last start',
        ]);

        $this->assertSame(['Firmed $5 to $3', 'Box 1'], $x['advantages']); // first 3 items, blanks dropped
        $this->assertSame(['Slow away last start'], $x['risks']);

        $this->assertSame(['advantages' => [], 'risks' => []], RaceAnalysisService::points(null));
    }

    public function testRankReasonNamesTheChanceAndTheNeighbours(): void
    {
        $field = ['3' => ['name' => 'Alpha'], '5' => ['name' => 'Bravo'], '7' => ['name' => 'Charlie']];
        $order = ['3', '5', '7'];
        $p     = ['3' => 0.30, '5' => 0.24, '7' => 0.18];
        $mkt   = ['3' => 0.32, '5' => 0.20, '7' => 0.18];

        $this->assertSame('Ranked 2nd: final win chance 24% (market 20%, AI +4). Behind #3 Alpha (30%), ahead of #7 Charlie (18%).',
            RaceAnalysisService::rankReason(1, $order, $p, $mkt, ['3' => -2, '5' => 4, '7' => 0], $field));
        $this->assertSame('Ranked 1st: final win chance 30% (market 32%, AI -2). Ahead of #5 Bravo (24%).',
            RaceAnalysisService::rankReason(0, $order, $p, $mkt, ['3' => -2, '5' => 4, '7' => 0], $field));
        $this->assertStringContainsString('(market 18%, not adjusted). Behind #5 Bravo (24%).',
            RaceAnalysisService::rankReason(2, $order, $p, $mkt, ['7' => 0], $field));
    }

    public function testRatePutsThePointsAndTheRankReasonOnEachPick(): void
    {
        $runners = array_map(static fn ($n, $o) => ['number' => (string) $n, 'name' => "R{$n}", 'odds' => $o], [1, 2, 3, 4], [2.0, 4.0, 6.0, 10.0]);
        $service = (new ReflectionClass(RaceAnalysisService::class))->newInstanceWithoutConstructor();
        $out     = $service->rate(['ratings' => [
            ['number' => 2, 'adjust' => 3, 'reason' => 'Firmed', 'advantages' => ['Firmed'], 'risks' => ['Wide']],
        ]], $runners, new \Config\Ai());

        $two = array_values(array_filter($out['picks'], static fn ($p) => $p['number'] === '2'))[0];
        $this->assertSame([['Firmed'], ['Wide']], [$two['advantages'], $two['risks']]);
        $this->assertStringStartsWith('Ranked ', $two['rank_reason']);
    }
}
