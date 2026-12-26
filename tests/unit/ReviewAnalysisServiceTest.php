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
    private function service(?array $answer, bool $enabled = true, int $reviews = 1): array
    {
        $seen = (object) ['feature' => '', 'sent' => '', 'saved' => null, 'calls' => []];
        $ai   = $this->createStub(OpenRouterService::class);
        $ai->method('chatJson')->willReturnCallback(static function ($feature, $messages) use ($answer, $seen) {
            [$seen->feature, $seen->sent] = [$feature, json_encode($messages, JSON_UNESCAPED_UNICODE)];
            $seen->calls[] = $seen->sent;
            if (str_contains($seen->sent, 'Do not write the report yet')) {
                $answer = ['findings' => [['finding' => 'Note ' . count($seen->calls), 'reviews' => 2], 'junk'], 'market' => 'Even'];
            }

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
        $row = static fn (int $n) => ['id' => "A{$n}", 'race_title' => "R{$n} Test", 'race_date' => '2026-12-17', 'discipline' => 'T', 'reviewed_at' => '2026-12-17 01:00:00',
            'guideline_id' => 'V1', 'pre_race' => null, 'analysis' => json_encode(['picks' => [['number' => '1', 'name' => 'A']]]),
            'review' => json_encode(['verdict' => 'miss', 'winner' => ['number' => '2', 'name' => 'B'], 'positions' => ['1' => 4]])];
        $analyses->method('reviewedIds')->willReturn(array_map(static fn ($n) => "A{$n}", range(1, $reviews)));
        $analyses->method('reviewedByIds')->willReturnCallback(static fn ($ids) => array_map(static fn ($id) => $row((int) substr($id, 1)), $ids));

        return [new ReviewAnalysisService($ai, $features, $reports, new ReviewInsightsService($ai, $features, $guidelines, $analyses)), $seen];
    }

    private function runAll(ReviewAnalysisService $service): array
    {
        $run = $service->start('U');
        for ($i = 0; $i < $run['batches']; $i++) {
            $service->batch('U', $run['run'], $i);
        }

        return $service->finish('U', $run['run']);
    }

    public function testReadsEveryReviewInPartsAndGoesOnWhereItStopped(): void
    {
        $size = config('Ai')->reviewAnalysisBatch;
        [$service, $seen] = $this->service(['analysis_assessment' => 'Fine'], true, 2 * $size + 5);
        $run = $service->start('U');
        $this->assertSame([2 * $size + 5, 3], [$run['reviews'], $run['batches']]);

        $service->batch('U', $run['run'], 0);
        $service->batch('U', $run['run'], 2);
        $service->batch('U', $run['run'], 2); // asked again: not paid for twice
        $this->assertCount(2, $seen->calls);
        $this->assertStringContainsString('R' . (2 * $size + 5) . ' Test', $seen->calls[1]);

        try {
            $service->finish('U', $run['run']);
            $this->fail('Finished with a part missing');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Part 2', $e->getMessage());
        }

        $service->batch('U', $run['run'], 1);
        $saved = $service->finish('U', $run['run']);
        $this->assertSame([2 * $size + 5, 36], [$saved['review_count'], $saved['tokens']]);
        $this->assertSame(2 * $size + 5, $saved['reportData']['stats']['analysis']['reviews']);
        $this->assertFalse($saved['reportData']['range']['capped']);

        $service->finish('U', $run['run']); // the first answer got lost: the same report, no new request
        $this->assertCount(4, $seen->calls);
    }

    public function testARunBelongsToTheUserWhoStartedIt(): void
    {
        [$service] = $this->service(['analysis_assessment' => 'Fine']);
        $run = $service->start('U')['run'];
        $this->expectException(InvalidArgumentException::class);
        $service->batch('X', $run, 0);
    }

    public function testReportsAndSuggestsWithoutTouchingTheGuidelines(): void
    {
        [$service, $seen] = $this->service(['analysis_assessment' => 'Fine', 'market_assessment' => 'Even', 'changes' => [['action' => 'add']],
            'improvements' => [['area' => 'data', 'suggestion' => 'Later', 'priority' => 'low'], ['suggestion' => 'Now', 'priority' => 'HIGH'], ['suggestion' => ''], 'junk']]);
        $saved = $this->runAll($service);

        $this->assertSame('review_analysis', $seen->feature);
        $this->assertSame([['Now', 'high', 'other'], ['Later', 'low', 'data']],
            array_map(static fn ($i) => [$i['suggestion'], $i['priority'], $i['area']], $saved['reportData']['improvements']));
        $this->assertSame(['range', 'stats', 'analysis_assessment', 'market_assessment', 'improvements'], array_keys($saved['reportData']));
        $this->assertSame([1, 18, 'U'], [$saved['review_count'], $saved['tokens'], $saved['created_by']]);
        $this->assertStringContainsString('Current rule', $seen->sent);
        $this->assertStringContainsString('R1 Test', $seen->calls[0]);
        $this->assertStringContainsString('Note 1', $seen->sent);
    }

    public function testUnreadableAnswerOrSwitchedOffSavesNothing(): void
    {
        foreach ([[null, true], [['improvements' => []], true], [['analysis_assessment' => 'Fine'], false]] as [$answer, $enabled]) {
            [$service, $seen] = $this->service($answer, $enabled);
            try {
                $this->runAll($service);
                $this->fail('No exception');
            } catch (RuntimeException $e) {
                $this->assertNull($seen->saved);
            }
        }
    }
}
