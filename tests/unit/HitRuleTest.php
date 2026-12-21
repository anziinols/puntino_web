<?php

use App\Libraries\HitRule;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class HitRuleTest extends CIUnitTestCase
{
    public function testFromOutcomeSaysHitOrMissAndWhichPickWon(): void
    {
        $analysis = ['picks' => [['number' => 4], ['number' => '7'], ['number' => 2]]];
        $outcome  = static fn (int $winner) => ['status' => 'resulted', 'runners' => array_map(
            static fn ($n) => ['n' => (string) $n, 'pos' => $n === $winner ? 1 : 5], [1, 2, 4, 7],
        )];

        foreach ([[4, true, 1], [7, true, 2], [2, false, 3], [1, false, 0]] as [$winner, $hit, $pick]) {
            $score = HitRule::fromOutcome($analysis, $outcome($winner));
            $this->assertSame([$hit, $pick], [$score['hit'], $score['winnerPick']], "winner {$winner}");
        }
    }

    public function testFromOutcomeHasNoScoreWithoutAWinner(): void
    {
        $analysis = ['picks' => [['number' => 4]]];

        $this->assertNull(HitRule::fromOutcome($analysis, []));
        $this->assertNull(HitRule::fromOutcome($analysis, ['status' => 'abandoned', 'runners' => []]));
        $this->assertNull(HitRule::fromOutcome($analysis, ['status' => 'resulted', 'runners' => [['n' => '4', 'scr' => 1, 'pos' => 1]]]));
    }
}
