<?php

use App\Libraries\AnalysisStats;
use App\Libraries\ChatTools;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class ChatToolsTest extends CIUnitTestCase
{
    public function testToolsAreRacingDataOnly(): void
    {
        $names = array_map(static fn ($t) => $t['function']['name'], ChatTools::definitions());

        $this->assertSame(['search_saved_analyses', 'get_saved_analysis', 'get_performance_stats', 'list_meetings', 'get_race_card', 'get_winner_profiles', 'get_guidelines'], $names);
        foreach ($names as $name) {
            $this->assertDoesNotMatchRegularExpression('/user|audit|setting|key/i', $name);
        }
        // the definitions must encode as a JSON schema object, even with no parameters
        $this->assertStringContainsString('"properties":{}', json_encode(ChatTools::definitions()[6]));
    }

    public function testUnknownToolsAndBadIdsComeBackAsErrorsForTheModel(): void
    {
        $tools = new ChatTools('01AAAAAAAAAAAAAAAAAAAAAAAA');

        $this->assertSame(['error' => 'Unknown tool drop_tables.'], json_decode($tools->run('drop_tables', '{}'), true));
        $this->assertArrayHasKey('error', json_decode($tools->run('get_saved_analysis', '{"id":"1 OR 1=1"}'), true));
        $this->assertArrayHasKey('error', json_decode($tools->run('get_race_card', '{"race_id":"../etc"}'), true));
        $this->assertArrayHasKey('error', json_decode($tools->run('list_meetings', 'not json'), true));
    }

    public function testSummaryScoresAResultedAnalysis(): void
    {
        $item = ChatTools::summary([
            'id' => 'X', 'race_date' => '2026-12-16', 'meeting' => 'Taree', 'race_title' => 'R5', 'discipline' => 'T', 'model' => 'm',
            'settled_at' => '2026-12-16 05:00:00', 'reviewed_at' => null,
            'analysis' => json_encode(['picks' => [['number' => '1', 'name' => 'A'], ['number' => '2'], ['number' => '3']]]),
            'outcome'  => json_encode(['status' => 'resulted', 'runners' => [
                ['n' => '1', 'nm' => 'A', 'pos' => 4], ['n' => '2', 'pos' => 1, 'nm' => 'B', 'odd' => 3.5], ['n' => '3', 'pos' => 3],
            ]]),
        ]);

        $this->assertSame('2026-12-16 · Taree · R5', $item['race']);
        $this->assertSame('resulted', $item['status']);
        $this->assertSame('hit', $item['result']);
        $this->assertSame('2/3 picks in the top 3', $item['score']);
        $this->assertSame('#2 B @3.5', $item['winner']);
        $this->assertSame('#1 A', $item['pick1']);
    }

    public function testStatsContextOfAnEmptyReport(): void
    {
        $context = ChatTools::statsContext((new AnalysisStats())->build([]), ['from' => '2026-12-01', 'to' => '', 'discipline' => 'G']);

        $this->assertSame(['from' => '2026-12-01', 'discipline' => 'G'], $context['filters']);
        $this->assertSame(0, $context['summary']['races']);
        $this->assertNull($context['summary']['hit_rate']);
        $this->assertArrayNotHasKey('races', $context);
        $this->assertSame(0, $context['where_each_call_finished']['Pick 1']['1st']);
    }
}
