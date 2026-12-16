<?php

use App\Libraries\BackgroundSpark;
use App\Libraries\ReviewTriggerService;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class ReviewTriggerServiceTest extends CIUnitTestCase
{
    private function service(): ReviewTriggerService
    {
        return (new ReflectionClass(ReviewTriggerService::class))->newInstanceWithoutConstructor();
    }

    public function testPickTakesTheMostLikelyKnownCategory(): void
    {
        $s = $this->service();

        $this->assertSame(['theme' => 'track_condition', 'confidence' => 72],
            $s->pick(['probabilities' => ['track_condition' => 0.72, 'distance' => 0.2, 'other' => 0.08]]));

        // below the confidence floor (Config\Ai::$reviewTriggerMinConfidence = 0.5): not counted
        $this->assertSame(['theme' => 'other', 'confidence' => 40],
            $s->pick(['probabilities' => ['pace_map' => 0.4, 'distance' => 0.35, 'other' => 0.25]]));

        // unknown options and non-error tags are ignored; no answer at all is "other"
        $this->assertSame('other', $s->pick(['probabilities' => ['luck' => 0.9, 'made_up' => 0.95]])['theme']);
        $this->assertSame(['theme' => 'other', 'confidence' => 0], $s->pick(null));
    }

    public function testRecurringCountsEachReviewOncePerCategory(): void
    {
        $row = static fn (array $themes) => ['review' => json_encode(['themes' => array_map(static fn ($t) => ['text' => 'x', 'theme' => $t, 'confidence' => 80], $themes)])];
        $rows = [
            $row(['track_condition', 'track_condition', 'pace_map']), // twice in one review: counts once
            $row(['track_condition', 'other']),
            $row(['track_condition']),
            $row(['pace_map', 'other']),
            ['review' => json_encode(['summary' => 'not sorted yet'])],
        ];

        $s = $this->service();
        $this->assertSame(['track_condition' => 3, 'pace_map' => 2], $s->themeCounts($rows));
        $this->assertSame(['track_condition' => 3], $s->recurring($rows)); // Config\Ai::$reviewTriggerMin = 3
    }

    public function testDecisionModelsOnTheAlphaOrV1EndpointAreListed(): void
    {
        $this->assertTrue(\App\Libraries\OpenRouterService::answersDecisions(['endpoints' => ['/api/v1/decisions']]));
        $this->assertTrue(\App\Libraries\OpenRouterService::answersDecisions(['endpoints' => ['/api/alpha/extractions', '/api/alpha/decisions']]));
        $this->assertTrue(\App\Libraries\OpenRouterService::answersDecisions([])); // no endpoints listed
        $this->assertFalse(\App\Libraries\OpenRouterService::answersDecisions(['endpoints' => ['/api/alpha/extractions']]));
    }

    public function testBackgroundCommandsRejectUnsafeArguments(): void
    {
        $this->expectException(RuntimeException::class);
        BackgroundSpark::start('reviews:auto', ['--days=3 & del *']);
    }

    public function testPhpBinaryIsACommandLinePhp(): void
    {
        $this->assertMatchesRegularExpression('/php[\d.]*(\.exe)?$/i', BackgroundSpark::phpBinary());
    }
}
