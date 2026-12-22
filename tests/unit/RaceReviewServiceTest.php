<?php

use App\Libraries\RaceReviewService;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class RaceReviewServiceTest extends CIUnitTestCase
{
    private function service(): RaceReviewService
    {
        return (new ReflectionClass(RaceReviewService::class))->newInstanceWithoutConstructor();
    }

    private function analysis(): array
    {
        return [
            'picks'    => [['number' => '4', 'name' => 'Alpha'], ['number' => '7', 'name' => 'Bravo']],
            'value'    => ['number' => '9', 'name' => 'Delta'],
            'roughie'  => null,
        ];
    }

    /** A result from finishing order: runner numbers, 1st first. */
    private function finish(array $numbers): array
    {
        return ['finish' => array_map(static fn ($n, $i) => ['position' => $i + 1, 'number' => (string) $n, 'name' => 'X'], $numbers, array_keys($numbers))];
    }

    private function threePicks(): array
    {
        return [
            'picks'   => [['number' => '4', 'name' => 'Alpha'], ['number' => '7', 'name' => 'Bravo'], ['number' => '2', 'name' => 'Charlie']],
            'value'   => ['number' => '9', 'name' => 'Delta'],
            'roughie' => null,
        ];
    }

    public function testValueWinnerAloneIsAMiss(): void
    {
        // value #9 wins: none of the picks won
        $v = $this->service()->verdict($this->threePicks(), $this->finish([9, 4, 11, 7]));

        $this->assertSame('miss', $v['verdict']);
        $this->assertSame('value', $v['caughtBy']);
        $this->assertSame(['hit' => false, 'winnerPick' => 0, 'top' => 2], $v['score']);
        $this->assertFalse($v['topWon']);
        $this->assertSame(2, $v['positions'][4]);
        $this->assertSame(4, $v['positions'][7]);
        $this->assertNull($v['positions'][2]);
    }

    public function testHitOnlyWhenPick1OrPick2Wins(): void
    {
        // pick 1 or pick 2 wins: hit
        $v = $this->service()->verdict($this->threePicks(), $this->finish([4, 12, 7]));
        $this->assertSame('hit', $v['verdict']);
        $this->assertSame(1, $v['score']['winnerPick']);
        $v = $this->service()->verdict($this->threePicks(), $this->finish([7, 12, 4]));
        $this->assertSame('hit', $v['verdict']);
        $this->assertSame(2, $v['score']['winnerPick']);

        // pick 3 wins: miss
        $v = $this->service()->verdict($this->threePicks(), $this->finish([2, 4, 7]));
        $this->assertSame('miss', $v['verdict']);
        $this->assertSame(3, $v['score']['winnerPick']);

        // picks fill 2nd and 3rd behind an untipped winner: miss
        $v = $this->service()->verdict($this->threePicks(), $this->finish([12, 7, 4]));
        $this->assertSame('miss', $v['verdict']);
        $this->assertNull($v['caughtBy']);
    }

    public function testOldReviewIsRescoredByTheCurrentRule(): void
    {
        $old = ['verdict' => 'hit', 'score' => ['hit' => true, 'inTop' => 2, 'needed' => 2, 'places' => 3],
            'positions' => ['4' => 3, '7' => 2, '2' => null]];
        $review = \App\Libraries\HitRule::rescore($old, $this->threePicks());

        $this->assertSame('miss', $review['verdict']);
        $this->assertSame(['hit' => false, 'winnerPick' => 0, 'top' => 2], $review['score']);
    }

    public function testReviewerSeesTheOddsTheAnalysisSaw(): void
    {
        $race = ['runners' => [['number' => 1, 'odds' => 2.2], ['number' => 2, 'odds' => 5.0], ['number' => 3, 'odds' => 9.0]]];
        $pre  = json_encode(['minutes_to_jump' => 12, 'runners' => [['n' => '1', 'odd' => 2.6], ['n' => '2', 'odd' => 4.4], ['n' => '3']]]);

        [$before, $label] = $this->service()->beforeRace($race, $pre);
        $this->assertSame([2.6, 4.4, null], array_column($before['runners'], 'odds')); // #3 had no price then
        $this->assertStringContainsString('12 min before', $label);

        [$after, $label] = $this->service()->beforeRace($race, null); // saved before snapshots were kept
        $this->assertSame([2.2, 5.0, 9.0], array_column($after['runners'], 'odds'));
        $this->assertStringContainsString('post-race prices', $label);
    }

    public function testReviewerSeesThePriceMovesUpToTheAnalysisOnly(): void
    {
        $line = static fn (string $s): array => ['Speed map: Leader', "Price moves: {$s}", 'Gear: Tongue tie'];
        $race = ['runners' => [
            ['number' => 1, 'odds' => 13, 'details' => $line('opened $10, now $13 (drifted), market mover')],
            ['number' => 2, 'odds' => 11, 'details' => $line('opened $8.50, now $11 (drifted)')],
            ['number' => 3, 'odds' => 9, 'details' => $line('opened $5, now $9 (drifted)')],
        ]];
        $pre = json_encode(['runners' => [['n' => '1', 'odd' => 9], ['n' => '2', 'odd' => 6.5], ['n' => '3']]]);

        [$before] = $this->service()->beforeRace($race, $pre);
        $this->assertSame($line('opened $10, now $9 (steady)'), $before['runners'][0]['details']);
        $this->assertSame($line('opened $8.5, now $6.5 (firmed)'), $before['runners'][1]['details']);
        $this->assertSame(['Speed map: Leader', 'Gear: Tongue tie'], $before['runners'][2]['details']); // no price when analysed

        [$unknown] = $this->service()->beforeRace($race, null);
        $this->assertSame(['Speed map: Leader', 'Gear: Tongue tie'], $unknown['runners'][0]['details']);
    }

    public function testMissWhenWinnerUntippedAndPicksUnplaced(): void
    {
        $v = $this->service()->verdict($this->threePicks(), $this->finish([12, 4, 11]));

        $this->assertSame('miss', $v['verdict']);
        $this->assertNull($v['caughtBy']);
    }

    public function testCleanKeepsOnlyTippedRunnersAndKnownVerdicts(): void
    {
        $review = $this->service()->clean([
            'summary'         => 'Missed the leader.',
            'tips'            => [
                ['number' => 4, 'verdict' => 'WRONG', 'comment' => 'Over-rated'],
                ['number' => 12, 'verdict' => 'right', 'comment' => 'not tipped'],
                ['number' => '7', 'verdict' => 'maybe', 'comment' => ''],
            ],
            'recommendations' => ['Weigh pace more', ['nested']],
            'hack'            => 'ignored',
        ], $this->analysis());

        $this->assertSame(['4', '7'], array_column($review['tips'], 'number'));
        $this->assertSame('wrong', $review['tips'][0]['verdict']);
        $this->assertSame('', $review['tips'][1]['verdict']);
        $this->assertSame(['Weigh pace more'], $review['recommendations']);
        $this->assertArrayNotHasKey('hack', $review);
    }

    public function testErrorTagsKeepKnownTagsOnly(): void
    {
        $review = $this->service()->clean([
            'summary' => 'Missed the wet-track winner.',
            'errors'  => [
                ['tag' => 'Track_Condition', 'direction' => 'underrated', 'runner' => 5, 'note' => 'Won its last two on heavy.'],
                ['tag' => 'track_condition', 'direction' => 'underrated', 'runner' => '5'], // same tag and runner again
                ['tag' => 'made_up_tag', 'runner' => 3],
                ['tag' => 'pace_map', 'direction' => 'sideways', 'runner' => 0],          // bad direction, whole race
                'not an object',
            ],
        ], $this->analysis());

        $this->assertSame([
            ['tag' => 'track_condition', 'direction' => 'underrated', 'runner' => '5', 'note' => 'Won its last two on heavy.'],
            ['tag' => 'pace_map', 'direction' => '', 'runner' => '', 'note' => ''],
        ], $review['errors']);
    }

    public function testOutputFormatListsTheTags(): void
    {
        $format = RaceReviewService::outputFormat();

        $this->assertStringContainsString('- track_condition: ', $format);
        $this->assertStringNotContainsString('{tags}', $format);
    }

    public function testEmptyReviewThrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->service()->clean(['tips' => []], $this->analysis());
    }
}
