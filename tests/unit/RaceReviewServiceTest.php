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

    private function raceResult(string $winner): array
    {
        return ['finish' => [
            ['position' => 1, 'number' => $winner, 'name' => 'X'],
            ['position' => 2, 'number' => '4', 'name' => 'Alpha'],
        ]];
    }

    public function testHitWhenWinnerWasTippedAsValue(): void
    {
        $v = $this->service()->verdict($this->analysis(), $this->raceResult('9'));

        $this->assertSame('hit', $v['verdict']);
        $this->assertSame('value', $v['caughtBy']);
        $this->assertFalse($v['topWon']);
        $this->assertArrayNotHasKey('likelyWon', $v);
        $this->assertSame(2, $v['positions'][4]);
        $this->assertNull($v['positions'][7]);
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

    public function testMissWhenWinnerUntipped(): void
    {
        $v = $this->service()->verdict($this->analysis(), $this->raceResult('12'));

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
