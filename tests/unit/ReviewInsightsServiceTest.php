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
            ['text' => 'Cap the green dot at 50%', 'applies_to' => 'D'],        // removed decision model → dropped
            'not an object',
        ]);

        $this->assertSame([
            ['text' => 'Weigh wet form on soft tracks', 'applies_to' => 'T'],
            ['text' => 'Box 1 at short trips', 'applies_to' => 'all'],
        ], $list);
    }

    public function testStatsMeasurePicksAgainstTheFavourite(): void
    {
        // runners: number => [odds, market %, final %]
        $pre = static fn (string $baseline, array $runners) => json_encode(['baseline' => $baseline, 'runners' => array_map(
            static fn ($n, $x) => ['n' => (string) $n, 'odd' => $x[0], 'mkt' => $x[1] ?? null, 'prob' => $x[2] ?? null], array_keys($runners), $runners,
        )]);
        $row = static fn (string $winner, string $pick1, ?string $preRace, string $type = 'T', ?string $value = null, bool $marketEra = true) => [
            'discipline' => $type,
            'review'     => json_encode(['verdict' => $winner === $pick1 || $winner === $value ? 'hit' : 'miss', 'topWon' => $winner === $pick1, 'winner' => ['number' => $winner]]),
            'analysis'   => json_encode(['picks' => [['number' => $pick1]], 'value' => $value ? ['number' => $value] : null] + ($marketEra ? ['baseline' => 'market'] : [])),
            'pre_race'   => $preRace,
        ];

        $s = $this->service()->stats([
            $row('4', '4', $pre('market', [4 => [2.0, 60, 70], 7 => [3.5, 40, 30]])),         // pick 1 = favourite, wins
            $row('4', '7', $pre('market', [4 => [2.0, 60, 50], 7 => [3.5, 40, 50]]), 'T', '7'), // pick 1 off the favourite, favourite wins
            $row('5', '3', $pre('ai', [3 => [null], 5 => [null]]), 'G', null, false),       // no odds yet
            $row('9', '9', null, 'G', '9', false),                                           // old analysis: AI-named value, not counted
        ]);

        // race 1: final (0.7-1)²+0.3² = 0.18, market (0.6-1)²+0.4² = 0.32; race 2: final 0.5, market 0.32
        $this->assertSame(2, $s['market']['error_races']);
        $this->assertEqualsWithDelta(0.34, $s['market']['error_score_final'], 0.0001);
        $this->assertEqualsWithDelta(0.32, $s['market']['error_score_market'], 0.0001);
        $this->assertEqualsWithDelta(-6.25, $s['market']['error_vs_market_pct'], 0.051); // final 6.25% worse, rounded to 1 decimal

        $this->assertSame(4, $s['analysis']['reviews']);
        $this->assertEqualsWithDelta(50, $s['analysis']['hit_rate_pct'], 0.001);
        $this->assertSame(2, $s['market']['races_with_odds']);
        $this->assertSame(2, $s['market']['favourite_won']);
        $this->assertSame(1, $s['market']['pick1_won']);
        $this->assertSame(1, $s['market']['pick1_off_favourite']);
        $this->assertSame(0, $s['market']['off_favourite_pick1_won']);
        $this->assertSame(1, $s['market']['off_favourite_favourite_won']);
        $this->assertSame(1, $s['market']['races_without_odds']);
        $this->assertEqualsWithDelta(0, $s['market']['without_odds_pick1_rate_pct'], 0.001);
        $this->assertSame(1, $s['market']['races_before_odds_were_recorded']);
        $this->assertSame([1, 0], [$s['market']['value_tips'], $s['market']['value_won']]);
        $this->assertSame(2, $s['analysis']['by_race_type']['Greyhound']['races']);
    }

    public function testAiGuidelinesNeedEnoughSupportingReviews(): void
    {
        $list = $this->service()->clean([
            ['text' => 'Pattern in five races', 'applies_to' => 'all', 'support' => 5],
            ['text' => 'One-race rule', 'applies_to' => 'T', 'support' => 1],
            ['text' => 'No count given', 'applies_to' => 'all'],
            ['text' => 'Exactly three', 'applies_to' => 'G', 'support' => '3'],
        ], 3);

        $this->assertSame([
            ['text' => 'Pattern in five races', 'applies_to' => 'all', 'support' => 5],
            ['text' => 'Exactly three', 'applies_to' => 'G', 'support' => 3],
        ], $list);

        // hand-edited lists are not checked for support, and keep their own (higher) limit
        $hand = array_map(static fn ($i) => ['text' => "Rule {$i}", 'applies_to' => 'all'], range(1, 15));
        $this->assertCount(15, $this->service()->clean($hand, 0, 40));
        $this->assertCount(10, $this->service()->clean($hand)); // the AI's limit: Config\Ai::$insightsMaxGuidelines
    }

    public function testTextRoundTripKeepsScopes(): void
    {
        $list = [['text' => 'General rule', 'applies_to' => 'all'], ['text' => 'Dog rule', 'applies_to' => 'G']];

        $this->assertSame("General rule\n[G] Dog rule", ReviewInsightsService::toText($list));
    }
}
