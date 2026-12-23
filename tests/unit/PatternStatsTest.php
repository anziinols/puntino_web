<?php

use App\Libraries\MeasuredPoints;
use App\Libraries\PatternStats;
use App\Libraries\RaceReviewService;
use CodeIgniter\Test\CIUnitTestCase;

/** Counting measured points against the odds, the timing check, and the review's pre-jump comparison. */
final class PatternStatsTest extends CIUnitTestCase
{
    /** Four runners at $4 (25% each); runner 1 has a good time, and wins or not. */
    private function row(int $i, bool $wins, array $extra = []): array
    {
        $pre = ['runners' => array_map(static fn ($n) => ['n' => (string) $n, 'odd' => 4.0], [1, 2, 3, 4])];
        $pre = MeasuredPoints::addTopics($pre, ['1' => ['advantages' => ['time' => 'x'], 'risks' => []], '4' => ['advantages' => [], 'risks' => ['form' => 'y']]]);
        $win = $wins ? 1 : 2;

        return $extra + [
            'race_id' => "r{$i}", 'race_date' => sprintf('2026-12-%02d', 1 + $i % 28), 'discipline' => 'G', 'minutes_to_jump' => 3,
            'analysis' => '{"picks":[{"number":"1"},{"number":"3"}]}', 'pre_race' => json_encode($pre),
            'outcome' => json_encode(['status' => 'resulted', 'runners' => array_map(static fn ($n) => ['n' => (string) $n] + ($n === $win ? ['pos' => 1] : []), [1, 2, 3, 4])]),
        ];
    }

    public function testCountsWinsAgainstTheOddsAndProvesOnlyAClearPattern(): void
    {
        $rows = [];
        for ($i = 0; $i < 120; $i++) {
            $rows[] = $this->row($i, $i % 2 === 0);
        }
        $s    = PatternStats::build([...$rows, $rows[0], $this->row(500, true, ['pre_race' => '{"runners":[{"n":"1","odd":4},{"n":"2","odd":4},{"n":"3","odd":4},{"n":"4","odd":4}]}'])]);
        $time = array_values(array_filter($s['patterns'], static fn ($p) => $p['type'] === 'G' && $p['topic'] === 'time'))[0];

        $this->assertSame([120, 1], [$s['races'], $s['unmeasured']]); // the same race twice counts once
        $this->assertSame([120, 60, 25.0, 'proven'], [$time['runners'], $time['wins'], $time['expectedRate'], $time['verdict']]);
        $this->assertSame('- Among the fastest best times ("measured" advantage): 120 runners won 50%, the odds expected 25%.', explode("\n", PatternStats::describe($s['patterns'], 'G'))[0]);
        $this->assertSame('', PatternStats::describe($s['patterns'], 'T'));
    }

    public function testLuckIsNotProven(): void
    {
        $this->assertSame('few', PatternStats::verdict(99, 5.0, [4.0, 4.0]));
        $this->assertSame('none', PatternStats::verdict(500, 2.5, [4.0, 4.0]));  // some of 40 patterns get this far by luck
        $this->assertSame('none', PatternStats::verdict(500, 3.5, [9.0, -1.0])); // only in the earlier races
        $this->assertSame('proven', PatternStats::verdict(500, -3.5, [-4.0, -4.0]));
    }

    public function testTimingComparesWithTheChanceOfTheSamePicks(): void
    {
        $rows = [];
        for ($i = 0; $i < 80; $i++) {
            $rows[] = $this->row($i, $i < 40 || $i % 4 === 0, ['minutes_to_jump' => $i < 40 ? 2 : 10]);
        }
        $rows[] = $this->row(90, true, ['minutes_to_jump' => -4]); // after the start: left out
        // Analysed 10 minutes before: the prices then had the winner (1) in the top 2, the final ones did not
        $late = $this->row(95, true, ['minutes_to_jump' => 10, 'race_date' => '2026-11-01']);
        $late['pre_race'] = '{"runners":[{"n":"1","odd":2},{"n":"2","odd":3},{"n":"3","odd":9},{"n":"4","odd":9}]}';
        $late['outcome']  = '{"status":"resulted","runners":[{"n":"1","odd":9,"pos":1},{"n":"2","odd":3},{"n":"3","odd":2},{"n":"4","odd":8}]}';
        $this->assertSame(['races' => 1, 'then' => 1, 'final' => 0], PatternStats::build([$late])['sameRaces']);

        $s = PatternStats::build($rows);

        $this->assertSame(['type' => '', 'label' => '0-5 min', 'races' => 40, 'hits' => 40, 'rate' => 100.0, 'expectedRate' => 50.0], $s['timing'][0]);
        $this->assertSame([75.0, 75.0, true], [$s['timingTest']['raw'], $s['timingTest']['diff'], $s['timingTest']['clear']]);
    }

    public function testRacesWithoutAWinnerOrPricesAreLeftOut(): void
    {
        $this->assertSame(0, PatternStats::build([$this->row(1, true, ['outcome' => '{"status":"abandoned"}']), $this->row(2, true, ['pre_race' => null])])['races']);
    }

    public function testReviewPutsThePicksBesideTheWinnerBeforeTheJump(): void
    {
        $runners = [];
        foreach ([1 => ['24.30', 2.0], 2 => ['24.50', 4.0], 3 => ['24.60', 5.0], 4 => ['24.90', 9.0]] as $n => [$time, $odds]) {
            $runners[] = ['number' => $n, 'name' => "Dog {$n}", 'odds' => $odds, 'details' => ["Best time: {$time}s"]];
        }
        $analysis = ['picks' => [['number' => '1', 'chance' => 45], ['number' => '2', 'chance' => 20], ['number' => '3']]];
        $out      = RaceReviewService::preJump(['discipline' => 'G', 'distance' => 425, 'runners' => $runners], $analysis,
            ['finish' => [['position' => 1, 'number' => '4'], ['position' => 2, 'number' => '1']]], '3');

        $this->assertSame(3, $out['minutes_to_jump']);
        $this->assertSame(['pick 1', 'pick 2', 'winner'], array_column($out['runners'], 'role'));
        $this->assertSame([2, 2.0, 45], [$out['runners'][0]['finished'], $out['runners'][0]['odds'], $out['runners'][0]['ai_pct']]);
        $this->assertStringContainsString('fastest of 4', $out['runners'][0]['advantages'][0]);
        $this->assertStringContainsString('slower than the fastest', $out['runners'][2]['risks'][0]);
    }

    public function testReviewKeepsOnlyKnownCauses(): void
    {
        $service = (new ReflectionClass(RaceReviewService::class))->newInstanceWithoutConstructor();
        $clean   = static fn ($reason) => $service->clean(['summary' => 'x', 'result_reason' => $reason], [])['result_reason'];

        $this->assertSame(['cause' => 'luck', 'text' => 'Why'], $clean(['cause' => 'Luck', 'text' => 'Why']));
        $this->assertSame(['cause' => '', 'text' => ''], $clean('odd reply'));
    }
}
