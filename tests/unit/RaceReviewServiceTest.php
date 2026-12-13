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
            'decision' => ['likely' => '4'],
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
        $this->assertFalse($v['likelyWon']);
        $this->assertSame(2, $v['positions'][4]);
        $this->assertNull($v['positions'][7]);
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

    public function testEmptyReviewThrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->service()->clean(['tips' => []], $this->analysis());
    }
}
