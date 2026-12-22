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
        $hand = array_map(static fn ($i) => ['text' => "Rule {$i}", 'applies_to' => 'all'], range(1, 25));
        $this->assertCount(25, $this->service()->clean($hand, 0, 40));
        $this->assertCount(20, $this->service()->clean($hand)); // the AI's limit: Config\Ai::$insightsMaxGuidelines
    }

    /** A reviewed row: discipline, error tags as [tag, direction] pairs (null = review written before tags). */
    private static function tagged(string $type, ?array $errors, string $band = ''): array
    {
        $review = ['verdict' => 'miss'] + ($band !== '' ? ['profile' => ['race' => ['distance_band' => $band]]] : []);
        if ($errors !== null) {
            $review['errors'] = array_map(static fn ($e) => ['tag' => $e[0], 'direction' => $e[1] ?? '', 'runner' => '', 'note' => ''], $errors);
        }

        return ['discipline' => $type, 'review' => json_encode($review)];
    }

    public function testErrorCountsCountEachReviewOncePerTag(): void
    {
        $c = $this->service()->errorCounts([
            self::tagged('T', [['track_condition', 'underrated'], ['track_condition', 'underrated'], ['luck']]),
            self::tagged('T', [['track_condition', 'overrated']]),
            self::tagged('G', [['barrier_box', 'overrated'], ['made_up']]),
            self::tagged('G', []),   // tagged, no mistakes
            self::tagged('H', null), // before tags
        ]);

        $this->assertSame(5, $c['reviews']);
        $this->assertSame(4, $c['tagged_reviews']);
        $this->assertSame(['reviews' => 2, 'overrated' => 1, 'underrated' => 1, 'by_type' => ['T' => 2],
            'by_type_direction' => ['T' => ['underrated' => 1, 'overrated' => 1]],
            'by_band' => ['T' => ['?' => ['all' => 2, 'underrated' => 1, 'overrated' => 1]]]], $c['tags']['track_condition']);
        $this->assertSame(1, $c['tags']['barrier_box']['reviews']);
        $this->assertTrue($c['tags']['luck']['not_an_error']);
        $this->assertArrayNotHasKey('made_up', $c['tags']);
        $this->assertSame('track_condition', array_key_first($c['tags'])); // most frequent first
    }

    public function testVerifyReplacesTheAiSupportWithCountedTags(): void
    {
        $config                     = config('Ai');
        $original                   = $config->insightsVerifyFrom;
        $config->insightsVerifyFrom = 2;
        $counts                     = $this->service()->errorCounts([
            self::tagged('T', [['track_condition', 'underrated']]),
            self::tagged('T', [['track_condition', 'underrated']]),
            self::tagged('G', [['track_condition', 'overrated']]),
        ]);

        $list = $this->service()->verify([
            ['text' => 'Wet form up', 'applies_to' => 'all', 'tag' => 'track_condition', 'direction' => 'underrated', 'support' => 9],
            ['text' => 'Dogs: wet form', 'applies_to' => 'G', 'tag' => 'track_condition', 'support' => 5],
            ['text' => 'Unlucky runs', 'applies_to' => 'all', 'tag' => 'luck', 'support' => 4],     // not an error: dropped
            ['text' => 'Untagged rule', 'applies_to' => 'all', 'tag' => 'nonsense', 'support' => 4], // kept, unverified
        ], $counts, $config);

        $this->assertSame([2, 1, 4], array_column($list, 'support'));
        $this->assertSame([true, true, false], array_column($list, 'verified'));
        $this->assertArrayNotHasKey('tag', $list[2]);

        // a race-type guideline counts that type's reviews in its own direction only: the two "underrated" reviews
        // are thoroughbreds, so a greyhound "underrated" guideline has none (it used to be counted as 1)
        $list = $this->service()->verify([
            ['text' => 'Dogs: wet form up', 'applies_to' => 'G', 'tag' => 'track_condition', 'direction' => 'underrated', 'support' => 5],
            ['text' => 'Dogs: wet form down', 'applies_to' => 'G', 'tag' => 'track_condition', 'direction' => 'overrated', 'support' => 5],
            ['text' => 'Gallops: wet form up', 'applies_to' => 'T', 'tag' => 'track_condition', 'direction' => 'underrated', 'support' => 5],
        ], $counts, $config);
        $this->assertSame([0, 1, 2], array_column($list, 'support'));

        // too few tagged reviews: the AI's count stands, marked unverified
        $config->insightsVerifyFrom = 50;
        $list                       = $this->service()->verify([['text' => 'Wet form up', 'tag' => 'track_condition', 'support' => 9]], $counts, $config);
        $this->assertSame([9, false], [$list[0]['support'], $list[0]['verified']]);
        $config->insightsVerifyFrom = $original; // config() is shared with the other tests

        // and clean() keeps tag, direction and verified, then applies the support floor
        $clean = $this->service()->clean([['text' => 'Wet form up', 'applies_to' => 'all', 'tag' => 'track_condition', 'direction' => 'underrated', 'support' => 2, 'verified' => true]], 3);
        $this->assertSame([], $clean);
        $clean = $this->service()->clean([['text' => 'Wet form up', 'applies_to' => 'all', 'tag' => 'track_condition', 'direction' => 'underrated', 'support' => 3, 'verified' => true]], 3);
        $this->assertSame([['text' => 'Wet form up', 'applies_to' => 'all', 'tag' => 'track_condition', 'direction' => 'underrated', 'support' => 3, 'verified' => true]], $clean);
    }

    public function testJointFavouritesAllCountAsTheFavourite(): void
    {
        $pre = json_encode(['baseline' => 'market', 'runners' => [
            ['n' => '1', 'odd' => 3.0, 'mkt' => 30, 'prob' => 30],
            ['n' => '2', 'odd' => 3.0, 'mkt' => 30, 'prob' => 30],
            ['n' => '3', 'odd' => 2.5, 'mkt' => 40, 'prob' => 40, 'scr' => 1], // scratched: not the favourite
        ]]);
        $row = static fn (string $winner, string $pick1) => [
            'discipline' => 'T', 'pre_race' => $pre,
            'review'     => json_encode(['verdict' => 'miss', 'topWon' => $winner === $pick1, 'winner' => ['number' => $winner]]),
            'analysis'   => json_encode(['picks' => [['number' => $pick1]], 'baseline' => 'market']),
        ];

        $s = $this->service()->stats([$row('2', '1'), $row('1', '2')]);

        // picking either joint favourite is picking the favourite, and either one winning is the favourite winning
        $this->assertSame(2, $s['market']['favourite_won']);
        $this->assertSame(2, $s['market']['pick1_was_favourite']);
        $this->assertSame(0, $s['market']['pick1_off_favourite']);
    }

    public function testVersionStatsGroupByGuidelineVersion(): void
    {
        $pre = json_encode(['baseline' => 'market', 'runners' => [['n' => '1', 'odd' => 2, 'mkt' => 50, 'prob' => 60], ['n' => '2', 'odd' => 2, 'mkt' => 50, 'prob' => 40]]]);
        $row = static fn (?string $version, string $winner, bool $hit) => [
            'guideline_id' => $version,
            'pre_race'     => $pre,
            'review'       => json_encode(['verdict' => $hit ? 'hit' : 'miss', 'topWon' => $winner === '1', 'winner' => ['number' => $winner]]),
        ];

        $v = $this->service()->versionStats([
            $row('01AAAAAAAAAAAAAAAAAAAAOLDV', '2', false),
            $row(null, '1', true),
            $row('01ZZZZZZZZZZZZZZZZZZZZNEWV', '1', true),
            $row('01ZZZZZZZZZZZZZZZZZZZZNEWV', '1', true),
        ]);

        $this->assertSame(['01ZZZZZZZZZZZZZZZZZZZZNEWV', '01AAAAAAAAAAAAAAAAAAAAOLDV', 'none'], array_keys($v)); // ULIDs sort by time: newest first
        $this->assertSame(2, $v['01ZZZZZZZZZZZZZZZZZZZZNEWV']['races']);
        $this->assertEqualsWithDelta(100, $v['01ZZZZZZZZZZZZZZZZZZZZNEWV']['pick1_rate_pct'], 0.001);
        // winner 1: final (0.6-1)²+0.4² = 0.32, market 0.5 → 36% better than the market
        $this->assertEqualsWithDelta(0.32, $v['01ZZZZZZZZZZZZZZZZZZZZNEWV']['error_score_final'], 0.0001);
        $this->assertEqualsWithDelta(36.0, $v['01ZZZZZZZZZZZZZZZZZZZZNEWV']['error_vs_market_pct'], 0.001);
        // winner 2: final 0.6²+0.6² = 0.72, market 0.5 → 44% worse
        $this->assertEqualsWithDelta(-44.0, $v['01AAAAAAAAAAAAAAAAAAAAOLDV']['error_vs_market_pct'], 0.001);
    }

    public function testTextRoundTripKeepsScopes(): void
    {
        $list = [['text' => 'General rule', 'applies_to' => 'all'], ['text' => 'Dog rule', 'applies_to' => 'G']];

        $this->assertSame("General rule\n[G] Dog rule", ReviewInsightsService::toText($list));

        $band = [['text' => 'Stayers: stamina', 'applies_to' => 'T', 'distance' => 'staying'], ['text' => 'Sprint dogs', 'applies_to' => 'T', 'distance' => 'short sprint']];
        $this->assertSame("[T staying] Stayers: stamina\n[T short sprint] Sprint dogs", ReviewInsightsService::toText($band));
        $this->assertSame('Thoroughbred · staying (1801m+)', ReviewInsightsService::scopeName($band[0]));
    }

    public function testGuidelinesAreNarrowedToTheRaceTypeAndBandTheirReviewsCameFrom(): void
    {
        $counts = $this->service()->errorCounts([
            self::tagged('T', [['market_too_trusted', 'overrated']], 'staying (1801m+)'),
            self::tagged('T', [['market_too_trusted', 'overrated']], 'staying (1801m+)'),
            self::tagged('G', [['market_too_trusted', 'underrated']], 'short (to 350m)'),
            self::tagged('G', [['barrier_box', 'overrated']], 'short (to 350m)'),
            self::tagged('G', [['barrier_box', 'overrated']], 'middle (351-450m)'),
        ]);

        // all overrated market_too_trusted reviews are thoroughbred stayers: "all" becomes [T staying]
        $g = ReviewInsightsService::narrow(['text' => 'x', 'applies_to' => 'all', 'tag' => 'market_too_trusted', 'direction' => 'overrated'], $counts);
        $this->assertSame(['T', 'staying'], [$g['applies_to'], $g['distance']]);

        // without a direction the tag spans two race types: left as it is
        $g = ReviewInsightsService::narrow(['text' => 'x', 'applies_to' => 'all', 'tag' => 'market_too_trusted'], $counts);
        $this->assertSame('all', $g['applies_to']);
        $this->assertArrayNotHasKey('distance', $g);

        // one race type but two bands: the type only
        $g = ReviewInsightsService::narrow(['text' => 'x', 'applies_to' => 'all', 'tag' => 'barrier_box', 'direction' => 'overrated'], $counts);
        $this->assertSame('G', $g['applies_to']);
        $this->assertArrayNotHasKey('distance', $g);

        // the support of a band-limited guideline counts that band only
        $config                     = config('Ai');
        $original                   = $config->insightsVerifyFrom;
        $config->insightsVerifyFrom = 1;
        $list = $this->service()->verify([['text' => 'x', 'applies_to' => 'G', 'distance' => 'short', 'tag' => 'barrier_box', 'direction' => 'overrated', 'support' => 9]], $counts, $config);
        $config->insightsVerifyFrom = $original;
        $this->assertSame(1, $list[0]['support']);
    }

    public function testBandLimitedGuidelinesOnlyReachRacesOfThatBand(): void
    {
        $staying = ['text' => 'x', 'applies_to' => 'T', 'distance' => 'staying'];

        $this->assertTrue(ReviewInsightsService::appliesTo($staying, 'T', 'staying (1801m+)'));
        $this->assertFalse(ReviewInsightsService::appliesTo($staying, 'T', 'sprint (1101-1400m)'));
        $this->assertFalse(ReviewInsightsService::appliesTo($staying, 'T', ''));   // band unknown: not applied
        $this->assertFalse(ReviewInsightsService::appliesTo($staying, 'G', 'long (451m+)'));
        $this->assertTrue(ReviewInsightsService::appliesTo(['text' => 'x', 'applies_to' => 'all'], 'G', ''));
        $this->assertTrue(ReviewInsightsService::appliesTo(['text' => 'x', 'applies_to' => 'G'], 'G', ''));

        // clean() keeps a known band of the guideline's race type, by its short name, and drops it otherwise
        $list = $this->service()->clean([
            ['text' => 'a', 'applies_to' => 'T', 'distance' => 'staying (1801m+)'],
            ['text' => 'b', 'applies_to' => 'G', 'distance' => 'staying'],   // not a greyhound band
            ['text' => 'c', 'applies_to' => 'all', 'distance' => 'short'],   // a band needs one race type
        ]);
        $this->assertSame(['staying', null, null], array_map(static fn ($g) => $g['distance'] ?? null, $list));
    }
}
