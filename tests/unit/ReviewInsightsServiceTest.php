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
        $pre = static fn (string $baseline, array $odds) => json_encode(['baseline' => $baseline, 'runners' => array_map(
            static fn ($n, $o) => ['n' => (string) $n, 'odd' => $o], array_keys($odds), $odds,
        )]);
        $row = static fn (string $winner, string $pick1, ?string $preRace, string $type = 'T', ?string $value = null) => [
            'discipline' => $type,
            'review'     => json_encode(['verdict' => $winner === $pick1 || $winner === $value ? 'hit' : 'miss', 'topWon' => $winner === $pick1, 'winner' => ['number' => $winner]]),
            'analysis'   => json_encode(['picks' => [['number' => $pick1]], 'value' => $value ? ['number' => $value] : null]),
            'pre_race'   => $preRace,
        ];

        $s = $this->service()->stats([
            $row('4', '4', $pre('market', [4 => 2.0, 7 => 3.5])),              // pick 1 = favourite, wins
            $row('4', '7', $pre('market', [4 => 2.0, 7 => 3.5]), 'T', '7'),    // pick 1 off the favourite, favourite wins
            $row('5', '3', $pre('ai', [3 => null, 5 => null]), 'G'),            // no odds yet
            $row('9', '9', null, 'G'),                                          // before snapshots were kept
        ]);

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

    public function testTextRoundTripKeepsScopes(): void
    {
        $list = [['text' => 'General rule', 'applies_to' => 'all'], ['text' => 'Dog rule', 'applies_to' => 'G']];

        $this->assertSame("General rule\n[G] Dog rule", ReviewInsightsService::toText($list));
    }
}
