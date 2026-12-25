<?php

use App\Libraries\AiFeatureService;
use App\Libraries\AnalysisStats;
use App\Libraries\OpenRouterService;
use App\Libraries\RaceMergerService;
use App\Libraries\RacingFeeds;
use App\Models\RaceAnalysisModel;
use CodeIgniter\Test\CIUnitTestCase;

/** @internal */
final class RaceMergerServiceTest extends CIUnitTestCase
{
    /** A saved analysis with these win chances (runner number => %). */
    private static function saved(string $variant, array $chances): array
    {
        $baseline = ['odds' => 'market', 'no_odds' => 'ai'][$variant];
        $runners  = [];
        foreach ($chances as $n => $p) {
            $runners[] = ['n' => (string) $n, 'nm' => "R{$n}", 'odd' => $variant === 'odds' ? 4.0 : null, 'prob' => $p / 100];
        }

        return ['id' => $variant, 'variant' => $variant, 'race_date' => '2026-12-26', 'generated_at' => '2026-12-26 01:00:00', 'minutes_to_jump' => 5,
            'analysis' => json_encode(['baseline' => $baseline, 'summary' => "sum {$variant}", 'picks' => [['number' => (string) array_key_first($chances), 'name' => 'R']]]),
            'pre_race' => json_encode(['baseline' => $baseline, 'runners' => $runners])];
    }

    private static function race(array $extra = []): array
    {
        return $extra + ['title' => 'R1', 'meeting' => 'M', 'discipline' => 'G', 'start' => date('c', time() + 600), 'info' => [], 'resulted' => false,
            'runners' => array_map(static fn ($n) => ['number' => $n, 'name' => "R{$n}", 'odds' => 4.0, 'form' => '1234', 'scratched' => false], [1, 2, 3, 4])];
    }

    private function service(array $saved, array $race, ?array &$sent = null, ?array &$stored = null): RaceMergerService
    {
        $analyses = $this->createStub(RaceAnalysisModel::class);
        $analyses->method('allFor')->willReturn($saved);
        $analyses->method('saveFor')->willReturnCallback(static function (...$a) use (&$stored) { $stored = $a; });
        $feeds = $this->createStub(RacingFeeds::class);
        $feeds->method('ladbrokesRace')->willReturn(['race' => $race]);
        $features = $this->createStub(AiFeatureService::class);
        $features->method('settings')->willReturn(['enabled' => true, 'prompt' => 'P']);
        $features->method('contextParts')->willReturn([]);
        $ai = $this->createStub(OpenRouterService::class);
        $ai->method('chatJson')->willReturnCallback(static function (string $feature, array $messages) use (&$sent) {
            $sent = [$feature, json_encode($messages)];

            return ['model' => 'm', 'usage' => ['total_tokens' => 9], 'content' => '', 'reasoning' => '', 'finish' => 'stop', 'data' => ['summary' => 's', 'ratings' => [
                ['number' => 2, 'adjust' => 5, 'confidence' => 'medium', 'reason' => 'better'], ['number' => 1, 'adjust' => 0, 'confidence' => 'low', 'reason' => 'fair']]]];
        });

        return new RaceMergerService($ai, $features, $feeds, $analyses);
    }

    public function testStartsOnTheAverageOfTheTwoAndIsSavedAsAMerger(): void
    {
        $saved = ['odds' => self::saved('odds', [1 => 40, 2 => 30, 3 => 20, 4 => 10]), 'no_odds' => self::saved('no_odds', [1 => 20, 2 => 30, 3 => 40, 4 => 10])];
        $out   = $this->service($saved, self::race(), $sent, $stored)->merge('U', 'ladbrokes', 'race-1');

        $this->assertSame('race_merger', $sent[0]);
        $this->assertStringContainsString('sum odds', $sent[1]);
        $this->assertStringContainsString('sum no_odds', $sent[1]);
        $this->assertSame('merger', RaceAnalysisModel::variantOf($out['analysis']));
        $this->assertSame($out, $stored[4]);

        $top = $out['analysis']['picks'][0]; // average 30, +5, out of 105
        $this->assertSame(['2', 33, 5, ['odds' => 30, 'no_odds' => 30]], [$top['number'], $top['chance'], $top['adjust'], $top['sources']]);
        $this->assertSame(['odds' => 40, 'no_odds' => 20], $out['analysis']['picks'][1]['sources']);
        $this->assertStringContainsString('average of the two analyses', $top['rank_reason']);
        $this->assertSame('#1 R', $out['analysis']['merged']['odds']['pick1']);
    }

    public function testNeedsBothAnalyses(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('without odds');
        $this->service(['odds' => self::saved('odds', [1 => 60, 2 => 40])], self::race())->merge('U', 'ladbrokes', 'race-1');
    }

    public function testAMergerOfARaceThatHasRunNeverSeesTheResult(): void
    {
        $race = self::race(['resulted' => true, 'status' => 'Final', 'dividends' => ['win' => 777]]);
        foreach ($race['runners'] as $i => &$r) {
            $r = ['odds' => 55.5, 'position' => $i + 1, 'note' => 'won by a street'] + $r;
        }
        unset($r);
        $race['runners'][3]['scratched'] = true;
        $saved = ['odds' => self::saved('odds', [1 => 40, 2 => 30, 3 => 20, 4 => 10]), 'no_odds' => self::saved('no_odds', [1 => 20, 2 => 30, 3 => 40, 4 => 10])];
        $out   = $this->service($saved, $race, $sent)->merge('U', 'ladbrokes', 'race-1');

        foreach (['55.5', '777', 'street', 'position'] as $leak) {
            $this->assertStringNotContainsString($leak, $sent[1]);
        }
        $this->assertNotContains('4', array_column($out['analysis']['picks'], 'number')); // did not start
    }

    public function testAverageKeepsARunnerOnlyOneOfThemHad(): void
    {
        $p = RaceMergerService::average(['1' => 0.6, '2' => 0.4], ['1' => 0.5, '2' => 0.3, '3' => 0.2]);

        $this->assertEqualsWithDelta(1.0, array_sum($p), 1e-9);
        $this->assertEqualsWithDelta(0.2 / 1.1, $p['3'], 1e-9);
    }

    public function testStatsCompareTheThreeOnTheSameRacesOnly(): void
    {
        $row = static fn (string $race, string $variant, string $pick1) => [
            'id' => $race . $variant, 'race_id' => $race, 'variant' => $variant, 'source' => 'ladbrokes', 'race_date' => '2026-12-26', 'race_title' => $race, 'meeting' => 'M',
            'discipline' => 'G', 'model' => 'm', 'pre_race' => null,
            'analysis' => json_encode(['baseline' => ['odds' => 'market', 'no_odds' => 'ai', 'merger' => 'merger'][$variant],
                'picks' => [['number' => $pick1, 'name' => 'A'], ['number' => '4', 'name' => 'B'], ['number' => '5', 'name' => 'C']]]),
            'outcome' => json_encode(['status' => 'resulted', 'runners' => [['n' => '1', 'pos' => 1, 'odd' => 2.0], ['n' => '2', 'pos' => 2, 'odd' => 3.0],
                ['n' => '3', 'pos' => 3, 'odd' => 4.0], ['n' => '4', 'pos' => 4, 'odd' => 5.0], ['n' => '5', 'pos' => 5, 'odd' => 6.0]]]),
        ];
        $stats = new AnalysisStats();
        $rows  = [$row('A', 'odds', '1'), $row('A', 'no_odds', '2'), $row('B', 'odds', '1')];

        $pair = $stats->compare($rows, $stats->build($rows)['recent']);
        $this->assertSame([['odds', 'no_odds'], 1], [$pair['variants'], $pair['races']]);

        $rows[] = $row('A', 'merger', '1');
        $all    = $stats->build($rows);
        $trio   = $stats->compare($rows, $all['recent']);
        $this->assertSame(['odds', 'no_odds', 'merger'], array_keys($trio['groups']));
        $this->assertSame([1, 0, 1], array_column($trio['groups'], 'hits')); // race B is in none of them
        $this->assertSame(['odds' => 0, 'no_odds' => 0, 'merger' => 0], $trio['alone']);
        $this->assertFalse($trio['lead']['clear']);
        $this->assertCount(1, $trio['list']);
        $this->assertSame(2, $all['market']['races']); // the merger does not count its race again
        $this->assertSame(0, $stats->compare([], [])['races']);
    }
}
