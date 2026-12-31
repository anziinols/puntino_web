<?php

use App\Database\Migrations\CreateDogRuns;
use App\Libraries\DogHistory;
use App\Libraries\ExoticChances;
use App\Libraries\RacingFeeds;
use App\Models\DogRunModel;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The runs of the UK greyhounds, on an in-memory database made by the real migration. Their board is never asked.
 *
 * @internal
 */
final class DogHistoryTest extends CIUnitTestCase
{
    private DogRunModel $runs;

    /** @var list<string> the days the board was asked for */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        require_once APPPATH . 'Database/Migrations/2026-12-31-000031_CreateDogRuns.php';
        (new CreateDogRuns())->up();
        db_connect()->resetDataCache();
        $this->runs = new DogRunModel();
    }

    protected function tearDown(): void
    {
        (new CreateDogRuns())->down();
        db_connect()->resetDataCache();
        parent::tearDown();
    }

    /** @param array<string, list<array>|Throwable> $days what the board has for each day; nothing for the others */
    private function history(array $days = []): DogHistory
    {
        $feeds = $this->createStub(RacingFeeds::class);
        $feeds->method('dogMeetings')->willReturnCallback(function (string $day) use ($days) {
            $this->asked[] = $day;
            $found         = $days[$day] ?? [];

            return $found instanceof Throwable ? throw $found : $found;
        });

        return new DogHistory($this->runs, $feeds);
    }

    /** A dog of a race, as the board gives it. */
    private static function dog(int $trap, string $name, ?int $place, float $odds = 4.0, float $split = 4.0, float $run = 28.0, float $adjusted = 28.0, string $comment = 'EP,Ld'): array
    {
        return $place === null ? ['trapNumber' => (string) $trap, 'dogId' => 1, 'dogName' => $name, 'resultPosition' => null] // withdrawn
            : ['trapNumber' => (string) $trap, 'dogId' => 1, 'dogName' => $name, 'resultPosition' => $place, 'resultPriceNumerator' => $odds - 1, 'resultPriceDenominator' => 1,
                'resultSectionalTime' => (string) $split, 'resultRunTime' => (string) $run, 'resultAdjustedTime' => (string) $adjusted, 'resultComment' => $comment];
    }

    /** One meeting with one race. */
    private static function meeting(int $race, string $day, array $dogs, array $more = [], string $track = 'Central Park'): array
    {
        return [['trackName' => $track, 'races' => [$more + ['raceId' => $race, 'raceDate' => date('d/m/Y', strtotime($day)), 'raceDistance' => 480, 'raceType' => 'Flat', 'raceHandicap' => false, 'traps' => $dogs]]]];
    }

    /** Five dogs, A to E, that finish in this order. */
    private static function five(array $places = [1, 2, 3, 4, 5], array $odds = [2.5, 4.0, 5.0, 6.0, 12.0]): array
    {
        return array_map(static fn ($i) => self::dog($i + 1, "Dog's " . 'ABCDE'[$i], $places[$i], $odds[$i]), range(0, 4));
    }

    /** A race to come, as RacingFeeds gives it, with the same dogs. */
    private static function race(string $start = '2026-12-31T18:00:00+00:00', array $more = []): array
    {
        return $more + ['discipline' => 'G', 'country' => 'UK', 'meeting' => 'Central Park Bags', 'title' => 'R5 480mtrs (A4)', 'distance' => 480, 'start' => $start,
            'runners' => array_map(static fn ($i) => ['number' => $i + 1, 'name' => 'DOGS ' . 'ABCDE'[$i], 'odds' => [2.5, 4.0, 5.0, 6.0, 12.0][$i]], range(0, 4))];
    }

    private function own(array $race): ?array
    {
        return $this->history()->ownThree($race, ExoticChances::forRace($race)['runners']);
    }

    public function testTheDogsThatRanAreKeptWithTheChancesOfTheirOdds(): void
    {
        $dogs    = self::five();
        $dogs[5] = self::dog(6, 'Withdrawn', null);

        $this->assertSame(1, $this->history()->add(self::meeting(77, '2026-12-30', $dogs)));
        $rows = $this->runs->orderBy('trap')->findAll();

        $this->assertSame(['dogsa', 'dogsb', 'dogsc', 'dogsd', 'dogse'], array_column($rows, 'dog'));
        $this->assertEquals(['77', '2026-12-30', 'centralpark', 480, 1, 1, 2.5, 4, 28, 28], array_map(static fn ($k) => $rows[0][$k], ['race_id', 'race_date', 'track', 'distance', 'trap', 'position', 'odds', 'split', 'run', 'adjusted']));
        $this->assertEqualsWithDelta([.769, .6682, .6133, .5662, .3833], array_map('floatval', array_column($rows, 'said')), .0001); // three in all
        $this->assertSame([null, null], [$rows[0]['speed'], $rows[0]['style']]); // what is usual here is not known yet
        $this->assertSame(26, strlen($rows[0]['id']));

        $this->history()->add(self::meeting(77, '2026-12-30', $dogs)); // once more
        $this->assertSame(5, $this->runs->countAllResults());
    }

    public function testOnlyFlatRacesThatWereRunCount(): void
    {
        foreach ([['raceType' => 'Hurdles'], ['raceHandicap' => true], ['raceDistance' => null], ['traps' => []]] as $i => $more) {
            $this->assertSame(0, $this->history()->add(self::meeting($i + 1, '2026-12-30', self::five(), $more)));
        }
        $void = array_map(static fn ($d) => ['resultComment' => '(NoRace)'] + $d, self::five());
        $this->assertSame(0, $this->history()->add(self::meeting(9, '2026-12-30', $void)));
        $this->assertSame(0, $this->runs->countAllResults());
    }

    public function testWithoutEveryPriceOrAClearResultTheOddsSayNothing(): void
    {
        $noPrice = self::five();
        unset($noPrice[2]['resultPriceNumerator'], $noPrice[2]['resultPriceDenominator']);
        $this->history()->add(self::meeting(1, '2026-12-28', $noPrice));
        $this->history()->add(self::meeting(2, '2026-12-29', self::five([1, 2, 2, 4, 5]))); // a dead heat
        $this->history()->add(self::meeting(3, '2026-12-30', array_slice(self::five(), 0, 4))); // too few for a ticket

        $this->assertSame([null], array_values(array_unique(array_column($this->runs->findAll(), 'said'))));
        $this->assertSame([], $this->runs->traps('centralpark', 480, '2026-12-31'));
    }

    public function testTimesAreSetAgainstWhatWasUsualInTheSixMonthsBefore(): void
    {
        $history = $this->history();
        foreach (range(1, 8) as $i) { // 40 times: the split is usually 4.00 and the race 28.00
            $history->add(self::meeting($i, "2026-11-0{$i}", self::five()));
        }
        $history->add(self::meeting(20, '2026-11-20', [self::dog(1, 'Same Month', 1, split: 3.9)]));
        $this->history()->add(self::meeting(21, '2026-12-20', [
            self::dog(1, 'Fast Start', 1, split: 3.88, run: 28.0, adjusted: 28.0),       // start +3, the rest of the race 0.12 slower: -0.43
            self::dog(2, 'Strong Finish', 2, split: 4.08, run: 27.8, adjusted: 27.72),   // start -2, the rest 0.28 faster: +1
            self::dog(3, 'Slip', 3, split: 1.2, run: 28.0, adjusted: 14.0),
            self::dog(4, 'No Split', 4, split: 0.0, run: 28.0, adjusted: 28.56),
        ]));
        $this->history()->add(self::meeting(22, '2027-06-20', [self::dog(1, 'Too Late', 1)])); // seven months on nothing is usual any more
        $rows = array_column($this->runs->where('race_id >=', 20)->findAll(), null, 'dog');

        $this->assertSame([null, null], [$rows['samemonth']['speed'], $rows['samemonth']['style']]); // the month itself does not count
        $this->assertEquals([0, -3.43], [$rows['faststart']['speed'], $rows['faststart']['style']]);
        $this->assertEquals([1, 3], [$rows['strongfinish']['speed'], $rows['strongfinish']['style']]);
        $this->assertSame([null, null], [$rows['slip']['speed'], $rows['slip']['style']]);
        $this->assertEquals([-2, null], [$rows['nosplit']['speed'], $rows['nosplit']['style']]);
        $this->assertSame([null, null], [$rows['toolate']['speed'], $rows['toolate']['style']]);
    }

    public function testOurOwnThreeComeFromTheDaysBeforeTheRace(): void
    {
        foreach (['2026-12-20', '2026-12-25', '2026-12-30'] as $i => $day) { // D always runs into second place, C never
            $this->history()->add(self::meeting($i + 1, $day, self::five([1, 3, 5, 2, 4])));
        }
        $own = $this->own(self::race());

        $this->assertSame([1, 2, 4], array_values(array_intersect([1, 2, 3, 4, 5], array_column($own['runners'], 'number'))));
        $this->assertContains('often 2nd or 3rd', array_column($own['runners'], 'for', 'number')[4]);

        $before = $this->own(self::race('2026-12-20T18:00:00+00:00')); // on the first of these days nothing had happened yet
        $this->assertSame([1, 2, 3], array_column($before['runners'], 'number'));
        $this->assertSame([0.0], array_values(array_unique($before['push'])));
    }

    public function testTheTrapCountsOnItsOwnCourse(): void
    {
        foreach (range(1, 9) as $i) { // from trap 4 always first, though nobody bets on it
            $this->history()->add(self::meeting($i, "2026-12-2{$i}", array_map(static fn ($d, $n) => ['dogName' => "Other {$i} {$n}"] + $d, self::five([2, 3, 4, 1, 5]), ['V', 'W', 'X', 'Y', 'Z'])));
        }
        $push = fn (array $more = []) => $this->own(self::race(more: $more))['push'];

        $this->assertGreaterThan(.05, $push()[4]);
        $this->assertEquals($push(), $push(['meeting' => 'The Central Park Am'])); // the feed's other ways to name it
        foreach ([['distance' => 270], ['meeting' => 'Romford']] as $more) {
            $this->assertSame(0.0, $push($more)[4]);
        }
    }

    public function testThereAreNoneForOtherRacesOrWithoutAFreshHistory(): void
    {
        $this->assertNull($this->own(self::race())); // nothing is here yet
        $this->history()->add(self::meeting(1, '2026-12-27', self::five()));

        $this->assertNotNull($this->own(self::race()));
        $this->assertNull($this->own(self::race('2027-01-01T18:00:00+00:00'))); // the last day is five days before
        foreach ([['country' => 'IRE'], ['country' => 'AUS'], ['discipline' => 'H'], ['title' => 'R3 435mtrs (Hcp)'], ['title' => 'R3 Hurdle Final']] as $more) {
            $this->assertNull($this->own(self::race(more: $more)), json_encode($more));
        }

        (new CreateDogRuns())->down();
        db_connect()->resetDataCache();
        $this->assertNull($this->own(self::race())); // the migration has not been run
        $this->assertNull($this->history()->catchUp());
        (new CreateDogRuns())->up();
    }

    public function testTheBackgroundCheckAddsOneDayAtATimeUntilYesterday(): void
    {
        $day     = static fn (int $ago) => gmdate('Y-m-d', time() - 3 * HOUR - $ago * DAY); // the last races of a day end before midnight: three hours later it is complete
        $history = $this->history([$day(3) => self::meeting(3, $day(3), self::five()), $day(1) => self::meeting(1, $day(1), self::five())]); // two days ago nobody ran

        $this->assertNull($history->catchUp()); // without an older day there is nothing to go on from
        $this->assertSame([], $this->asked);

        $this->history()->add(self::meeting(4, $day(4), self::five()));
        $this->assertSame(['day' => $day(3), 'races' => 1], $history->catchUp());
        $this->assertSame(['day' => $day(1), 'races' => 1], $history->catchUp());
        $this->assertNull($history->catchUp()); // up to date
        $this->assertSame([$day(3), $day(2), $day(1)], $this->asked);
    }

    public function testADayThatCannotBeReadIsTriedAgainLater(): void
    {
        $day = static fn (int $ago) => gmdate('Y-m-d', time() - 3 * HOUR - $ago * DAY);
        $this->history()->add(self::meeting(2, $day(2), self::five()));

        try {
            $this->history([$day(1) => new RuntimeException('no answer')])->catchUp();
            $this->fail('It should say that the board did not answer.');
        } catch (RuntimeException $e) {
            $this->assertSame('no answer', $e->getMessage());
        }
        $history = $this->history([$day(1) => self::meeting(1, $day(1), self::five())]);
        $this->assertNull($history->catchUp()); // not every minute
        $this->assertSame([$day(1)], $this->asked);

        cache()->delete('dog_history_tried'); // an hour later
        $this->assertSame(1, $history->catchUp()['races']);

        cache()->clean();
        $this->runs->where('race_date', $day(1))->delete();
        $this->assertNull($this->history()->catchUp()); // no results yet
        $this->assertNotNull(cache('dog_history_tried'));
    }
}
