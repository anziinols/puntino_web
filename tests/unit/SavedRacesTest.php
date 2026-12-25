<?php

use App\Controllers\SavedRaces;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class SavedRacesTest extends CIUnitTestCase
{
    public function testFiltersKeepOnlyKnownValues(): void
    {
        $get = static fn (array $q) => static fn (string $k) => $q[$k] ?? null;

        $this->assertSame(
            ['search' => 'Taree', 'status' => 'waiting', 'variant' => 'merger', 'discipline' => 'G', 'model' => 'm1', 'from' => '2026-12-01', 'to' => ''],
            SavedRaces::filters($get(['search' => ' Taree ', 'status' => 'waiting', 'variant' => 'merger', 'discipline' => 'G', 'model' => 'm1', 'from' => '2026-12-01', 'to' => '16/12/2026']), ['m1']),
        );
        $this->assertSame(
            ['search' => '', 'status' => '', 'variant' => '', 'discipline' => '', 'model' => '', 'from' => '', 'to' => ''],
            SavedRaces::filters($get(['search' => ['x'], 'status' => 'deleted', 'variant' => 'x', 'discipline' => 'X', 'model' => 'not-mine']), ['m1']),
        );
        $this->assertSame(60, mb_strlen(SavedRaces::filters($get(['search' => str_repeat('a', 99)]), [])['search']));
    }
}
