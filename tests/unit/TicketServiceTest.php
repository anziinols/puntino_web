<?php

use App\Database\Migrations\AddBankersToRaceTickets;
use App\Database\Migrations\CreateRaceTickets;
use App\Libraries\DogHistory;
use App\Libraries\ExoticChances;
use App\Libraries\RacingFeeds;
use App\Libraries\TicketService;
use App\Models\RaceTicketModel;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Saving tickets and finding their results, on an in-memory database made by the real migrations. The feed is never asked.
 *
 * @internal
 */
final class TicketServiceTest extends CIUnitTestCase
{
    /** Odds of a strong race with two bankers, of a race with a banker and no strong bet, and of one with neither. */
    private const STRONG = [1 => 1.6, 2 => 3.2, 3 => 9.0, 4 => 21.0, 5 => 34.0];
    private const BANKER = [1 => 1.5, 2 => 9.0, 3 => 9.5, 4 => 10.0, 5 => 11.0, 6 => 12.0, 7 => 13.0];
    private const WEAK   = [1 => 6.0, 2 => 6.5, 3 => 7.0, 4 => 7.5, 5 => 8.0, 6 => 8.5, 7 => 9.0, 8 => 9.5];

    protected function setUp(): void
    {
        parent::setUp();
        require_once APPPATH . 'Database/Migrations/2026-12-27-000025_CreateRaceTickets.php';
        require_once APPPATH . 'Database/Migrations/2026-12-27-000026_AddBankersToRaceTickets.php';
        (new CreateRaceTickets())->up();
        (new AddBankersToRaceTickets())->up();
    }

    protected function tearDown(): void
    {
        (new CreateRaceTickets())->down();
        parent::tearDown();
    }

    /** A race as RacingFeeds gives it. $places = runner number => finishing place. */
    private static function race(array $odds, int $start, string $status = 'Open', array $places = [], array $scratched = [], array $dividends = []): array
    {
        return ['discipline' => 'G', 'country' => 'AUS', 'meeting' => 'Sandown', 'title' => 'R5 Cup', 'start' => gmdate('c', $start), 'status' => $status, 'dividends' => $dividends,
            'runners' => array_map(static fn ($n, $o) => ['number' => $n, 'name' => "Runner {$n}", 'odds' => $o, 'scratched' => in_array($n, $scratched, true), 'position' => $places[$n] ?? null], array_keys($odds), $odds)];
    }

    /** @param array|Throwable $race what the feed gives for every race */
    private function service(mixed $race = []): TicketService
    {
        $feeds = $this->createStub(RacingFeeds::class);
        $feeds->method('ladbrokesRace')->willReturnCallback(static fn () => $race instanceof Throwable ? throw $race : ['race' => $race]);

        return new TicketService(new RaceTicketModel(), $feeds);
    }

    private function save(array $odds, int $start, string $id = 'race-1', string $date = '', int $bar = 70, string $quinella = 'q3', string $trifecta = 't24'): void
    {
        $race = self::race($odds, $start);
        $this->service()->save($id, $race, gmdate('c', $start - 90), ExoticChances::forRace($race), $date, $bar, $quinella, $trifecta);
    }

    private function row(string $id = 'race-1'): ?array
    {
        return (new RaceTicketModel())->where('race_id', $id)->first();
    }

    /** Pretends the next look is due, or the race started longer ago. */
    private function set(array $values): void
    {
        (new RaceTicketModel())->where('race_id', 'race-1')->set($values)->update();
    }

    public function testOnlyOddsOfTheLastTwoMinutesOfAnOpenRaceAreLate(): void
    {
        $race = self::race(self::STRONG, 1_798_340_000);
        $at   = static fn (int $before) => gmdate('c', 1_798_340_000 - $before);

        $this->assertSame([false, true, true, true], array_map(static fn ($s) => TicketService::isLate($race, $at($s)), [151, 150, 60, -240])); // to the nearest minute, and a race that runs late
        $this->assertFalse(TicketService::isLate(['status' => 'Closed'] + $race, $at(60)));
        $this->assertFalse(TicketService::isLate(['start' => null] + $race, $at(60)));
        $this->assertSame([true, false], [TicketService::isLate(self::race(self::STRONG, time() + 60), null), TicketService::isLate(self::race(self::STRONG, time() + 600), null)]); // no time given = now
    }

    public function testSavesWhatThePageShowedWithTheMeetingsOwnDate(): void
    {
        $start = strtotime('2026-12-26 18:12:00 UTC');
        $this->save(self::STRONG, $start, date: '2026-12-27');
        $row     = $this->row();
        $tickets = json_decode($row['tickets'], true);
        $shown   = ExoticChances::forRace(self::race(self::STRONG, $start));

        $this->assertSame(26, strlen($row['id']));
        $this->assertSame(['2026-12-27', '2026-12-26 18:12:00', '2026-12-26 18:10:30', '2026-12-26 18:22:00'], [$row['race_date'], $row['race_start'], $row['odds_at'], $row['check_at']]);
        $this->assertSame(['Sandown', 'R5 Cup', 'G'], [$row['meeting'], $row['race_title'], $row['discipline']]);
        $this->assertEquals([5, 1, 1, null], [$row['field'], $row['quinella_strong'], $row['trifecta_strong'], $row['status']]);
        $this->assertEquals(self::STRONG, json_decode($row['odds'], true));
        $this->assertSame(array_column($shown['quinella']['pairs'], 'runners'), array_column($tickets['quinella'], 'runners'));
        $this->assertSame(array_column($shown['trifecta']['tickets'], 'places'), array_column($tickets['trifecta'], 'places'));
        $this->assertSame([ExoticChances::TRIFECTA_BETS, 5], [array_keys($tickets['trifecta']), count($tickets['quinella'])]); // six pairs, but no more than half of the ten
        $this->assertEqualsWithDelta($shown['quinella']['pairs'][0]['chance'], $tickets['quinella'][0]['chance'], .00001);
        $this->assertEquals(2, $row['bankers']);
        $this->assertSame([1, 2], array_column($tickets['bankers'], 'number'));
        $this->assertEqualsWithDelta(array_column($shown['bankers'], 'chance'), array_column($tickets['bankers'], 'chance'), .00001);
        $this->assertSame(['score' => 1, 'mark' => 'normal'], $tickets['fit']); // the race has no facts
        $this->assertSame([[4, 'normal'], [5, 'normal']], array_map(static fn ($x) => [$x['number'], $x['mark']], $tickets['roughies']));
        $this->assertSame('AUS', $tickets['country']);
    }

    public function testTheRoughiesAreSavedWithTheTicketAndTheirSigns(): void
    {
        $race = self::race(self::BANKER, time() + 60);
        foreach ($race['runners'] as &$r) {
            $r['form'] = ['7777', '7777', '7777', '777x', '2327', '7777', '7777'][$r['number'] - 1];
        }
        unset($r);
        $shown = ExoticChances::forRace($race);
        $this->service()->save('race-1', $race, null, $shown, '');
        ['roughies' => $saved, 'outside' => $outside] = json_decode($this->row()['tickets'], true);

        $this->assertSame([[5, 'good', ['many 2nds and 3rds'], []], [4, 'poor', [], ['3 runs or fewer', 'first run after a break']]],
            array_map(static fn ($x) => [$x['number'], $x['mark'], $x['for'], $x['against']], $saved));
        $rounded = static fn (array $x) => ['chance' => round($x['chance'], 5), 'said' => round($x['said'], 5)] + $x;
        $this->assertEquals(array_map($rounded, $shown['roughies']), $saved);

        // And with them the chances that the first three places go to none of them nor the first 3, here to 6 or 7, and what the card says of those
        $chances = static fn (array $outside) => [$outside['any'], ...array_merge(...array_map(static fn ($p) => [$p['chance'], ...array_column($p['runners'], 'chance')], $outside['places']))];
        $this->assertSame([[6, 7], [6, 7], [6, 7]], array_map(static fn ($p) => array_column($p['runners'], 'number'), $outside['places']));
        $this->assertSame(array_map(static fn ($p) => round($p, 5), $chances($shown['outside'])), $chances($outside));
        $this->assertSame([6, 7], array_column($outside['runners'], 'number'));
        $this->assertEquals(array_map($rounded, $shown['outside']['runners']), $outside['runners']);
    }

    public function testOurOwnThreeAreSavedWithTheTicketAndNeverCostOne(): void
    {
        $race = self::race(self::STRONG, time() + 60);
        $own  = ['chance' => .2702549, 'runners' => [['number' => 2, 'chance' => .7513642, 'said' => .6681912, 'new' => true, 'for' => ['steady times'], 'against' => []]], 'out' => [['number' => 1, 'against' => ['steady times']]], 'push' => [1 => -.2315, 2 => .3306]];
        $with = function (mixed $gives): TicketService {
            $dogs = $this->createStub(DogHistory::class);
            $dogs->method('ownThree')->willReturnCallback(static fn () => $gives instanceof Throwable ? throw $gives : $gives);

            return new TicketService(new RaceTicketModel(), $this->createStub(RacingFeeds::class), $dogs);
        };

        $tickets = $with($own)->tickets($race);
        $this->assertSame(['picks' => true] + $own, $tickets['own']);
        $this->assertEquals(ExoticChances::forRace(['push' => $own['push']] + $race), array_diff_key($tickets, ['own' => 0])); // every pick goes by them
        $with($own)->save('race-1', $race, null, $tickets, '');
        $this->assertEquals(['picks' => true, 'chance' => .27025, 'runners' => [['number' => 2, 'chance' => .75136, 'said' => .66819, 'new' => true, 'for' => ['steady times'], 'against' => []]], 'out' => [['number' => 1, 'against' => ['steady times']]], 'push' => ['1' => -.2315, '2' => .3306]],
            json_decode($this->row()['tickets'], true)['own']);

        config('Puntino')->ownPicks = false; // back to the odds alone, with our own 3 beside them
        $this->assertEquals(ExoticChances::forRace($race) + ['own' => ['picks' => false] + $own], $with($own)->tickets($race));
        config('Puntino')->ownPicks = true;
        $this->assertEquals(ExoticChances::forRace($race), $with(null)->tickets($race)); // no UK greyhounds
        $this->assertEquals(ExoticChances::forRace($race), $with(new RuntimeException('no such table'))->tickets($race));
        $this->assertNull($with($own)->tickets(self::race([1 => 1.6, 2 => 3.2], time() + 60))); // too few runners
    }

    public function testTheFitOfTheFirst3IsSavedWithTheTicket(): void
    {
        $race = self::race(self::STRONG, time() + 60);
        foreach ($race['runners'] as &$r) {
            $r['form'] = $r['number'] <= 3 ? '2323' : '7x';
        }
        unset($r);
        $shown = ExoticChances::forRace($race);
        $this->service()->save('race-1', $race, null, $shown, '');

        $this->assertSame('good', $shown['fit']['mark']);
        $this->assertSame(['score' => round($shown['fit']['score'], 3), 'mark' => 'good'], json_decode($this->row()['tickets'], true)['fit']);
    }

    public function testADateThatCannotBeTheRacesIsReplacedByItsStart(): void
    {
        foreach (['', 'nonsense', '2026-12-20', '2027-12-26', "2026-12-26'; --"] as $i => $date) {
            $this->save(self::WEAK, strtotime('2026-12-26 18:12:00 UTC'), "race-{$i}", $date);
            $this->assertSame('2026-12-26', $this->row("race-{$i}")['race_date'], $date);
        }
    }

    public function testTheFirstTicketStaysUnlessItWasNotStrongAndTheNewOneIs(): void
    {
        $start = time() + 60;
        $field = fn () => (int) $this->row()['field'];
        $other = [6 => 51.0] + self::STRONG;

        $this->save(self::WEAK, $start);
        $this->save(array_slice(self::WEAK, 0, 7, true), $start);
        $this->assertSame(8, $field()); // neither is strong: the first stays

        $id = $this->row()['id'];
        $this->save(self::STRONG, $start);
        $this->assertSame([5, $id], [$field(), $this->row()['id']]); // the page says Ready now

        $this->save($other, $start);
        $this->save(self::WEAK, $start);
        $this->assertSame(5, $field()); // what it first said Ready for is the record
        $this->assertSame(1, (new RaceTicketModel())->countAllResults());
    }

    public function testTheBarAndTheTicketsChosenOnThePageDecideWhatItCalledStrong(): void
    {
        $start = time() + 60;
        $flags = fn (string $id = 'race-1') => array_map('intval', [$this->row($id)['quinella_strong'], $this->row($id)['trifecta_strong']]);

        // Three pairs have 79% together, five 93%; the trifectas of up to 6, 12 and 24 bets 51%, 71% and 89%
        foreach ([[60, 'q3', 't24', [1, 1]], [70, 'q3', 't12', [1, 1]], [70, 'q3', 't6', [1, 0]], [80, 'q3', 't24', [0, 1]], [80, 'q3', 't12', [0, 0]], [80, 'q6', 't12', [1, 0]], [80, 'qgrow', 'tgrow', [1, 1]]] as [$bar, $quinella, $trifecta, $strong]) {
            $this->save(self::STRONG, $start, $id = "at-{$bar}-{$quinella}-{$trifecta}", '', $bar, $quinella, $trifecta);
            $this->assertSame($strong, $flags($id), $id);
        }

        $this->save(self::STRONG, $start, bar: 80, trifecta: 't12');
        $this->assertSame([0, 0], $flags());
        $this->save([6 => 51.0] + self::STRONG, $start, bar: 60); // a page with a lower bar calls it strong
        $this->assertSame([[1, 1], 6], [$flags(), (int) $this->row()['field']]);
    }

    public function testWithoutAChoiceTheTicketsGrowWithTheRace(): void
    {
        $race = self::race(self::BANKER, time() + 60); // 45% with three pairs and 46% with 24 bets, 82% with six and 73% with 60
        $this->service()->save('race-1', $race, null, ExoticChances::forRace($race), '');

        $this->assertEquals([1, 1], [$this->row()['quinella_strong'], $this->row()['trifecta_strong']]);
    }

    public function testTheSavedTicketsOfARaceComeWithTheirResult(): void
    {
        $start = time() - 5 * MINUTE; // too early for the background check
        $this->assertNull($this->service()->saved('race-1')); // none were saved
        $this->save(self::STRONG, $start);

        $row = $this->service(self::race(self::STRONG, $start, 'Interim', [1 => 1, 2 => 2, 4 => 3]))->saved('race-1');
        $this->assertSame([null, null], [$row['status'], $row['result']]); // not final yet
        $this->assertNull($this->service(new RuntimeException('no answer', 502))->saved('race-1')['status']);

        $row = $this->service(self::race(self::STRONG, $start, 'Final', [2 => 1, 1 => 2, 4 => 3]))->saved('race-1');
        $this->assertSame(['resulted', [2 => 1, 1 => 2, 4 => 3]], [$row['status'], json_decode($row['result'], true)['places']]);
        $this->assertSame('resulted', $this->service(new RuntimeException('no answer', 502))->saved('race-1')['status']); // known now

        $paid = self::race(self::STRONG, $start, 'Final', [2 => 1, 1 => 2, 4 => 3], [], [['label' => 'Quinella (NSW)', 'runners' => '2-1', 'amount' => '$2.40']]);
        $this->assertSame('{"quinella":{"1-2":2.4}}', $this->service($paid)->saved('race-1')['dividends']); // these can come later
        $feeds = $this->createMock(RacingFeeds::class);
        $feeds->expects($this->never())->method('ladbrokesRace');
        $this->assertSame('resulted', (new TicketService(new RaceTicketModel(), $feeds))->saved('race-1')['status']); // nothing is missing
    }

    public function testRacesSavedBeforeTheBiggerTicketsComeWithThem(): void
    {
        $this->save(self::BANKER, time() + 60);
        $all = json_decode($this->row()['tickets'], true);
        $old = ['quinella' => array_slice($all['quinella'], 0, 3), 'trifecta' => array_diff_key($all['trifecta'], [60 => 0])] + $all;
        $this->set(['tickets' => json_encode($old)]);
        $now = json_decode((new RaceTicketModel())->saved([])[0]['tickets'], true);

        $this->assertCount(6, $now['quinella']);
        $this->assertSame(array_column($all['trifecta'], 'places'), array_column($now['trifecta'], 'places'));
        $this->assertEqualsWithDelta($all['trifecta'][60]['chance'], $now['trifecta'][60]['chance'], .00001);
        $this->assertEquals($old, json_decode($this->row()['tickets'], true)); // only read: the table keeps what was saved
    }

    public function testABankerIsKeptButNeverInPlaceOfAStrongBet(): void
    {
        $start = time() + 60;
        $saved = fn () => array_map('intval', [$this->row()['field'], $this->row()['quinella_strong'], $this->row()['bankers']]);

        $this->save(self::WEAK, $start);
        $this->save(self::BANKER, $start);
        $this->assertSame([7, 0, 1], $saved()); // the page says Ready now

        $this->save([8 => 51.0] + self::BANKER, $start);
        $this->save(self::WEAK, $start);
        $this->assertSame([7, 0, 1], $saved()); // the first banker stays

        $this->save(self::STRONG, $start);
        $this->assertSame([5, 1, 2], $saved()); // a strong bet that comes later is still recorded, with the bankers of that moment

        $this->save(self::BANKER, $start);
        $this->assertSame([5, 1, 2], $saved());
    }

    public function testNothingIsReplacedOnceTheRaceHasAResult(): void
    {
        $this->save(self::WEAK, time() - 700);
        $this->service(self::race(self::WEAK, time() - 700, 'Final', [1 => 1, 2 => 2, 3 => 3]))->settle();
        $this->save(self::STRONG, time() - 700);

        $this->assertEquals([8, 0, 'resulted'], [$this->row()['field'], $this->row()['quinella_strong'], $this->row()['status']]);
    }

    public function testAResultIsTakenOnlyWhenItIsFinal(): void
    {
        $start = time() - 599;
        $this->save(self::STRONG, $start);
        $this->assertSame(['checked' => 0, 'settled' => 0, 'remaining' => 0], $this->service()->settle()); // not ten minutes ago yet

        $this->set(['check_at' => date('Y-m-d H:i:s')]);
        $this->assertSame(['checked' => 1, 'settled' => 0, 'remaining' => 0], $this->service(self::race(self::STRONG, $start, 'Interim', [2 => 1, 1 => 2, 3 => 3]))->settle());
        $this->assertNull($this->row()['status']);
        $this->assertEqualsWithDelta(time() + 600, strtotime($this->row()['check_at']), 3);

        $this->set(['check_at' => date('Y-m-d H:i:s')]);
        $this->service(self::race(self::STRONG, $start, 'Final', [2 => 1, 1 => 2]))->settle(); // final, but two places are not enough
        $this->assertNull($this->row()['status']);

        $this->set(['check_at' => date('Y-m-d H:i:s')]);
        $this->assertSame(1, $this->service(self::race(self::STRONG, $start, 'Final', [5 => 4, 2 => 1, 1 => 2, 3 => 3], [], [
            ['label' => 'Quinella (NSW)', 'runners' => '2-1', 'amount' => '$2.40'], ['label' => 'Quinella (VIC)', 'runners' => '1-2', 'amount' => '$2.70'],
            ['label' => 'Trifecta (NSW)', 'runners' => '2-1-3', 'amount' => '$1,234.50'], ['label' => 'Tote Win (NSW)', 'runners' => '2', 'amount' => '$3.00'],
            ['label' => 'First Four (NSW)', 'runners' => '2-1-3-5', 'amount' => '$99.00'], ['label' => 'Trifecta (QLD)', 'runners' => '2-1-3', 'amount' => '$0.00'],
        ]))->settle()['settled']);
        $row = $this->row();
        $this->assertSame(['resulted', null], [$row['status'], $row['check_at']]);
        $this->assertSame(['places' => [2 => 1, 1 => 2, 3 => 3, 5 => 4], 'scratched' => []], json_decode($row['result'], true));
        $this->assertSame(['quinella' => ['1-2' => 2.55], 'trifecta' => ['2-1-3' => 1234.5]], json_decode($row['dividends'], true)); // the average of the totes that paid
    }

    public function testMissingDividendsAreLookedForUntilHalfADayAfterTheRace(): void
    {
        $start = time() - 1200;
        $final = static fn (array $dividends = []) => self::race(self::STRONG, $start, 'Final', [2 => 1, 1 => 2, 3 => 3], [], $dividends);
        $this->save(self::STRONG, $start);

        $this->assertSame(1, $this->service($final())->settle()['settled']);
        $this->assertSame(['resulted', null], [$this->row()['status'], $this->row()['dividends']]);
        $this->assertEqualsWithDelta(time() + 1200, strtotime($this->row()['check_at']), 3); // when the race is twice as long ago

        $this->set(['check_at' => date('Y-m-d H:i:s')]);
        $this->assertSame(0, $this->service(new RuntimeException('feed down'))->settle()['settled']);
        $this->assertSame('resulted', $this->row()['status']); // what is known stays

        $this->set(['check_at' => date('Y-m-d H:i:s')]);
        $this->assertSame(1, $this->service($final([['label' => 'Quinella (NSW)', 'runners' => '2-1', 'amount' => '$2.40']]))->settle()['settled']);
        $this->assertSame(['{"quinella":{"1-2":2.4}}', null], [$this->row()['dividends'], $this->row()['check_at']]);

        $this->set(['check_at' => date('Y-m-d H:i:s'), 'dividends' => null, 'race_start' => date('Y-m-d H:i:s', time() - 12 * HOUR)]);
        $this->assertSame(0, $this->service($final())->settle()['settled']);
        $this->assertNull($this->row()['check_at']); // there will be none
    }

    public function testAbandonedAndLostRacesAreClosed(): void
    {
        $this->save(self::STRONG, time() - 700);
        $this->assertSame(1, $this->service(self::race(self::STRONG, time() - 700, 'Abandoned'))->settle()['settled']);
        $this->assertSame(['abandoned', null, null], [$this->row()['status'], $this->row()['result'], $this->row()['check_at']]);

        foreach ([[13 * DAY, null], [15 * DAY, 'unavailable']] as [$ago, $status]) {
            $this->set(['status' => null, 'check_at' => date('Y-m-d H:i:s'), 'race_start' => date('Y-m-d H:i:s', time() - $ago)]);
            $this->service(new RuntimeException('HTTP 404'))->settle();
            $this->assertSame([$status, $status === null], [$this->row()['status'], $this->row()['check_at'] !== null]);
        }
    }

    public function testOnlyRunnersLostAfterTheTicketWasSavedAreNoted(): void
    {
        $start = time() - 700;
        $this->save([5 => 34.0, 1 => 1.6, 2 => 3.2, 3 => 9.0, 4 => 21.0], $start); // 6 was out before
        $this->service(self::race(self::STRONG + [6 => 5.0], $start, 'Final', [2 => 1, 1 => 2, 3 => 3], [4, 6]))->settle();

        $this->assertSame([4], json_decode($this->row()['result'], true)['scratched']);
    }

    public function testLooksUpAFewAtATimeTheLongestDueFirst(): void
    {
        foreach ([800, 1000, 900] as $i => $ago) {
            $this->save(self::STRONG, time() - $ago, "race-{$i}");
        }
        $service = $this->service(self::race(self::STRONG, time() - 900, 'Final', [2 => 1, 1 => 2, 3 => 3]));

        $this->assertSame(['checked' => 2, 'settled' => 2, 'remaining' => 1], $service->settle(2));
        $this->assertSame([null, 'resulted', 'resulted'], [$this->row('race-0')['status'], $this->row('race-1')['status'], $this->row('race-2')['status']]);
    }

    public function testTheResultsPageGetsTheRacesItAsksFor(): void
    {
        $model = new RaceTicketModel();
        $this->save(self::STRONG, strtotime('2026-12-25 03:00:00 UTC'), 'strong');
        $this->save(self::WEAK, strtotime('2026-12-26 03:00:00 UTC'), 'weak');
        $this->save(self::BANKER, strtotime('2026-12-24 03:00:00 UTC'), 'banker');
        $model->builder()->where('race_id', 'weak')->update(['discipline' => 'T']);
        $ids = static fn (array $f) => array_column($model->saved($f), 'race_id');

        $this->assertSame(['weak', 'strong', 'banker'], $ids(['discipline' => '', 'from' => '', 'to' => '']));
        $this->assertSame([['weak'], ['strong', 'banker']], [$ids(['discipline' => 'T']), $ids(['discipline' => 'G'])]);
        $this->assertSame([['weak'], ['strong', 'banker']], [$ids(['from' => '2026-12-26']), $ids(['to' => '2026-12-25'])]);
    }
}
