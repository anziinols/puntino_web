<?php

use App\Controllers\Tickets;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\ControllerTestTrait;
use CodeIgniter\Test\TestResponse;

/**
 * @internal
 */
final class TicketsTest extends CIUnitTestCase
{
    use ControllerTestTrait;

    private const RACE = '00111b72-2d0f-48eb-961a-d1ca3ba4c449';

    /** GET tickets/race, with the feed's reply already in the (mock) cache: the real feed is never asked. */
    private function race(array $odds, array $scratched = [], string $id = self::RACE): TestResponse
    {
        $runners = array_map(static fn ($n, $o) => ['entrant_id' => "e{$n}", 'runner_number' => $n, 'name' => "Runner {$n}",
            'odds' => ['fixed_win' => $o], 'is_scratched' => in_array($n, $scratched, true)], array_keys($odds), $odds);
        cache()->save('racing_feed_' . md5('https://api.ladbrokes.com.au/affiliates/v1/racing/events/' . self::RACE), [
            'header' => ['generated_time' => '2026-12-27T03:00:05.832116977Z'],
            'data'   => ['race' => ['type' => 'G', 'status' => 'Open', 'advertised_start' => gmmktime(3, 2, 0, 12, 27, 2026)], 'runners' => $runners],
        ], 60);
        $this->request->setGlobal('get', ['id' => $id]);

        return $this->controller(Tickets::class)->execute('race');
    }

    public function testARaceComesWithItsTicketsAndTheTimeOfItsOdds(): void
    {
        $response = $this->race([1 => 2.4, 2 => 1.2, 3 => 4.0, 4 => 6.0, 5 => 9.0, 6 => 21.0], [2]);
        $d        = json_decode((string) $response->getJSON(), true);

        $response->assertStatus(200);
        $this->assertSame(['Open', '2026-12-27T03:02:00+00:00', '2026-12-27T03:00:05+00:00'], [$d['status'], $d['start'], $d['as_of']]);
        $this->assertSame([5, null], [$d['field'], $d['reason']]);
        $this->assertSame([1, 3, 4, 5, 6], array_column($d['tickets']['runners'], 'number')); // scratched #2 is in no ticket
        $this->assertSame([1, 3], $d['tickets']['quinella']['pairs'][0]['runners']);
        $this->assertSame([6, 12, 24], array_keys($d['tickets']['trifecta']['tickets']));
    }

    public function testARaceWithoutEveryPriceHasNoTicket(): void
    {
        $d = json_decode((string) $this->race([1 => 2.4, 2 => null, 3 => 4.0, 4 => 6.0, 5 => 9.0])->getJSON(), true);

        $this->assertNull($d['tickets']);
        $this->assertSame([5, '4 of 5 runners have a price now. A ticket needs them all.'], [$d['field'], $d['reason']]);
    }

    public function testABadRaceIdIsRefused(): void
    {
        $response = $this->race([1 => 2.0, 2 => 2.0], [], '../../etc');

        $response->assertStatus(400);
        $this->assertSame(['error' => 'Invalid race id.'], json_decode((string) $response->getJSON(), true));
    }

    public function testThePageLoadsItsRacesFromTheAppAndIsInTheMenu(): void
    {
        session()->set(['user_id' => 'X', 'name' => 'Test', 'role' => 'user']);
        cache()->save('racing_feed_old', ['data' => []], 60);
        cache()->save('something_else', 'kept', 60);
        $html = $this->controller(Tickets::class)->execute('index')->getBody();

        $this->assertSame([null, 'kept'], [cache('racing_feed_old'), cache('something_else')]); // only old feed replies are cleared

        // (the test response gives the HTML with its entities decoded)
        $this->assertStringContainsString('data-race-url="' . site_url('tickets/race') . '"', $html);
        $this->assertStringContainsString('public/js/tickets.js', $html);
        $this->assertStringContainsString('href="' . site_url('tickets') . '"', $html);
        $this->assertStringContainsString('<option value="24" selected>', $html);
    }
}
