<?php

use App\Controllers\RacingFeed;
use App\Controllers\TicketAlerts;
use App\Controllers\Tickets;
use App\Database\Migrations\AddBankersToRaceTickets;
use App\Database\Migrations\CreateDogRuns;
use App\Database\Migrations\CreateDogTrial;
use App\Database\Migrations\CreateRaceTickets;
use App\Models\DogRunModel;
use App\Models\DogTrialModel;
use App\Models\RaceTicketModel;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\ControllerTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\Services;

/**
 * @internal
 */
final class TicketsTest extends CIUnitTestCase
{
    use ControllerTestTrait;

    private const RACE = '00111b72-2d0f-48eb-961a-d1ca3ba4c449';

    /** The table of saved tickets, in the in-memory database; without it nothing can be saved. */
    private ?CreateRaceTickets $table = null;

    private function makeTable(bool $complete = true): void
    {
        require_once APPPATH . 'Database/Migrations/2026-12-27-000025_CreateRaceTickets.php';
        require_once APPPATH . 'Database/Migrations/2026-12-27-000026_AddBankersToRaceTickets.php';
        $this->table = new CreateRaceTickets();
        $this->table->up();
        if ($complete) {
            (new AddBankersToRaceTickets())->up();
        }
        db_connect()->resetDataCache(); // the tests share one connection, which remembers the columns of the last table
    }

    protected function tearDown(): void
    {
        if ($this->table !== null) {
            $this->table->down();
        }
        parent::tearDown();
    }

    /** GET a page of the controller: its HTML, with the entities decoded and every space a plain one. */
    private function page(string $method, array $query = []): string
    {
        session()->set(['user_id' => 'X', 'name' => 'Test', 'role' => 'user']);
        $this->request->setGlobal('get', $query);
        $this->response->setBody(''); // within a test each page is put in front of the reply before it

        return str_replace("\u{A0}", ' ', html_entity_decode($this->controller(Tickets::class)->execute($method)->response()->getBody(), ENT_QUOTES | ENT_HTML5));
    }

    /** GET tickets/saved: the HTML of the Results tab, decoded as in page(). */
    private function saved(array $query = []): string
    {
        $this->request->setGlobal('get', $query);
        $html = json_decode((string) $this->controller(Tickets::class)->execute('saved')->getJSON(), true)['html'];

        return str_replace("\u{A0}", ' ', html_entity_decode($html, ENT_QUOTES | ENT_HTML5));
    }

    /**
     * GET tickets/race, with the feed's reply already in the (mock) cache: the real feed is never asked. The odds are from two
     * minutes before the start. $places = runner number => finishing place.
     */
    private function race(array $odds, array $scratched = [], string $id = self::RACE, int $start = 1798340520, array $choices = [], string $status = 'Open', array $places = [], string $country = ''): TestResponse
    {
        $runners = array_map(static fn ($n, $o) => ['entrant_id' => "e{$n}", 'runner_number' => $n, 'name' => "Runner {$n}" . ($country === '' ? '' : 'xabcdef'[$n]),
            'odds' => ['fixed_win' => $o], 'is_scratched' => in_array($n, $scratched, true)], array_keys($odds), $odds);
        cache()->save('racing_feed_' . md5('https://api.ladbrokes.com.au/affiliates/v1/racing/events/' . self::RACE), [
            'header' => ['generated_time' => '2026-12-27T03:00:05.832116977Z'],
            'data'   => ['race' => ['type' => 'G', 'status' => $status, 'advertised_start' => $start, 'meeting_name' => 'Sandown', 'race_number' => 5, 'description' => 'Cup', 'country' => $country, 'distance' => 480], 'runners' => $runners,
                'results' => array_map(static fn ($n, $place) => ['entrant_id' => "e{$n}", 'position' => $place], array_keys($places), $places)],
        ], 60);
        $this->request->setGlobal('get', ['id' => $id, 'date' => '2026-12-27'] + $choices);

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
        $this->assertSame([[6, 12, 24, 60], 5], [array_keys($d['tickets']['trifecta']['tickets']), count($d['tickets']['quinella']['pairs'])]);
        $this->assertSame([1], array_column($d['tickets']['bankers'], 'number'));
        $this->assertEqualsWithDelta([.8185, .7231, .6285, .5230, .3069], array_column($d['tickets']['runners'], 'first3'), .0001);
        $this->assertSame([[5, 'normal'], [6, 'normal']], array_map(static fn ($x) => [$x['number'], $x['mark']], $d['tickets']['roughies']));
        $this->assertSame([true, false], [$d['late'], $d['saved']]); // no table yet: the page works, and says that nothing is saved
    }

    public function testATicketFromTheLastOddsIsSaved(): void
    {
        $this->makeTable();
        $odds = [1 => 2.4, 3 => 4.0, 4 => 6.0, 5 => 9.0, 6 => 21.0];

        $early = json_decode((string) $this->race($odds, start: 1798340520 + 60)->getJSON(), true);
        $this->assertSame([false, false, 0], [$early['late'], $early['saved'], (new RaceTicketModel())->countAllResults()]);

        $late = json_decode((string) $this->race($odds)->getJSON(), true);
        $row  = (new RaceTicketModel())->first();
        $this->assertSame([true, true], [$late['late'], $late['saved']]);
        $this->assertSame([self::RACE, '2026-12-27', 'Sandown', 'R5 Cup', '2026-12-27 03:00:05'], [$row['race_id'], $row['race_date'], $row['meeting'], $row['race_title'], $row['odds_at']]);
        $this->assertSame([1, 3], json_decode($row['tickets'], true)['quinella'][0]['runners']);
        $this->assertSame([1, [1]], [(int) $row['bankers'], array_column(json_decode($row['tickets'], true)['bankers'], 'number')]);
    }

    public function testATicketIsSavedAsStrongAtTheBarChosenOnThePage(): void
    {
        $odds  = [1 => 1.6, 3 => 3.2, 4 => 9.0, 5 => 21.0, 6 => 34.0]; // three pairs 79%, five 93%; the trifectas 51%, 71% and 89%
        $saved = function (array $choices) use ($odds): array {
            $this->makeTable();
            $this->race($odds, choices: $choices);
            $row = (new RaceTicketModel())->first();
            $this->table->down();
            $this->table = null;

            return [(int) $row['quinella_strong'], (int) $row['trifecta_strong']];
        };

        $this->assertSame([[1, 0], [0, 1], [0, 0]], [$saved(['bar' => '70', 'trifecta' => 't6']), $saved(['bar' => '80', 'quinella' => 'q3', 'trifecta' => 't24']), $saved(['bar' => '80', 'quinella' => 'q3', 'trifecta' => 't12'])]);
        $this->assertSame([[1, 1], [1, 1], [1, 1], [1, 1]], [$saved([]), $saved(['bar' => '80']), $saved(['bar' => '10', 'quinella' => 't6', 'trifecta' => ['x']]), $saved(['bar' => 'all', 'trifecta' => 'all'])]); // no such choice, or all: 70% and tickets that grow
    }

    public function testARaceWithoutEveryPriceHasNoTicket(): void
    {
        $d = json_decode((string) $this->race([1 => 2.4, 2 => null, 3 => 4.0, 4 => 6.0, 5 => 9.0])->getJSON(), true);

        $this->assertNull($d['tickets']);
        $this->assertSame([5, '4 of 5 runners have a price now. A ticket needs them all.', false, false], [$d['field'], $d['reason'], $d['late'], $d['saved']]);
    }

    public function testABadRaceIdIsRefused(): void
    {
        $response = $this->race([1 => 2.0, 2 => 2.0], [], '../../etc');

        $response->assertStatus(400);
        $this->assertSame(['error' => 'Invalid race id.'], json_decode((string) $response->getJSON(), true));
    }

    public function testTheDashboardLoadsItsRacesFromTheAppAndIsInTheMenu(): void
    {
        $this->makeTable();
        $html = $this->page('index');

        $this->assertStringContainsString('data-feed-url="' . site_url('racing/feed') . '"', $html);
        $this->assertStringContainsString('data-form-url="' . site_url('form-guide') . '"', $html);
        $this->assertStringContainsString('data-race-url="' . site_url('tickets/race') . '"', $html);
        $this->assertStringContainsString('data-settle-url="' . site_url('tickets/settle') . '"', $html);
        $this->assertMatchesRegularExpression('~public/js/race_tickets\.js.*public/js/tickets\.js~s', $html); // the second needs the first
        $this->assertStringContainsString('data-saved-url="' . site_url('tickets/saved') . '"', $html);
        $this->assertStringContainsString('href="' . site_url('dashboard') . '"', $html);
        $this->assertStringContainsString('href="' . site_url('analysis') . '"', $html);
        $this->assertStringContainsString('Welcome back, <span class="gold">Test</span>', $html);
        $this->assertStringContainsString('at least 80% to finish in the first three', $html);
        preg_match_all('~data-view="(\w+)"~', $html, $tabs);
        $this->assertSame(['all', 'strong', 'first3', 'bankers', 'results'], $tabs[1]);
        $this->assertTheChoicesAreThere($html);
    }

    public function testTheFormGuideHasTheChoicesAndSaysHowToReadTheTickets(): void
    {
        $html = $this->page('form', ['date' => '2026-12-27', 'category' => 'G', 'race' => self::RACE]);

        $this->assertStringContainsString('data-feed-url="' . site_url('racing/feed') . '"', $html);
        $this->assertStringContainsString('data-race-url="' . site_url('tickets/race') . '"', $html);
        $this->assertMatchesRegularExpression('~public/js/race_tickets\.js.*public/js/form_guide\.js~s', $html);
        $this->assertStringContainsString('href="' . site_url('dashboard') . '" class="btn-back"', $html);
        $this->assertTheChoicesAreThere($html);
        $this->assertStringContainsString('78% <small class="muted-cell">547 of 705</small>', $html); // the past test
        $this->assertStringContainsString('Too rare <small class="muted-cell">4 of 6</small>', $html);
        $this->assertStringContainsString('at least 80% of finishing in the first three', $html);
        $this->assertStringContainsString('3 or 6 pairs for the quinella, up to 6, 12, 24 or 60 bets for the trifecta', $html);
        $this->assertStringContainsString('79% <small class="muted-cell">3,035 of 3,831</small>', $html); // the trifecta that grows
        $this->assertStringContainsString('30% <small class="muted-cell">781 of 2,627</small> from 20%, 37% <small class="muted-cell">302 of 807</small> from 30%, 48% <small class="muted-cell">111 of 231</small> from 40%, 15% <small', $html);
        $this->assertStringContainsString('15% <small class="muted-cell">480 of 3,145</small> with a good fit (the odds said 13%)', $html);
        $this->assertStringContainsString('63% <small class="muted-cell">6,610 of 10,483</small>', $html);
        $this->assertStringContainsString('36% <small class="muted-cell">2,947 of 8,179</small> with good signs (the odds said 33%)', $html);
        $this->assertStringContainsString('23% <small class="muted-cell">2,442 of 10,483</small>. By the chance the card gave it:', $html); // third place outside our five
        $this->assertStringContainsString('2% <small class="muted-cell">31 of 1,691</small> with under 10%, 14% <small', $html);
        $this->assertStringContainsString('was third in 64% <small class="muted-cell">1,570 of 2,442</small>', $html);
        $this->assertStringContainsString('9% <small class="muted-cell">988 of 10,483</small> and 16% <small class="muted-cell">1,702 of 10,483</small>. At least one of the first three: 41% <small', $html);
    }

    /** Without a race or a meeting there is nothing to show: one is chosen on the dashboard. */
    public function testTheFormGuideAloneLeadsToTheDashboard(): void
    {
        foreach ([[], ['date' => '2026-12-27'], ['race' => ['x']]] as $query) {
            session()->set(['user_id' => 'X', 'name' => 'Test', 'role' => 'user']);
            $this->request->setGlobal('get', $query);
            $this->controller(Tickets::class)->execute('form')->assertRedirectTo(site_url('dashboard'));
        }
    }

    public function testTheDashboardIsTheActiveMenuItemInTheFormGuideToo(): void
    {
        helper('main_menu');
        foreach (['dashboard' => 1, 'form-guide' => 1, 'analysis' => 0, 'profile' => 0] as $path => $active) {
            Services::injectMock('request', new IncomingRequest(config('App'), new SiteURI(config('App'), $path), null, new UserAgent()));
            $this->assertSame($active, preg_match('~<a href="[^"]*/dashboard" class="active" aria-current="page">~', renderMainMenu()), $path);
        }
    }

    /** With form=1 the reply has the race card too. */
    public function testTheFormGuideGetsTheRaceCardWithTheTickets(): void
    {
        $odds = [1 => 2.4, 2 => 1.2, 3 => 4.0, 4 => 6.0, 5 => 9.0, 6 => 21.0];
        $d    = json_decode((string) $this->race($odds, [2], choices: ['form' => '1'])->getJSON(), true);

        $this->assertSame([5, [1, 3, 4, 5, 6]], [$d['field'], array_column($d['tickets']['runners'], 'number')]);
        $this->assertSame(['Sandown', 'R5 Cup', false], [$d['race']['meeting'], $d['race']['title'], $d['race']['resulted']]);
        $this->assertSame([['Runner 1', 'Runner 2'], [false, true]], [array_slice(array_column($d['race']['runners'], 'name'), 0, 2), array_slice(array_column($d['race']['runners'], 'scratched'), 0, 2)]);
        $this->assertArrayHasKey('silk', $d['race']['runners'][0]);
        $this->assertNull($d['kept']); // still open
        $this->assertArrayNotHasKey('race', json_decode((string) $this->race($odds)->getJSON(), true)); // the dashboard does not need it
    }

    /** Once the race is closed: the tickets that were saved for it, set against the result as soon as there is one. */
    public function testTheFormGuideOfARaceThatHasRunShowsTheSavedTickets(): void
    {
        $odds = [1 => 1.6, 3 => 3.2, 4 => 9.0, 5 => 21.0, 6 => 34.0];
        $form = fn (string $status, array $places = [], array $choices = []) => json_decode((string) $this->race([1 => 1.9] + $odds, choices: ['form' => '1'] + $choices, status: $status, places: $places)->getJSON(), true);
        $text = static fn (array $d) => trim(preg_replace('~\s+~', ' ', strip_tags(html_entity_decode($d['kept']['card'], ENT_QUOTES | ENT_HTML5))));

        $this->assertNull($form('Closed')['kept']); // no table yet
        $this->makeTable();
        $this->assertNull(($d = $form('Closed'))['kept']); // none were saved: those of the last odds are all there is
        $this->assertSame([1.9, false, false], [$d['tickets']['runners'][0]['odds'], $d['late'], $d['saved']]);

        $this->race($odds);
        $waiting = $form('Interim', [3 => 1, 1 => 2, 6 => 3]);
        $this->assertFalse($waiting['kept']['settled']);
        $this->assertStringStartsWith('Tickets Waiting… saved with the odds of 03:00 UTC First 3', $text($waiting));
        $this->assertSame([[1, 1.6], [1, 3], [5, 6]], [[$waiting['kept']['runners'][0]['number'], $waiting['kept']['runners'][0]['odds']], array_column($waiting['kept']['bankers'], 'number'), array_column($waiting['kept']['roughies'], 'number')]); // as they were saved, not at the last odds

        $final = $form('Final', [3 => 1, 1 => 2, 6 => 3]); // looked up at once: the background check may not have been there yet
        $this->assertTrue($final['kept']['settled']);
        $this->assertStringStartsWith('Tickets 2 of 3 hit saved with', $text($final));
        $this->assertSame([[1, 2], [3, 1]], array_map(static fn ($x) => [$x['number'], $x['place']], array_slice($final['kept']['runners'], 0, 2)));
        $this->assertSame('resulted', (new RaceTicketModel())->first()['status']);

        // The form guide has the race, the result and the runners itself; every bet counts, strong or not, as chosen on the page
        $card = $final['kept']['card'];
        foreach (['class="tk-name"', 'class="tk-result"', 'Runners and chances', 'so not counted'] as $part) {
            $this->assertStringNotContainsString($part, $card);
        }
        $this->assertStringContainsString('5 of 6 hit', $text($form('Final', [3 => 1, 1 => 2, 6 => 3], ['trifecta' => 'all'])));
        $this->assertStringNotContainsString('Strong', $text($form('Final', [3 => 1, 1 => 2, 6 => 3], ['bar' => 'all'])));
    }

    public function testTheMeetingsOfADate(): void
    {
        $feed = function (array $query): TestResponse {
            $this->request->setGlobal('get', $query);

            return $this->controller(RacingFeed::class)->execute('index');
        };
        cache()->save('racing_feed_' . md5('https://api.ladbrokes.com.au/affiliates/v1/racing/meetings?date_from=2026-12-27&date_to=2026-12-27&category=G'), [
            'data' => ['meetings' => [['meeting' => 'm1', 'name' => 'Sandown', 'date' => '2026-12-27T00:00:00Z', 'country' => 'AUS', 'state' => 'VIC', 'races' => [['id' => self::RACE, 'race_number' => 5, 'name' => 'Cup', 'start_time' => '2026-12-27T03:02:00Z', 'status' => 'Open']]]]],
        ], 60);

        $d = json_decode((string) $feed(['date' => '2026-12-27', 'category' => 'g'])->getJSON(), true);
        $this->assertSame([['m1', 'Sandown', '2026-12-27', [self::RACE]]], array_map(static fn ($m) => [$m['id'], $m['name'], $m['date'], array_column($m['races'], 'id')], $d['meetings']));
        foreach ([['date' => '27.12.2026'], ['date' => '2026-12-27', 'category' => 'X'], ['hours' => '25'], []] as $query) {
            $feed($query)->assertStatus(400);
        }
    }

    private function assertTheChoicesAreThere(string $html): void
    {
        preg_match_all('~<option value="(\w+)" data-sizes="([\d,]+)"( selected)?>~', $html, $tickets, PREG_SET_ORDER);
        $this->assertSame(['qgrow 3,6 selected', 'q3 3', 'q6 6', 'tgrow 6,12,24,60 selected', 'all 6,12,24,60', 't6 6', 't12 12', 't24 24', 't60 60'], array_map(static fn ($o) => "{$o[1]} {$o[2]}" . ($o[3] ?? ''), $tickets));
        $this->assertMatchesRegularExpression('~<select id="tkFirst3">\s*<option value="20" >20%</option>\s*<option value="30" selected>30%</option>\s*<option value="40" >40%</option>~', $html);
        $this->assertMatchesRegularExpression('~<select id="tkBar">\s*<option value="all">All races</option>\s*<option value="60" >60%</option>\s*<option value="70" selected>70%</option>\s*<option value="80" >80%</option>~', $html);
    }

    public function testNotificationsArePaused(): void
    {
        $this->assertFalse((new Config\Puntino())->ticketAlerts);
        $this->assertStringNotContainsString('id="tkAlerts"', $html = $this->page('index'));
        $this->assertStringNotContainsString('Notifications are not available yet', $html);
        foreach (['save', 'test'] as $method) {
            $this->controller(TicketAlerts::class)->execute($method)->assertStatus(409);
        }
    }

    public function testWithoutItsTableThePagesWorkAndSayThatNothingIsSaved(): void
    {
        $this->assertStringContainsString('data-settle-url=""', $html = $this->page('index'));
        $this->assertStringContainsString('Tickets are not saved yet', $html);
        $this->assertStringContainsString('Tickets are not saved yet', $this->page('analysis'));
        $this->assertStringContainsString('No saved races here yet', $this->saved());
    }

    public function testATableWithoutTheBankersIsNotReadyEither(): void
    {
        $this->makeTable(false);

        $this->assertStringContainsString('data-settle-url=""', $this->page('index'));
        $this->assertStringContainsString('Tickets are not saved yet', $this->page('analysis'));
    }

    public function testLookingForResultsClearsOldFeedReplies(): void
    {
        $this->makeTable();
        session()->set('user_id', 'X');
        cache()->save('racing_feed_old', ['data' => []], 60);
        cache()->save('something_else', 'kept', 60);
        $d = json_decode((string) $this->controller(Tickets::class)->execute('settle')->getJSON(), true);

        $this->assertSame([0, 0, 0], [$d['checked'], $d['settled'], $d['remaining']]);
        $this->assertArrayHasKey('csrf_token', $d);
        $this->assertSame([null, 'kept'], [cache('racing_feed_old'), cache('something_else')]);
    }

    public function testTheResultsTabAndTheAnalysisCountTheSavedTickets(): void
    {
        $this->makeTable();
        $this->assertStringContainsString('No saved tickets here yet', $this->page('analysis'));
        $this->assertStringContainsString('No saved races here yet', $this->saved());

        $this->race([1 => 1.6, 3 => 3.2, 4 => 9.0, 5 => 21.0, 6 => 34.0]); // strong for both bets, with 1 and 3 as bankers
        $this->assertStringContainsString('data-pending="' . (time() > 1798340520 + 600 ? 1 : 0) . '"', $waiting = $this->page('analysis'));
        $this->assertStringNotContainsString('How the tickets and the first 3 did', $waiting);
        $this->assertStringNotContainsString('Roughies by their signs', $waiting);
        $this->assertStringNotContainsString('Outside our five', $waiting);
        $waiting = $this->saved();
        $this->assertStringContainsString('Waiting…', $waiting);
        $this->assertStringContainsString('<b class="tk-num">1</b><span class="tk-pct">90%</span>', $waiting);
        $this->assertDoesNotMatchRegularExpression('~<li[^>]*>.*?class="tk-mark|<article class="[^"]*is-|✓ Hit|✕ Miss~', $waiting); // nothing is marked yet

        (new RaceTicketModel())->where('race_id', self::RACE)->set(['status' => 'resulted', 'check_at' => null, 'result' => '{"places":{"3":1,"1":2,"6":3},"scratched":[]}',
            'dividends' => '{"quinella":{"1-3":2.5},"trifecta":{"3-1-6":80}}'])->update();
        $analysis = $this->page('analysis');
        $this->assertStringContainsString('How the tickets and the first 3 did', $analysis);
        $this->assertMatchesRegularExpression('~First 3 hit rate</span>\s*<span class="an-tile-value">0%</span>\s*<span class="an-tile-note">0 of 1 race · said 42%~', $analysis); // 1 and 3 placed, 4 did not
        $this->assertMatchesRegularExpression('~<th scope="row">Normal fit</th>\s*<td>.*?0 of 1, said 42%.*?Too few yet.*?18%, said 17%~s', $analysis);
        $this->assertMatchesRegularExpression('~In <strong>1 race</strong> one or both came in <strong>100%</strong> of the time \(past test 63%\)\.\s*Our first 3 and the roughies together held the whole first three <strong>100%</strong> of the time \(past test 59%\)~', $analysis); // 6 was third, behind 3 and 1
        $this->assertMatchesRegularExpression('~<th scope="row">Normal signs</th>\s*<td>.*?1 of 2, said \d+%.*?Too few yet.*?37%, said 37%~s', $analysis);
        $this->assertStringNotContainsString('<article', $analysis); // the races are under the Results tab only
        $this->assertStringContainsString('10,483 past races, 1 of yours', $analysis);
        preg_match_all('~role="tab" id="pt-tab-(\w+)"~', $analysis, $tabs);
        $this->assertSame(['qgrow', 'tgrow', 'top3'], $tabs[1]);
        $analysis = $this->page('analysis', ['quinella' => 'q3', 'trifecta' => 't24']);
        $this->assertMatchesRegularExpression('~<th scope="row">5 or 6 runners<br><span class="pt-and">\+</span> Two bankers<small>about 12 a day</small></th>\s*<td>.*?88%</span>.*?179 of 204, said 84%.*?</td>\s*<td><span class="pt-few">1 of 1</span>~s', $analysis); // this race was one
        $this->assertMatchesRegularExpression('~<th scope="row">1st</th>\s*<td class="pt-heat-6"><b>37%</b><small>0 of 1</small></td>\s*<td class="pt-heat-3"><b>21%</b><small>1 of 1</small>~', $analysis); // our 1st choice ran second

        $html = $this->saved();
        $this->assertMatchesRegularExpression('~<b class="tk-num is-placed">3</b><span class="tk-pct">8\d%</span><span class="tk-mark is-hit">.*?</span>\s*<span class="tk-place">1st</span>~', $html);
        $this->assertStringContainsString('R5 Cup', $html);
        $this->assertMatchesRegularExpression('~1st <b class="tk-num is-placed">3</b></span>\s*<span class="tk-finish">2nd <b class="tk-num is-placed">1</b></span>\s*<span class="tk-finish">3rd <b class="tk-num is-placed">6</b>~', $html);
        $this->assertStringContainsString('<article class="tk-race is-settled is-', $html);
        $this->assertStringContainsString('</b> for all 3 <span class="badge badge-user">Normal fit</span>', $html);
        $this->assertMatchesRegularExpression('~Roughies</h3>.*?<b class="tk-num">5</b><span class="tk-pct" title="\d+% without these signs">\d+%</span><span class="tk-mark is-miss">.*?Unplaced</span>.*?<b class="tk-num is-placed">6</b><span class="tk-pct"[^>]*>\d+%</span><span class="tk-mark is-hit">.*?<span class="tk-place">3rd</span>\s*<span class="badge badge-user">Normal signs</span>~s', $html);
        $this->assertStringContainsString('with 3 bets, paid $2.50', $html); // three pairs were enough for 70%
        $this->assertStringContainsString('with 12 bets, paid $80.00', $html);
        $this->assertStringContainsString('with 24 bets, paid $80.00', $this->saved(['bar' => '80']));
        $this->assertStringContainsString('with 5 bets, paid $2.50', $this->saved(['bar' => '80']));
        $this->assertStringContainsString('<a class="tk-name" href="' . site_url('form-guide') . '?date=2026-12-27&category=G&race=' . self::RACE . '" title="Open the form guide">Sandown R5 Cup</a>', $html);

        // The first 3 have 41%: strong from 20, 30 and 40%, whatever the bankers
        $this->assertMatchesRegularExpression('~First 3\s*<span class="badge badge-pending">Strong</span>\s*<span class="badge badge-pending">Bankers</span>~', $this->saved(['first3' => '40']));
        $this->assertStringContainsString('First 3 hit rate</span> <span class="an-tile-value">0%', preg_replace('~\s+~', ' ', $this->page('analysis', ['bar' => '70', 'first3' => '40'])));

        // A bet that was not strong is shown and marked, but the strong view does not count it
        $this->assertStringNotContainsString('Not strong, so not counted', $html);
        $this->assertStringContainsString('1 of 2 hit', $this->saved(['trifecta' => 't6'])); // the trifecta of up to 6 bets had 51%
        $this->assertSame(1, substr_count($this->saved(['trifecta' => 't6']), 'Not strong, so not counted'));
        $this->assertSame(2, substr_count($this->saved(['quinella' => 'q3', 'trifecta' => 't6', 'bar' => '80']), 'Not strong, so not counted'));
        $this->assertStringNotContainsString('Not strong, so not counted', $this->saved(['trifecta' => 't6', 'races' => 'all']));
        $this->assertStringContainsString('<option value="80" selected>80%</option>', $strong = $this->page('analysis', ['bar' => '80']));
        $this->assertMatchesRegularExpression('~whose own chance was <strong>80% or more</strong>.*?<a class="link" href="[^"]*bar=all&discipline=&quinella=qgrow&trifecta=tgrow~s', $strong);
        $this->assertStringContainsString('the chance of all 3 was <strong>30% or more</strong>', $strong);
        $this->assertMatchesRegularExpression('~<select name="first3">\s*<option value="20" >20%</option>\s*<option value="30" selected>~', $strong);

        // The analysis counts all races, unless a bar is chosen
        foreach ([[], ['bar' => 'all'], ['bar' => '55'], ['races' => 'all', 'bar' => '80']] as $choice) {
            $html = $this->page('analysis', $choice);
            $this->assertMatchesRegularExpression('~<option value="all">All races</option>\s*<option value="60" >60%</option>\s*<option value="70" >70%</option>\s*<option value="80" >80%</option>~', $html);
            $this->assertStringNotContainsString('Counted now', $html);
            $this->assertStringNotContainsString('<select name="first3">', $html); // without a bar for the tickets there is none for the first 3
        }

        // All sizes side by side
        $html = $this->page('analysis', ['quinella' => 'all', 'trifecta' => 'all']);
        preg_match_all('~role="tab" id="pt-tab-(\w+)"~', $html, $tabs);
        $this->assertSame(['q1', 'q3', 'q6', 't6', 't12', 't24', 't60', 'top3'], $tabs[1]);
        $this->assertStringContainsString('Trifecta: up to 12 bets hit rate', $html);
        $this->assertStringContainsString('<th>Quinella: best pair</th><th>Quinella: best 3 pairs</th><th>Quinella: best 6 pairs</th><th>Trifecta: up to 6 bets</th>', $html);

        // Under the Results tab too, each strong or not by its own chance: 51, 71, 89 and 89%, the pairs 79%
        $heads = static fn (string $html) => preg_match_all('~<h3 class="an-label">((?:Quin|Trif)[^<]*?)\s*(<span class="badge badge-pending">Strong</span>)?\s*<span class="badge badge-(?:success|error)">~', $html, $m) ? array_map(static fn ($name, $strong) => [$name, $strong !== ''], $m[1], $m[2]) : [];
        $this->assertSame([['Quinella', true], ['Trifecta: up to 6 bets', false], ['Trifecta: up to 12 bets', true], ['Trifecta: up to 24 bets', true], ['Trifecta: up to 60 bets', true]], $heads($html = $this->saved(['trifecta' => 'all'])));
        $this->assertSame(1, substr_count($html, 'Not strong, so not counted'));
        $this->assertSame([['Quinella', false], ['Trifecta: up to 6 bets', false], ['Trifecta: up to 12 bets', false], ['Trifecta: up to 24 bets', true], ['Trifecta: up to 60 bets', true]], $heads($this->saved(['quinella' => 'q3', 'trifecta' => 'all', 'bar' => '80'])));

        // Without a bar every race is there and counted, and none is called strong
        $this->assertSame([['Quinella', false], ['Trifecta', false]], $heads($html = $this->saved(['bar' => 'all', 'races' => 'strong'])));
        $this->assertStringNotContainsString('so not counted', $html);
        $this->assertStringContainsString('of 3 hit', $html);

        // Other tickets, and choices that do not exist
        $this->assertStringContainsString('with 1 bet, paid $2.50', $this->saved(['quinella' => 'q1', 'trifecta' => 't6']));
        $this->assertStringContainsString('with 3 bets, paid $2.50', $this->saved(['quinella' => 't6', 'trifecta' => '<b>', 'races' => ['x'], 'discipline' => 'Z', 'from' => 'x', 'page' => '-3']));
        $this->assertStringContainsString('No saved tickets here yet', $this->page('analysis', ['discipline' => 'T']));

        // The Results tab can ask for some of the types: this race is a greyhound race
        $this->assertStringContainsString('R5 Cup', $this->saved(['discipline' => 'TG']));
        $this->assertStringContainsString('No saved races here yet', $this->saved(['discipline' => 'TH']));
    }

    public function testTheCardGivesTheChancesThatThePlacesGoOutsideOurFive(): void
    {
        $this->makeTable();
        $d = json_decode((string) $this->race([1 => 2.4, 2 => 3.5, 3 => 6.0, 4 => 8.0, 5 => 12.0, 6 => 15.0, 7 => 26.0])->getJSON(), true)['tickets'];
        $this->assertSame([[4, 5], [6, 7]], [array_column($d['roughies'], 'number'), array_column($d['outside']['runners'], 'number')]);

        $plain = static fn (string $html) => trim(preg_replace(['~<[^>]+>~', '~\s+~', '~ (?=\.)~'], [' ', ' ', ''], $html));
        $lines = function () use ($plain): array { // the three places, the sum under them and the two runners
            preg_match('~Outside our five</h3>(.*?)</section>~s', $this->saved(['races' => 'all']), $m);
            preg_match_all('~<(li|p)\b.*?</\1>~s', $m[1] ?? '', $found);

            return array_map($plain, $found[0]);
        };
        $pct   = static fn (float $p) => floor(100 * $p) . '%';
        $said  = array_map(static fn ($p, $nth) => "{$nth} {$pct($p['chance'])} most likely 6 {$pct($p['runners'][0]['chance'])} or 7 {$pct($p['runners'][1]['chance'])}", $d['outside']['places'], ['1st', '2nd', '3rd']);
        $sum   = $pct($d['outside']['any']) . ' that at least one of the first three is none of our five: our first 3 and the roughies';
        [$six, $seven] = array_map(static fn ($x) => "{$x['number']} {$pct($x['chance'])}", $d['outside']['runners']);
        $this->assertSame([...$said, $sum, "{$six} Normal signs", "{$seven} Normal signs"], $lines()); // no result yet

        $result = static fn (string $places) => (new RaceTicketModel())->where('race_id', self::RACE)->set(['status' => 'resulted', 'result' => '{"places":' . $places . ',"scratched":[]}'])->update();
        $counts = function (): array { // on the analysis page: the three places and at least one of them
            preg_match('~id="outside">.*?<tbody>(.*?)</tbody>~s', $this->page('analysis'), $m);
            preg_match_all('~([\d,]+) of 1, said~', $m[1], $found);

            return array_map('intval', $found[1]);
        };
        $result('{"1":1,"3":2,"5":3,"7":4}');
        $this->assertSame(array_map(static fn ($line) => "{$line} Stayed with our five.", $said), array_slice($lines(), 0, 3));
        $this->assertSame([0, 0, 0, 0], $counts());
        $result('{"6":1,"3":2,"7":3,"5":4}');
        $this->assertSame(["{$said[0]} Went to 6.", "{$said[1]} Stayed with our five.", "{$said[2]} Went to 7."], array_slice($lines(), 0, 3));
        $this->assertSame([1, 0, 1, 1], $counts());
        $this->assertMatchesRegularExpression('~^6 \d+% ✓ Hit 1st Normal signs$~', $lines()[4]);

        // A race that was saved before these chances were: worked out from its odds, without what the race card said of the others
        $row = (new RaceTicketModel())->where('race_id', self::RACE)->first();
        (new RaceTicketModel())->update($row['id'], ['tickets' => json_encode(array_diff_key(json_decode($row['tickets'], true), ['outside' => 0]))]);
        $this->assertSame(["{$said[0]} Went to 6.", "{$said[1]} Stayed with our five.", "{$said[2]} Went to 7.", $sum], $lines());
        $this->assertSame([1, 0, 1, 1], $counts());

        // In a race of five there is no other, so there is nothing to say
        (new RaceTicketModel())->where('race_id', self::RACE)->delete();
        $this->race([1 => 1.6, 3 => 3.2, 4 => 9.0, 5 => 21.0, 6 => 34.0]);
        $this->assertStringContainsString('Roughies</h3>', $this->saved(['races' => 'all']));
        $this->assertSame([], $lines());
    }

    /** From the history of the dogs to the race page, the Results tab and the analysis. */
    public function testOurOwnThreeOfAUkGreyhoundRace(): void
    {
        require_once APPPATH . 'Database/Migrations/2026-12-31-000031_CreateDogRuns.php';
        $this->makeTable();
        $history = new CreateDogRuns();
        $history->up();
        db_connect()->resetDataCache();

        try {
            // Runner 5 always ran into second place, runner 4 never into the first three
            (new DogRunModel())->add(array_merge(...array_map(static fn ($day, $i) => array_map(static fn ($n, $place) => ['race_id' => $i, 'race_date' => $day, 'track' => 'sandown', 'distance' => 480, 'trap' => $n, 'dog' => 'runner' . 'xabcdef'[$n], 'position' => $place], [1, 3, 4, 5, 6], [1, 3, 5, 2, 4]), ['2026-12-10', '2026-12-18', '2026-12-26'], [1, 2, 3])));
            $odds = [1 => 2.4, 3 => 4.0, 4 => 7.0, 5 => 7.5, 6 => 15.0];
            $race = fn (string $country) => json_decode((string) $this->race($odds, choices: ['form' => '1'], country: $country)->getJSON(), true);

            $this->assertArrayNotHasKey('own', $race('IRE')['tickets']);
            (new RaceTicketModel())->where('race_id', self::RACE)->delete();
            $own = $race('UK')['tickets']['own'];
            $this->assertSame([1, 3, 5], array_values(array_intersect([1, 3, 4, 5, 6], array_column($own['runners'], 'number'))));
            $this->assertSame($own['push'], array_map('floatval', json_decode((new RaceTicketModel())->first()['tickets'], true)['own']['push']));

            // They are the first 3, and every ticket goes by them
            $row = (new RaceTicketModel())->first();
            $this->assertSame([1, 3, 5], array_slice(array_column(json_decode(json_encode($race('UK')['tickets']['runners']), true), 'number'), 0, 3));
            $this->assertSame(4, json_decode($row['tickets'], true)['trifecta'][24]['places'][2][3]); // 4 stands behind 5 now

            $part = fn (string $class) => preg_match('~<section class="tk-bet ' . $class . '">(.*?)</section>~s', $this->saved(['races' => 'all']), $m) ? trim(preg_replace('~\s+~', ' ', $m[1])) : '';
            $this->assertMatchesRegularExpression('~tk-num">1</b>.*tk-num">3</b>.*tk-num">5</b>~', $part('tk-first3'));
            $this->assertStringContainsString('Why these 3 <span class="badge badge-user">Odds + our own formula</span>', $part('tk-own'));
            $this->assertMatchesRegularExpression('~<li><b class="tk-num">5</b><span class="tk-pct" title="\d+% by the odds alone">\d+%</span> <span class="badge badge-pending">New</span> <span class="tk-why">For: often 2nd or 3rd~', $part('tk-own'));
            $this->assertStringContainsString('The odds alone have <b class="tk-num">4</b> (seldom 2nd or 3rd) instead of <b class="tk-num">5</b>', $part('tk-own'));

            (new RaceTicketModel())->where('race_id', self::RACE)->set(['status' => 'resulted', 'check_at' => null, 'result' => '{"places":{"3":1,"5":2,"1":3,"6":4,"4":5},"scratched":[]}'])->update();
            $this->assertStringContainsString('<span class="badge badge-success">✓ Hit</span>', $part('tk-first3'));
            $this->assertStringContainsString('instead of <b class="tk-num is-placed">5</b>', $part('tk-own'));

            $page = preg_replace('~\s+~', ' ', $this->page('analysis'));
            $this->assertStringContainsString('Our own 3 for UK greyhounds', $page);
            $this->assertMatchesRegularExpression('~All 3 came in</th> <td data-label="By the odds">0\.0% <small class="muted-cell">0 of 1</small></td> <td data-label="Our own 3">100\.0% <small class="muted-cell">1 of 1</small></td> <td class="muted-cell" data-label="Past test">19\.2% and 19\.7%~', $page);
            $this->assertMatchesRegularExpression('~where the two differ</th> .{0,300}13\.7% and 16\.0%~', $page);
            $this->assertStringContainsString('likelier by our own score than by the odds alone (past test 2.1%). <span class="badge rc-b-closed">Too few yet</span>', $page);
        } finally {
            $history->down();
            db_connect()->resetDataCache();
        }
    }

    /** The trial goes on while the computer is off, so its races show without any saved ticket. */
    public function testTheAnalysisHasEveryUkRaceOfTheTrialToo(): void
    {
        require_once APPPATH . 'Database/Migrations/2026-12-31-000032_CreateDogTrial.php';
        $this->makeTable();
        $this->assertStringNotContainsString('Our own 3 for UK greyhounds', $this->page('analysis')); // nothing to show, and no table yet
        $table = new CreateDogTrial();
        $table->up();
        db_connect()->resetDataCache();

        try {
            $race = static fn (int $id, string $day, int $odds, int $own, int $changed) => ['race_id' => $id, 'race_date' => $day, 'odds_placed' => $odds, 'own_placed' => $own, 'changed' => $changed, 'surer' => .02];
            (new DogTrialModel())->add([$race(1, '2026-12-31', 3, 3, 0), $race(2, '2026-12-31', 2, 3, 1), $race(3, '2027-01-01', 1, 1, 0), $race(4, '2027-01-01', 2, 1, 1)]);
            $page = fn (array $query = []) => preg_replace('~\s+~', ' ', $this->page('analysis', $query));

            $this->assertMatchesRegularExpression('~judged afterwards</h3>.*?>25\.0% <small class="muted-cell">1 of 4</small></td> <td data-label="Our own 3">50\.0% <small class="muted-cell">2 of 4</small>~', $page());
            $this->assertStringContainsString('<strong>2.0%</strong> likelier by our own score', $page());
            $this->assertStringContainsString('No race with our own 3 has a result here yet', $page()); // none was saved before its start
            $this->assertStringContainsString('1 of 2</small>', $page(['from' => '2026-12-31', 'to' => '2026-12-31']));
            $this->assertStringNotContainsString('Our own 3 for UK greyhounds', $page(['discipline' => 'T']));
        } finally {
            $table->down();
            db_connect()->resetDataCache();
        }
    }

    public function testTheResultsTabHasPages(): void
    {
        $this->makeTable();
        $this->race([1 => 1.6, 3 => 3.2, 4 => 9.0, 5 => 21.0, 6 => 34.0]);
        $row = (new RaceTicketModel())->first();
        for ($i = 2; $i <= 27; $i++) {
            (new RaceTicketModel())->insert(['race_id' => "race-{$i}", 'race_title' => "R{$i} Copy", 'race_start' => date('Y-m-d H:i:s', 1798340520 + 60 * $i)] + array_diff_key($row, ['id' => 0]));
        }

        $first = $this->saved();
        $this->assertSame([25, true, true, false], [substr_count($first, '<article'), str_contains($first, 'R27 Copy'), str_contains($first, 'data-page="2"'), str_contains($first, 'Newer')]); // newest first
        $this->assertStringContainsString('27 races', $first);
        $last = $this->saved(['page' => '9']); // past the end: the last one
        $this->assertSame([2, true, true, false], [substr_count($last, '<article'), str_contains($last, 'R5 Cup'), str_contains($last, 'data-page="1"'), str_contains($last, 'Older')]);
    }
}
