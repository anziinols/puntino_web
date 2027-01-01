<?php

namespace App\Controllers;

use App\Libraries\DogTrial;
use App\Libraries\ExoticChances;
use App\Libraries\RacingFeeds;
use App\Libraries\TicketNotifier;
use App\Libraries\TicketPatterns;
use App\Libraries\TicketService;
use App\Libraries\TicketStats;
use App\Libraries\WebPush;
use App\Models\PushSubscriptionModel;
use App\Models\RaceChatModel;
use App\Models\RaceTicketModel;
use RuntimeException;
use Throwable;

/**
 * The races and their tickets: how likely a quinella and a trifecta are in each coming race, worked out from the current odds
 * (ExoticChances), and the tickets most likely to hit; for UK greyhounds also our own 3 (DogHistory). Each race's tickets are saved
 * from its last odds (TicketService) and counted once it has run (TicketStats). They call no AI. Devices that asked for it are told about bankers and strong tickets
 * (TicketNotifier; TicketAlerts turns that on and off).
 * GET dashboard           the next races; its script lists them (racing/feed) and marks them by their tickets
 * GET form-guide          a race's form guide with its tickets, opened from there with ?date=&category=&meeting=&race=, which
 *                         its script reads; date = the meeting's own date
 * GET tickets/race?id=    one race's chances and tickets now, saved when its odds are late (JSON; date = the meeting's date,
 *                         bar, quinella and trifecta = the bar for a strong ticket and the tickets chosen on the page; for
 *                         'all' it is saved with the defaults). With form=1 the race card too, and once the race is closed
 *                         the tickets that were saved for it, set against the result
 * GET tickets/saved       the Results tab of the dashboard: the saved races one by one, with their results (JSON with the cards as HTML; filters
 *                         in the query string; bar and trifecta can be 'all')
 * GET analysis            how the saved tickets did, all together, the patterns in them (TicketPatterns), and the AI's picks beside ours (filters in the
 *                         query string: without a bar all races count, and quinella and trifecta can be 'all')
 * POST tickets/settle     look for the results of saved tickets, a few at a time (JSON)
 */
class Tickets extends BaseController
{
    /** Saved races on one page of the Results tab. */
    private const PER_PAGE = 25;

    public function index()
    {
        return view('tickets_race_index', [
            'name'    => session()->get('name'),
            'saving'  => (new RaceTicketModel())->ready(),
            'watched' => TicketService::isWatched(),
            'pushKey' => $this->pushKey(),
        ]);
    }

    public function form()
    {
        if (! is_string($this->request->getGet('race')) && ! is_string($this->request->getGet('meeting'))) {
            return redirect()->to(site_url('dashboard')); // that is where a race is chosen
        }

        return view('formguide_viewer_index');
    }

    public function race()
    {
        session()->close(); // the dashboard asks for several races at once: do not hold the session lock
        $id = (string) $this->request->getGet('id');

        try {
            $feed = (new RacingFeeds())->ladbrokesRace($id);
        } catch (RuntimeException $e) {
            return $this->reply($e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 500, ['error' => $e->getMessage()]);
        }

        $race    = $feed['race'];
        $tickets = (new TicketService())->tickets($race);
        $late    = $tickets !== null && TicketService::isLate($race, $feed['as_of']);
        if ($late) {
            (new TicketNotifier())->race($id, $race, $tickets);
        }

        return $this->reply(200, [
            'status'  => $race['status'],
            'start'   => $race['start'],
            'as_of'   => $feed['as_of'],
            'field'   => count(array_filter($race['runners'], static fn ($r) => empty($r['scratched']))),
            'tickets' => $tickets,
            'reason'  => ExoticChances::unavailableReason($race), // why there is no ticket
            'late'    => $late,
            'saved'   => $late && $this->save($id, $feed, $tickets),
        ] + ($this->request->getGet('form') === null ? [] : ['race' => $race, 'kept' => $this->kept($id, $race)]));
    }

    public function saved()
    {
        session()->close(); // as in race()
        $model   = new RaceTicketModel();
        $filters = $this->filters();
        $noBar   = $this->request->getGet('bar') === 'all';
        if ($noBar) {
            $filters['races'] = 'all';
        }
        $listed  = $this->listed($model->ready() ? $model->saved($filters) : [], $filters);
        $pages   = max(1, (int) ceil(count($listed) / self::PER_PAGE));
        $page    = min($pages, max(1, (int) $this->request->getGet('page')));

        return $this->reply(200, ['page' => $page, 'html' => view('tickets_results_list', [
            'filters' => $filters,
            'bar'     => $noBar ? null : $filters['bar'],
            'total'   => count($listed),
            'rows'    => array_slice($listed, ($page - 1) * self::PER_PAGE, self::PER_PAGE),
            'page'    => $page,
            'pages'   => $pages,
        ])]);
    }

    public function analysis()
    {
        $model   = new RaceTicketModel();
        $chats   = new RaceChatModel();
        $filters = $this->filters();
        if ($this->oneOf('bar', ExoticChances::BARS, 0) === 0) {
            $filters['races'] = 'all'; // no bar: every race counts
        }
        $rows     = $model->ready() ? $model->saved($filters) : [];
        $stats    = TicketStats::build($rows, $filters);
        $patterns = TicketPatterns::build($stats['counted'], $filters);
        unset($stats['counted']); // the races themselves are not for the page

        return view('tickets_analysis_index', [
            'filters'  => $filters,
            'saving'   => $model->ready(),
            'pending'  => $model->ready() ? $model->countDue() : 0,
            'stats'    => $stats,
            'patterns' => $patterns,
            'trial'    => in_array($filters['discipline'], ['', 'G'], true) ? (new DogTrial())->totals($filters['from'], $filters['to']) : TicketStats::noOwn(),
            'ai'       => TicketStats::againstAi($rows, $chats->ready() ? $chats->picks() : [], $filters),
            'total'    => count($this->listed($rows, $filters)),
        ]);
    }

    public function settle()
    {
        if ($this->throttled('tickets-settle', 30)) {
            return $this->reply(429, ['error' => 'Checking too often. Wait a moment and try again.']);
        }
        session()->close(); // the feed can be slow: do not hold the session lock

        // Each race read leaves a file that is good for one minute and then stays on disk: clear them while the page is open
        cache()->deleteMatching('racing_feed_*');

        return $this->reply(200, (new TicketService())->settle() + ['csrf_token' => csrf_hash()]);
    }

    /** What a browser needs to ask for notifications; null = they are paused or the server cannot send any, '' = their tables do not exist yet. */
    private function pushKey(): ?string
    {
        if (! config('Puntino')->ticketAlerts) {
            return null;
        }
        try {
            return (new PushSubscriptionModel())->ready() ? (new WebPush())->publicKey() : '';
        } catch (Throwable $e) {
            log_message('error', 'Tickets: no notifications: {msg}', ['msg' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * For the form guide of a race that can no longer be bet on: the tickets that were saved for it. Null = it is still open, or
     * none were saved.
     *
     * @return array{card: string, settled: bool, runners: list<array>, bankers: list<array>, roughies: list<array>}|null card = the
     *     tickets set against the result, as HTML; settled = the result is known, or there will be none; the runners with their
     *     chances, the bankers and the roughies as they were saved
     */
    private function kept(string $id, array $race): ?array
    {
        if (strcasecmp($race['status'], 'Open') === 0 || ! (new RaceTicketModel())->ready()) {
            return null;
        }
        $row = (new TicketService())->saved($id);
        if ($row === null) {
            return null;
        }
        $filters = $this->filters();
        $tickets = json_decode($row['tickets'], true);

        return [
            'card' => view('tickets_results_card', ['r' => $row, 'bets' => TicketStats::headings($filters), 'strong' => false, 'first3' => $filters['first3'],
                'bar' => $this->request->getGet('bar') === 'all' ? null : $filters['bar'], 'inForm' => true]),
            'settled'  => $row['status'] !== null,
            'runners'  => TicketStats::runners($row),
            'bankers'  => $tickets['bankers'],
            'roughies' => $tickets['roughies'] ?? [],
        ];
    }

    /** False when the ticket could not be saved: the page still shows it. */
    private function save(string $id, array $feed, array $tickets): bool
    {
        ['bar' => $bar, 'quinella' => $quinella, 'trifecta' => $trifecta] = $this->filters();

        try {
            (new TicketService())->save($id, $feed['race'], $feed['as_of'], $tickets, (string) $this->request->getGet('date'),
                $bar, $quinella === 'all' ? 'qgrow' : $quinella, $trifecta === 'all' ? 'tgrow' : $trifecta);

            return true;
        } catch (Throwable $e) {
            log_message('error', 'Tickets: race {race} was not saved: {msg}', ['race' => $id, 'msg' => $e->getMessage()]);

            return false;
        }
    }

    /** The saved races these choices are about. */
    private function listed(array $rows, array $filters): array
    {
        return array_filter($rows, static fn ($r) => TicketStats::listed($r, $filters));
    }

    /** The choices of the page in the query string, checked; anything unknown becomes the default. A bet can be 'all': every size side by side. */
    private function filters(): array
    {
        $val    = fn (string $k) => is_scalar($v = $this->request->getGet($k)) ? trim((string) $v) : '';
        $date   = static fn (string $v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) ? $v : '';
        $ticket = static fn (string $bet, string $default) => $val($bet) === 'all' || (TicketStats::TICKETS[$val($bet)]['bet'] ?? '') === $bet ? $val($bet) : $default;

        return [
            'races'      => $val('races') === 'all' ? 'all' : 'strong',
            'bar'        => $this->oneOf('bar', ExoticChances::BARS, ExoticChances::BAR),
            'first3'     => $this->oneOf('first3', ExoticChances::TOP3_BARS, ExoticChances::TOP3_BAR),
            'discipline' => implode('', array_intersect(array_keys(TicketStats::DISCIPLINES), str_split($val('discipline')))), // the Results tab can ask for two: "TG"
            'quinella'   => $ticket('quinella', 'qgrow'),
            'trifecta'   => $ticket('trifecta', 'tgrow'),
            'from'       => $date($val('from')),
            'to'         => $date($val('to')),
        ];
    }

    /** A number in the query string, when it is one of the choices. */
    private function oneOf(string $key, array $choices, int $default): int
    {
        $value = $this->request->getGet($key);

        return is_numeric($value) && in_array((int) $value, $choices, true) ? (int) $value : $default;
    }

    private function reply(int $status, array $body)
    {
        return $this->response->setStatusCode($status)->setHeader('Cache-Control', 'no-store')->setJSON($body);
    }
}
