<?php

use App\Libraries\ReviewInsightsService;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class ReviewInsightsServiceTest extends CIUnitTestCase
{
    private function service(): ReviewInsightsService
    {
        return (new ReflectionClass(ReviewInsightsService::class))->newInstanceWithoutConstructor();
    }

    public function testCleanKeepsKnownScopesAndDropsDuplicatesAndBlanks(): void
    {
        $list = $this->service()->clean([
            ['text' => 'Weigh wet form on soft tracks', 'applies_to' => 'T'],
            ['text' => 'weigh wet form on soft tracks', 'applies_to' => 'all'], // duplicate
            ['text' => '  ', 'applies_to' => 'all'],
            ['text' => 'Box 1 at short trips', 'applies_to' => 'dogs'],         // unknown scope → all
            'not an object',
        ]);

        $this->assertSame([
            ['text' => 'Weigh wet form on soft tracks', 'applies_to' => 'T'],
            ['text' => 'Box 1 at short trips', 'applies_to' => 'all'],
        ], $list);
    }

    public function testStatsMeasureAnalysisAndDecisionModel(): void
    {
        $row = static fn (array $review, ?array $decision, string $pick1 = '4', string $type = 'T') => [
            'discipline' => $type,
            'review'     => json_encode($review),
            'analysis'   => json_encode(['picks' => [['number' => $pick1]], 'decision' => $decision]),
        ];

        $s = $this->service()->stats([
            // dot agrees with pick 1, both win
            $row(['verdict' => 'hit', 'topWon' => true, 'likelyWon' => true], ['likely' => '4', 'probabilities' => ['4' => 40], 'other' => 20]),
            // dot on #7, pick 1 (#4) wins
            $row(['verdict' => 'hit', 'topWon' => true, 'likelyWon' => false], ['likely' => '7', 'probabilities' => ['7' => 30], 'other' => 30]),
            // untipped winner, no decision model
            $row(['verdict' => 'miss', 'topWon' => false, 'likelyWon' => null], null, '4', 'G'),
        ]);

        $this->assertSame(3, $s['analysis']['reviews']);
        $this->assertEqualsWithDelta(67, $s['analysis']['hit_rate_pct'], 0.001);
        $this->assertSame(2, $s['decision']['races_scored']);
        $this->assertEqualsWithDelta(50, $s['decision']['likely_hit_rate_pct'], 0.001);
        $this->assertEqualsWithDelta(35, $s['decision']['avg_likely_probability_pct'], 0.001);
        $this->assertSame(1, $s['decision']['disagreed_with_pick1']);
        $this->assertSame(1, $s['decision']['disagreed_pick1_won']);
        $this->assertSame(0, $s['decision']['disagreed_dot_won']);
        $this->assertSame(1, $s['analysis']['by_race_type']['Greyhound']['races']);
    }

    public function testTextRoundTripKeepsScopes(): void
    {
        $list = [['text' => 'General rule', 'applies_to' => 'all'], ['text' => 'Dog rule', 'applies_to' => 'G']];

        $this->assertSame("General rule\n[G] Dog rule", ReviewInsightsService::toText($list));
    }
}
