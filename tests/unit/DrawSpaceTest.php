<?php

use App\Libraries\RaceAnalysisService;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Room left beside a greyhound by a scratched box, as given to the race analysis AI.
 *
 * @internal
 */
final class DrawSpaceTest extends CIUnitTestCase
{
    /** @param list<int> $scratched */
    private function race(array $scratched, string $direction = 'left-handed (anticlockwise)', string $discipline = 'G'): array
    {
        return [
            'discipline' => $discipline,
            'info'       => $direction === '' ? [] : ['Direction: ' . $direction],
            'runners'    => array_map(static fn ($n) => ['number' => $n, 'name' => "R{$n}", 'barrier' => $n, 'scratched' => in_array($n, $scratched, true)], range(1, 6)),
        ];
    }

    public function testRunnerOutsideTheGapGetsTheInsideRoom(): void
    {
        $space = RaceAnalysisService::drawSpace($this->race([2]));

        $this->assertSame([1, 3], array_keys($space));
        $this->assertSame('Box 2 on its inside (its left) is empty: room to move towards the rail on the left-handed turn.', $space['3']);
        $this->assertSame('Box 2 on its outside (its right) is empty: less crowding from that side.', $space['1']);
    }

    public function testRightHandedSwapsTheSideNotTheRunner(): void
    {
        $space = RaceAnalysisService::drawSpace($this->race([2], 'right-handed (clockwise)'));

        $this->assertStringContainsString('inside (its right)', $space['3']);
        $this->assertStringContainsString('outside (its left)', $space['1']);
    }

    public function testRoomOnBothSidesAndUnknownDirection(): void
    {
        $space = RaceAnalysisService::drawSpace($this->race([3, 5], ''));

        $this->assertSame('Box 3 on its inside is empty: room to move towards the rail. Box 5 on its outside is empty: less crowding from that side.', $space['4']);
    }

    public function testBoxTakenByAReserveIsNotEmpty(): void
    {
        $race              = $this->race([2]);
        $race['runners'][] = ['number' => 9, 'name' => 'Reserve', 'barrier' => 2, 'scratched' => false];

        $this->assertSame([], RaceAnalysisService::drawSpace($race));
    }

    public function testOnlyGreyhoundsAndOnlyWithScratchings(): void
    {
        $this->assertSame([], RaceAnalysisService::drawSpace($this->race([2], discipline: 'T')));
        $this->assertSame([], RaceAnalysisService::drawSpace($this->race([2], discipline: 'H')));
        $this->assertSame([], RaceAnalysisService::drawSpace($this->race([])));
    }

    public function testTheAiSeesItOnTheRunner(): void
    {
        $runners = array_column((new RaceAnalysisService())->raceContext($this->race([2]))['runners'], null, 'number');

        $this->assertStringContainsString('room to move towards the rail', $runners[3]['draw_space']);
        $this->assertArrayNotHasKey('draw_space', $runners[2]);
        $this->assertArrayNotHasKey('draw_space', $runners[5]);
    }
}
