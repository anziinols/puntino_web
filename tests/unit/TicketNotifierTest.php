<?php

use App\Database\Migrations\AddBankersToRaceTickets;
use App\Database\Migrations\CreatePushTables;
use App\Database\Migrations\CreateRaceTickets;
use App\Libraries\ExoticChances;
use App\Libraries\RacingFeeds;
use App\Libraries\TicketNotifier;
use App\Libraries\TicketService;
use App\Libraries\WebPush;
use App\Models\PushSubscriptionModel;
use App\Models\RaceTicketModel;
use App\Models\TicketAlertModel;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Who is told what about a race, and the background check, on an in-memory database made by the real migrations. Neither the
 * feed nor a push service is ever asked.
 *
 * @internal
 */
final class TicketNotifierTest extends CIUnitTestCase
{
    /** As in TicketServiceTest: a strong race with two bankers, a race with a banker and no strong bet, and one with neither. */
    private const STRONG = [1 => 1.6, 2 => 3.2, 3 => 9.0, 4 => 21.0, 5 => 34.0];
    private const BANKER = [1 => 1.5, 2 => 9.0, 3 => 9.5, 4 => 10.0, 5 => 11.0, 6 => 12.0, 7 => 13.0];
    private const WEAK   = [1 => 6.0, 2 => 6.5, 3 => 7.0, 4 => 7.5, 5 => 8.0, 6 => 8.5, 7 => 9.0, 8 => 9.5];

    /** A banker and no strong bet, not even with six pairs: too many others with the same chance. */
    private const ALONE = [1 => 1.4, 2 => 21.0, 3 => 21.5, 4 => 22.0, 5 => 22.5, 6 => 23.0, 7 => 23.5, 8 => 24.0, 9 => 24.5, 10 => 25.0, 11 => 25.5, 12 => 26.0];

    /** @var list<array{0: string, 1: array, 2: int}> endpoint, message and seconds to keep it */
    private array $sent = [];

    /** What the push service answers. */
    private string $answer = 'sent';

    protected function setUp(): void
    {
        parent::setUp();
        config('Puntino')->ticketAlerts = true;
        foreach (['2026-12-27-000025_CreateRaceTickets', '2026-12-27-000026_AddBankersToRaceTickets', '2026-12-28-000030_CreatePushTables'] as $file) {
            require_once APPPATH . "Database/Migrations/{$file}.php";
        }
        (new CreateRaceTickets())->up();
        (new AddBankersToRaceTickets())->up();
        (new CreatePushTables())->up();

        $forge = Config\Database::forge();
        $forge->addField(['id' => ['type' => 'CHAR', 'constraint' => 26], 'is_active' => ['type' => 'INT'], 'deleted_at' => ['type' => 'DATETIME', 'null' => true]]);
        $forge->createTable('users');
        db_connect()->table('users')->insertBatch([
            ['id' => 'active', 'is_active' => 1, 'deleted_at' => null],
            ['id' => 'blocked', 'is_active' => 0, 'deleted_at' => null],
            ['id' => 'deleted', 'is_active' => 1, 'deleted_at' => '2026-12-01 00:00:00'],
        ]);
        cache()->delete('tickets_watch_races');
    }

    protected function tearDown(): void
    {
        config('Puntino')->ticketAlerts = false;
        cache()->delete('tickets_watch_races');
        Config\Database::forge()->dropTable('users');
        (new CreatePushTables())->down();
        (new CreateRaceTickets())->down();
        parent::tearDown();
    }

    private static function race(array $odds, int $start, string $status = 'Open'): array
    {
        return ['discipline' => 'G', 'meeting' => 'Sandown', 'title' => 'R5 Cup', 'start' => gmdate('c', $start), 'status' => $status, 'dividends' => [],
            'runners' => array_map(static fn ($n, $o) => ['number' => $n, 'name' => "Runner {$n}", 'odds' => $o, 'scratched' => false, 'position' => null], array_keys($odds), $odds)];
    }

    private function device(string $endpoint, array $choices = []): void
    {
        (new PushSubscriptionModel())->keep($choices + ['user_id' => 'active', 'endpoint' => $endpoint, 'p256dh' => 'p', 'auth' => 'a', 'bar' => 70, 'bets' => 24, 'types' => 'TGH']);
    }

    private function notifier(): TicketNotifier
    {
        $push = $this->createStub(WebPush::class);
        $push->method('send')->willReturnCallback(function ($device, $message, $ttl) {
            $this->sent[] = [$device['endpoint'], $message, $ttl];

            return $this->answer;
        });

        return new TicketNotifier($push, new PushSubscriptionModel(), new TicketAlertModel());
    }

    private function tell(array $odds, string $id = 'race-1'): int
    {
        $race = self::race($odds, time() + 90);

        return $this->notifier()->race($id, $race, ExoticChances::forRace($race));
    }

    public function testTellsOnceAboutBankersAndStrongTickets(): void
    {
        $this->device('phone');

        $this->assertSame(1, $this->tell(self::STRONG));
        $this->assertSame(0, $this->tell(self::STRONG)); // another page, or the background check, reads the race again
        $this->assertSame(1, $this->tell(self::STRONG, 'race-2'));

        [, $message, $ttl] = $this->sent[0];
        $this->assertSame('Sandown R5 · Greyhound', $message['title']);
        $this->assertSame('dashboard', $message['url']);
        $this->assertMatchesRegularExpression('#^Bankers 1 \(\d+%\), 2 \(\d+%\)\nStrong quinella \d+%: 1-2, 1-3, 1-4\nStrong trifecta \d+%: \S.*$#', $message['body']);
        $this->assertEqualsWithDelta(90 + 180, $ttl, 2);
    }

    public function testWithTheBiggestSizeTheTicketsGrowWithTheRace(): void
    {
        $this->device('phone', ['bets' => 60]);

        $this->tell(self::BANKER); // 45% with three pairs and 46% with 24 bets, 82% with six and 73% with 60
        $this->assertMatchesRegularExpression('#^Banker 1 \(\d+%\)\nStrong quinella 82%: 1-2(, \d-\d){5}\nStrong trifecta 73%: 1-2 / 1-2-3-4-5-6-7 / 1-2-3-4-5-6-7$#', $this->sent[0][1]['body']);

        $this->tell(self::STRONG, 'race-2'); // 79% with three pairs, 71% with 12 bets: enough
        $this->assertMatchesRegularExpression('#\nStrong quinella 79%: 1-2, 1-3, 1-4\nStrong trifecta 71%: #', $this->sent[1][1]['body']);
    }

    public function testNothingIsSentWhileTheyArePausedAndTheDeviceStays(): void
    {
        $this->device('phone');
        config('Puntino')->ticketAlerts = false;
        $this->assertSame(0, $this->tell(self::STRONG));

        config('Puntino')->ticketAlerts = true;
        $this->assertSame(1, $this->tell(self::STRONG)); // not noted as told while they were paused
    }

    public function testABankerAloneOpensTheBankersAndAWeakRaceSaysNothing(): void
    {
        $this->device('phone');

        $this->assertSame(0, $this->tell(self::WEAK));
        $this->assertSame(1, $this->tell(self::ALONE));
        $this->assertSame('dashboard?view=bankers', $this->sent[0][1]['url']);
        $this->assertStringNotContainsString('Strong', $this->sent[0][1]['body']);
        $this->assertSame(1, $this->tell(self::STRONG)); // the same race became strong: told again, with everything
        $this->assertStringContainsString('Banker', $this->sent[1][1]['body']);
    }

    public function testEachDeviceGoesByItsOwnChoicesAndItsUser(): void
    {
        $this->device('other types', ['types' => 'TH']);
        $this->device('no types', ['types' => '']);
        $this->device('blocked user', ['user_id' => 'blocked']);
        $this->device('deleted user', ['user_id' => 'deleted']);
        $this->device('phone');
        $this->device('phone', ['bar' => 60]); // the same device with another choice

        $this->tell(self::STRONG);
        $this->assertSame(['phone'], array_column($this->sent, 0));
        $this->assertSame(60, (int) (new PushSubscriptionModel())->ofUser('active', 'phone')['bar']);
        $this->assertNull((new PushSubscriptionModel())->ofUser('blocked', 'phone'));
    }

    public function testAFailedMessageIsTriedAgainAndADeviceThatIsGoneIsForgotten(): void
    {
        $this->device('phone');

        $this->answer = 'failed';
        $this->assertSame(0, $this->tell(self::STRONG));
        $this->answer = 'sent';
        $this->assertSame(1, $this->tell(self::STRONG));

        $this->answer = 'gone';
        $this->tell(self::STRONG, 'race-2');
        $this->assertSame(0, (new PushSubscriptionModel())->countAllResults());
    }

    public function testWithoutItsTablesNothingIsSentAndNothingFails(): void
    {
        (new CreatePushTables())->down();
        $this->assertSame(0, $this->tell(self::STRONG));
        (new CreatePushTables())->up();
    }

    public function testTheBackgroundCheckSavesAndTellsOnlyRacesAboutToStart(): void
    {
        $this->device('phone');
        $starts = ['soon' => 100, 'running late' => -200, 'closed' => 60, 'later' => 900, 'long gone' => -900];
        $asked  = [];
        $feeds  = $this->createStub(RacingFeeds::class);
        $feeds->method('ladbrokesMeetingsAround')->willReturnCallback(static fn ($hours, $type) => $type === 'T'
            ? throw new RuntimeException('down') // one list fails: the others are still used
            : ['meetings' => $type !== 'G' ? [] : [['date' => date('Y-m-d'), 'races' => array_map(static fn ($id, $s) => ['id' => $id, 'start' => gmdate('c', time() + $s)], array_keys($starts), $starts)]]]);
        $feeds->method('ladbrokesRace')->willReturnCallback(static function ($id) use ($starts, &$asked) {
            $asked[] = $id;

            return ['as_of' => gmdate('c'), 'race' => self::race(self::STRONG, time() + $starts[$id], $id === 'closed' ? 'Closed' : 'Open')];
        });

        $did = (new TicketService(new RaceTicketModel(), $feeds))->watch($this->notifier());

        $this->assertSame(['running late', 'closed', 'soon'], $asked);
        $this->assertSame(['races' => 3, 'saved' => 2, 'sent' => 2, 'settled' => 0], $did);
        $this->assertSame(2, (new RaceTicketModel())->countAllResults());
        $this->assertTrue(TicketService::isWatched());
    }
}
