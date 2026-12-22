<?php

use App\Libraries\FieldChanges;
use App\Libraries\RaceReviewService;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Scratchings after an analysis: detected, kept in the analysis, carried over a re-run and told to the reviewer.
 *
 * @internal
 */
final class FieldChangesTest extends CIUnitTestCase
{
    private const ANALYSIS = ['picks' => [['number' => '4'], ['number' => '2']], 'value' => ['number' => '2'], 'roughie' => null];

    /** @param list<int> $scratched */
    private function race(array $scratched): array
    {
        return ['discipline' => 'G', 'info' => ['Direction: left-handed (anticlockwise)'], 'runners' => array_map(
            static fn ($n) => ['number' => $n, 'name' => "R{$n}", 'barrier' => $n, 'odds' => 4.0, 'scratched' => in_array($n, $scratched, true)], range(1, 6))];
    }

    /** @param list<int> $scratched */
    private function snapshot(array $scratched): array
    {
        return ['runners' => array_map(static fn ($n) => ['n' => (string) $n, 'nm' => "R{$n}", 'odd' => 4.0]
            + (in_array($n, $scratched, true) ? ['scr' => 1] : []), range(1, 6))];
    }

    public function testNewScratchingIsNotedWithItsRoleAndWhoGainsRoom(): void
    {
        $changes = FieldChanges::between($this->snapshot([6]), $this->race([2, 6]), self::ANALYSIS);

        $this->assertCount(1, $changes);
        $this->assertSame(['2', 'scratched', 'pick 2 and the value bet'], [$changes[0]['number'], $changes[0]['change'], $changes[0]['role']]);
        $this->assertCount(2, $changes[0]['effects']); // #1 and #3, not #5 beside the box that was already empty
        $this->assertStringContainsString('#3 R3: Box 2 on its inside', implode("\n", $changes[0]['effects']));
    }

    public function testNothingToSayWhenUnchangedOrWithoutASnapshot(): void
    {
        $this->assertSame([], FieldChanges::between($this->snapshot([6]), $this->race([6]), self::ANALYSIS));
        $this->assertSame([], FieldChanges::between(null, $this->race([2]), self::ANALYSIS));
    }

    public function testReinstatedRunner(): void
    {
        $changes = FieldChanges::between($this->snapshot([2]), $this->race([]), self::ANALYSIS);

        $this->assertSame('reinstated', $changes[0]['change']);
    }

    public function testCheckingAgainChangesNothingAndUndoneChangesDrop(): void
    {
        $changes = FieldChanges::between($this->snapshot([]), $this->race([2]), self::ANALYSIS);
        $log     = FieldChanges::log([], $changes, '2026-12-22T10:00:00+10:00');

        $this->assertSame($log, FieldChanges::log($log, $changes, '2026-12-22T11:00:00+10:00'));
        $this->assertSame([], FieldChanges::log($log, [])); // put back in before anyone re-ran
    }

    public function testRerunKeepsTheRecordAsIncluded(): void
    {
        $log = FieldChanges::log([], FieldChanges::between($this->snapshot([]), $this->race([2]), self::ANALYSIS), 'first');
        $new = FieldChanges::carryOver(self::ANALYSIS + ['scratchings' => $log], $this->snapshot([]), $this->snapshot([2, 5]), 'rerun');

        $this->assertSame([['2', 'first', true], ['5', 'rerun', true]], array_map(static fn ($e) => [$e['number'], $e['noted_at'], $e['included']], $new));
        $this->assertNotSame([], $new[0]['effects']);
        $this->assertSame([], FieldChanges::pending(['scratchings' => $new]));

        // a later scratching is pending on top of them
        $later = FieldChanges::log($new, FieldChanges::between($this->snapshot([2, 5]), $this->race([2, 4, 5]), self::ANALYSIS), 'late');
        $this->assertSame(['4'], array_column(FieldChanges::pending(['scratchings' => $later]), 'number'));
    }

    public function testReviewerIsToldAndSeesTheFieldAsItWas(): void
    {
        $analysis = self::ANALYSIS + ['scratchings' => FieldChanges::log([], FieldChanges::between($this->snapshot([]), $this->race([2]), self::ANALYSIS))];

        $this->assertStringContainsString('#2 R2 scratched (it was pick 2 and the value bet)', FieldChanges::reviewNote($analysis));
        $this->assertStringContainsString('AFTER this analysis', FieldChanges::reviewNote($analysis));
        $this->assertSame('', FieldChanges::reviewNote(self::ANALYSIS));

        [$before] = (new RaceReviewService())->beforeRace($this->race([2]), json_encode($this->snapshot([])));
        $this->assertFalse($before['runners'][1]['scratched']);
    }
}
