<?php

use App\Libraries\AiFeatureService;
use App\Libraries\OpenRouterService;
use App\Libraries\ReviewAnalysisService;
use App\Libraries\ReviewInsightsService;
use App\Models\AiGuidelineModel;
use App\Models\AiReviewReportModel;
use App\Models\RaceAnalysisModel;
use CodeIgniter\Test\CIUnitTestCase;

/** @internal */
final class ReviewAnalysisServiceTest extends CIUnitTestCase
{
    /** @return array{0: ReviewAnalysisService, 1: object} the service and what it sent and saved */
    private function service(?array $answer, bool $enabled = true): array
    {
        $seen = (object) ['feature' => '', 'sent' => '', 'saved' => null];
        $ai   = $this->createStub(OpenRouterService::class);
        $ai->method('chatJson')->willReturnCallback(static function ($feature, $messages) use ($answer, $seen) {
            [$seen->feature, $seen->sent] = [$feature, json_encode($messages, JSON_UNESCAPED_UNICODE)];

            return ['data' => $answer, 'content' => '', 'finish' => 'stop', 'reasoning' => '', 'model' => 'fake', 'usage' => ['total_tokens' => 9]];
        });
        $features = $this->createStub(AiFeatureService::class);
        $features->method('settings')->willReturn(['enabled' => $enabled, 'prompt' => 'P', 'context' => '']);
        $features->method('contextParts')->willReturn([]);
        $reports = $this->createStub(AiReviewReportModel::class);
        $reports->method('latest')->willReturnCallback(static fn () => $seen->saved);
        $reports->method('insert')->willReturnCallback(static function ($row) use ($seen) {
            $seen->saved = $row;

            return true;
        });

        // The guidelines may be read, never written
        $guidelines = $this->createMock(AiGuidelineModel::class);
        $guidelines->method('current')->willReturn(['id' => 'V1', 'guidelines' => json_encode([['text' => 'Current rule', 'applies_to' => 'T']]), 'report' => null]);
        $guidelines->expects($this->never())->method('insert');
        $guidelines->expects($this->never())->method('update');
        $analyses = $this->createStub(RaceAnalysisModel::class);
        $analyses->method('reviewed')->willReturn([['race_title' => 'R1 Test', 'race_date' => '2026-12-17', 'discipline' => 'T', 'reviewed_at' => '2026-12-17 01:00:00',
            'guideline_id' => 'V1', 'pre_race' => null, 'analysis' => json_encode(['picks' => [['number' => '1', 'name' => 'A']]]),
            'review' => json_encode(['verdict' => 'miss', 'winner' => ['number' => '2', 'name' => 'B'], 'positions' => ['1' => 4]])]]);

        return [new ReviewAnalysisService($ai, $features, $reports, new ReviewInsightsService($ai, $features, $guidelines, $analyses)), $seen];
    }

    public function testReportsAndSuggestsWithoutTouchingTheGuidelines(): void
    {
        [$service, $seen] = $this->service(['analysis_assessment' => 'Fine', 'market_assessment' => 'Even', 'changes' => [['action' => 'add']],
            'improvements' => [['area' => 'data', 'suggestion' => 'Later', 'priority' => 'low'], ['suggestion' => 'Now', 'priority' => 'HIGH'], ['suggestion' => ''], 'junk']]);
        $saved = $service->analyse('U');

        $this->assertSame('review_analysis', $seen->feature);
        $this->assertSame([['Now', 'high', 'other'], ['Later', 'low', 'data']],
            array_map(static fn ($i) => [$i['suggestion'], $i['priority'], $i['area']], $saved['reportData']['improvements']));
        $this->assertSame(['range', 'stats', 'analysis_assessment', 'market_assessment', 'improvements'], array_keys($saved['reportData']));
        $this->assertSame([1, 9, 'U'], [$saved['review_count'], $saved['tokens'], $saved['created_by']]);
        $this->assertStringContainsString('Current rule', $seen->sent);
        $this->assertStringContainsString('R1 Test', $seen->sent);
    }

    public function testUnreadableAnswerOrSwitchedOffSavesNothing(): void
    {
        foreach ([[null, true], [['improvements' => []], true], [['analysis_assessment' => 'Fine'], false]] as [$answer, $enabled]) {
            [$service, $seen] = $this->service($answer, $enabled);
            try {
                $service->analyse('U');
                $this->fail('No exception');
            } catch (RuntimeException $e) {
                $this->assertNull($seen->saved);
            }
        }
    }
}
