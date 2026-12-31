<?php

use App\Database\Migrations\CreateDogRuns;
use App\Database\Migrations\CreateDogTrial;
use App\Libraries\DogTrial;
use App\Libraries\TicketStats;
use App\Models\DogRunModel;
use App\Models\DogTrialModel;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Judging our own 3 after the races, on an in-memory database made by the real migrations.
 *
 * @internal
 */
final class DogTrialTest extends CIUnitTestCase
{
    private const ODDS = [1 => 2.4, 2 => 4.0, 3 => 7.0, 4 => 7.5, 5 => 15.0];

    protected function setUp(): void
    {
        parent::setUp();
        require_once APPPATH . 'Database/Migrations/2026-12-31-000031_CreateDogRuns.php';
        require_once APPPATH . 'Database/Migrations/2026-12-31-000032_CreateDogTrial.php';
        (new CreateDogRuns())->up();
        (new CreateDogTrial())->up();
        db_connect()->resetDataCache();
    }

    protected function tearDown(): void
    {
        (new CreateDogTrial())->down();
        (new CreateDogRuns())->down();
        db_connect()->resetDataCache();
        parent::tearDown();
    }

    /** A race of the dogs a to e. $places = trap => finishing place; $said = null: its prices are not all known. */
    private static function ran(int $id, string $day, array $places, ?float $said = .6): void
    {
        (new DogRunModel())->add(array_map(static fn ($trap, $place) => ['race_id' => $id, 'race_date' => $day, 'track' => 'romford', 'distance' => 400, 'trap' => $trap,
            'dog' => 'dog' . 'xabcde'[$trap], 'position' => $place, 'odds' => self::ODDS[$trap], 'said' => $said], array_keys($places), $places));
    }

    /** Dog d always ran into second place before the trial, dog c never into the first three: our own 3 are a, b and d, the odds have a, b and c. */
    private static function history(): void
    {
        foreach (['2026-12-10', '2026-12-18', '2026-12-30'] as $i => $day) {
            self::ran($i + 1, $day, [1 => 1, 2 => 3, 3 => 5, 4 => 2, 5 => 4], null);
        }
    }

    public function testEveryRaceIsJudgedOnceADayAtATime(): void
    {
        $trial = new DogTrial();
        $this->assertNull($trial->catchUp()); // no history

        self::history();
        $this->assertNull($trial->catchUp()); // only days from before the trial

        self::ran(10, '2026-12-31', [1 => 1, 2 => 2, 3 => 4, 4 => 3, 5 => 5]); // ours were right, the odds had two
        self::ran(11, '2026-12-31', [1 => 5, 2 => 1, 3 => 2, 4 => 4, 5 => 3]); // ours had one, the odds two
        self::ran(12, '2027-01-01', [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5], null); // without all its prices
        self::ran(13, '2027-01-02', [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5]);

        $this->assertSame(['day' => '2026-12-31', 'races' => 2], $trial->catchUp());
        $this->assertSame(['day' => '2027-01-02', 'races' => 1], $trial->catchUp()); // the day with nothing to judge is passed over
        $this->assertNull($trial->catchUp());
        $this->assertSame(3, (new DogTrialModel())->countAllResults());

        $first = $trial->totals('', '2026-12-31');
        $this->assertSame(['races' => 2, 'odds' => ['hits' => 0, 'placed' => 4], 'own' => ['hits' => 1, 'placed' => 4]], $first['all']);
        $this->assertSame($first['all'], $first['changed']);
        $this->assertSame([3, 1], [$trial->totals()['all']['races'], $trial->totals('2027-01-01')['all']['races']]);
    }

    public function testOnlyTheDaysBeforeARaceCount(): void
    {
        self::history();
        self::ran(10, '2026-12-31', [1 => 1, 2 => 2, 3 => 4, 4 => 3, 5 => 5]);
        $alone = (new DogTrial())->judge('2026-12-31');

        self::ran(11, '2026-12-31', [1 => 5, 2 => 4, 3 => 1, 4 => 3, 5 => 2]); // the same day
        self::ran(12, '2027-01-05', [1 => 5, 2 => 4, 3 => 1, 4 => 3, 5 => 2]); // and later
        $this->assertSame($alone[0], (new DogTrial())->judge('2026-12-31')[0]);
        $this->assertSame([1, 2, 3], [$alone[0]['changed'], $alone[0]['odds_placed'], $alone[0]['own_placed']]);
        $this->assertGreaterThan(0, $alone[0]['surer']); // our own score had expected dog d
    }

    public function testTheTotalsAreThoseOfTheRacesOneByOne(): void
    {
        self::history();
        self::ran(10, '2026-12-31', [1 => 1, 2 => 2, 3 => 4, 4 => 3, 5 => 5]);
        self::ran(11, '2026-12-31', [1 => 5, 2 => 1, 3 => 2, 4 => 4, 5 => 3]);
        $trial = new DogTrial();
        $surer = array_column($trial->judge('2026-12-31'), 'surer');
        $trial->catchUp();

        $this->assertEqualsWithDelta([array_sum($surer), $surer[0] ** 2 + $surer[1] ** 2], [$trial->totals()['surer'], $trial->totals()['spread']], 1e-8);
        $this->assertSame('few', TicketStats::ownVerdict($trial->totals()));
    }

    public function testWithoutItsTableNothingIsJudged(): void
    {
        self::history();
        self::ran(10, '2026-12-31', [1 => 1, 2 => 2, 3 => 4, 4 => 3, 5 => 5]);
        (new CreateDogTrial())->down();
        db_connect()->resetDataCache();

        $this->assertNull((new DogTrial())->catchUp());
        $this->assertSame(TicketStats::noOwn(), (new DogTrial())->totals());
        (new CreateDogTrial())->up();
    }
}
