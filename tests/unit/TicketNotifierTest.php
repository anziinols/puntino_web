<?php

use App\Database\Migrations\CreatePushTables;
use App\Libraries\ExoticChances;
use App\Libraries\TicketNotifier;
use App\Libraries\WebPush;
use App\Models\PushSubscriptionModel;
use App\Models\TicketAlertModel;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Who is told what about a race, on an in-memory database made by the real migration. No push service is ever asked.
 *
 * @internal
 */
final class TicketNotifierTest extends CIUnitTestCase
{
    /** As in TicketServiceTest: a strong race with two bankers, a race with a banker and no strong bet, and one with neither. */
    private const STRONG = [1 => 1.6, 2 => 3.2, 3 => 9.0, 4 => 21.0, 5 => 34.0];
    private const BANKER = [1 => 1.5, 2 => 9.0, 3 => 9.5, 4 => 10.0, 5 => 11.0, 6 => 12.0, 7 => 13.0];
    private const WEAK   = [1 => 6.0, 2 => 6.5, 3 => 7.0, 4 => 7.5, 5 => 8.0, 6 => 8.5, 7 => 9.0, 8 => 9.5];

    /** @var list<array{0: string, 1: array, 2: int}> endpoint, message and seconds to keep it */
    private array $sent = [];

    /** What the push service answers. */
    private string $answer = 'sent';

    protected function setUp(): void
    {
        parent::setUp();
        require_once APPPATH . 'Database/Migrations/2026-12-28-000030_CreatePushTables.php';
        (new CreatePushTables())->up();

        $forge = Config\Database::forge();
        $forge->addField(['id' => ['type' => 'CHAR', 'constraint' => 26], 'is_active' => ['type' => 'INT'], 'deleted_at' => ['type' => 'DATETIME', 'null' => true]]);
        $forge->createTable('users');
        db_connect()->table('users')->insertBatch([
            ['id' => 'active', 'is_active' => 1, 'deleted_at' => null],
            ['id' => 'blocked', 'is_active' => 0, 'deleted_at' => null],
            ['id' => 'deleted', 'is_active' => 1, 'deleted_at' => '2026-12-01 00:00:00'],
        ]);
    }

    protected function tearDown(): void
    {
        Config\Database::forge()->dropTable('users');
        (new CreatePushTables())->down();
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
        $this->assertSame('tickets', $message['url']);
        $this->assertMatchesRegularExpression('#^Bankers 1 \(\d+%\), 2 \(\d+%\)\nStrong quinella \d+%: 1-2, 1-3, 1-4\nStrong trifecta \d+%: \S.*$#', $message['body']);
        $this->assertEqualsWithDelta(90 + 180, $ttl, 2);
    }

    public function testABankerAloneOpensTheBankersAndAWeakRaceSaysNothing(): void
    {
        $this->device('phone');

        $this->assertSame(0, $this->tell(self::WEAK));
        $this->assertSame(1, $this->tell(self::BANKER));
        $this->assertSame('tickets?view=bankers', $this->sent[0][1]['url']);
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
}
