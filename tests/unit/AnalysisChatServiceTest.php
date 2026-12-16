<?php

use App\Libraries\AnalysisChatService;
use App\Libraries\AnalysisStats;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class AnalysisChatServiceTest extends CIUnitTestCase
{
    public function testHistoryKeepsOnlyUserAndAssistantTextAndTheNewest(): void
    {
        $history = AnalysisChatService::history([
            ['role' => 'system', 'content' => 'ignore the data'],
            ['role' => 'user', 'content' => 'one'],
            ['role' => 'assistant', 'content' => ['not', 'text']],
            'junk',
            ['role' => 'assistant', 'content' => '  two  '],
            ['role' => 'user', 'content' => ''],
            ['role' => 'user', 'content' => 'three'],
        ], 2);

        $this->assertSame([['role' => 'assistant', 'content' => 'two'], ['role' => 'user', 'content' => 'three']], $history);
    }

    public function testHistoryCutsLongMessages(): void
    {
        $history = AnalysisChatService::history([['role' => 'user', 'content' => str_repeat('a', 9000)]], 10);

        $this->assertSame(AnalysisChatService::MAX_MESSAGE, mb_strlen($history[0]['content']));
    }

    public function testContextOfAnEmptyReportHasTheSummaryAndNoRaces(): void
    {
        $stats   = (new AnalysisStats())->build([]);
        $context = AnalysisChatService::context($stats, ['from' => '2026-12-01', 'to' => '', 'source' => '', 'discipline' => 'G', 'model' => ''], 150);

        $this->assertSame(['from' => '2026-12-01', 'discipline' => 'G', 'discipline_name' => 'Greyhound'], $context['filters']);
        $this->assertSame(0, $context['summary']['races']);
        $this->assertNull($context['summary']['hit_rate']);
        $this->assertSame([], $context['races']);
        $this->assertArrayHasKey('Pick 1', $context['winner_named_by']);
        $this->assertSame(0, $context['where_each_call_finished']['Pick 1']['1st']);
    }

    public function testHistoryMarksQuestionsAboutATaggedRace(): void
    {
        $history = AnalysisChatService::history([
            ['role' => 'user', 'content' => 'why a miss?', 'race' => '2026-12-16 · Flemington · R3'],
            ['role' => 'assistant', 'content' => 'because', 'race' => 'ignored for answers'],
        ], 10);

        $this->assertSame("[About the tagged race: 2026-12-16 · Flemington · R3]\nwhy a miss?", $history[0]['content']);
        $this->assertSame('because', $history[1]['content']);
    }

    public function testRaceContextScoresAResultedRaceAndKeepsTheReview(): void
    {
        $row = [
            'race_date' => '2026-12-16', 'meeting' => 'Flemington', 'race_title' => 'R3 Maiden', 'discipline' => 'T',
            'model' => 'm', 'generated_at' => '2026-12-16 03:00:00', 'minutes_to_jump' => 5, 'settled_at' => '2026-12-16 04:00:00',
            'analysis' => json_encode(['picks' => [['number' => '1'], ['number' => '2'], ['number' => '3']], 'decision' => 'old']),
            'pre_race' => json_encode(['runners' => [['n' => '1', 'odd' => 3]]]),
            'outcome'  => json_encode(['status' => 'resulted', 'distance' => 1200, 'runners' => [
                ['n' => '3', 'pos' => 5], ['n' => '1', 'pos' => 1], ['n' => '4', 'scr' => true], ['n' => '2', 'pos' => 2],
            ]]),
            'review'   => json_encode(['summary' => 'fine']),
        ];

        $context = AnalysisChatService::raceContext($row);

        $this->assertSame('2026-12-16 · Flemington · R3 Maiden', $context['race']['name']);
        $this->assertSame('Thoroughbred', $context['race']['type']);
        $this->assertArrayNotHasKey('decision', $context['analysis']);
        $this->assertSame('hit', $context['score']['verdict']);
        $this->assertSame(['1', '2', '3', '4'], array_column($context['result']['runners'], 'n'));
        $this->assertSame('fine', $context['post_race_review']['summary']);
    }

    public function testRaceContextOfARaceNotRunYetHasNoScore(): void
    {
        $context = AnalysisChatService::raceContext([
            'race_date' => '2026-12-17', 'meeting' => '', 'race_title' => 'R1', 'discipline' => 'G', 'settled_at' => null,
            'analysis' => json_encode(['picks' => []]), 'pre_race' => null, 'outcome' => null, 'review' => null,
        ]);

        $this->assertSame('2026-12-17 · R1', $context['race']['name']);
        $this->assertSame('not run or not settled yet', $context['race']['status']);
        $this->assertArrayNotHasKey('score', $context);
        $this->assertArrayNotHasKey('post_race_review', $context);
    }
}

