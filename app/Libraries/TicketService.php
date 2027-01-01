<?php

namespace App\Libraries;

use App\Models\RaceTicketModel;
use Throwable;

/**
 * Gives the tickets of the races, saves them with their bankers and looks up how their races ended, so their hits can be counted
 * (TicketStats).
 * It writes the race_tickets table only.
 *
 * A ticket is saved when its race is read inside the last two minutes: by an open dashboard or form guide, and with no page
 * open by watch(), when the system's scheduler runs php spark tickets:watch every minute. Results are looked up by all of
 * them, and when the analysis page opens.
 */
class TicketService
{
    /** Odds this many seconds before the start, or later, are as good as the final ones: two minutes, to the nearest minute. */
    private const LATE = 150;

    /** A race is first looked up this long after its listed start; while something is missing, again each time it is twice as long ago. */
    private const FIRST_LOOK = 10 * MINUTE;

    /** Dividends come with the result, up to some three hours later (overseas), or never: not looked for after this long. */
    private const DIVIDENDS_UNTIL = 12 * HOUR;

    /** The feed drops a race after about two weeks: without a result by then there will be none. */
    private const GIVE_UP = 14 * DAY;

    /** No new lookup is started after this many seconds, so a slow feed cannot hold a request for long. */
    private const MAX_SECONDS = 10;

    /** Most races start a little late: the background check reads them this long after their time, as the page does. */
    private const WATCH_AFTER = 8 * MINUTE;

    /** The background check asks for the list of races this often, and starts no new race after this many seconds. */
    private const LIST_EVERY  = 3 * MINUTE;
    private const WATCH_SECONDS = 40;

    public function __construct(
        private ?RaceTicketModel $tickets = null,
        private ?RacingFeeds $feeds = null,
        private ?DogHistory $dogs = null,
    ) {
        $this->tickets ??= new RaceTicketModel();
        $this->feeds   ??= new RacingFeeds();
        $this->dogs    ??= new DogHistory();
    }

    /**
     * The tickets of a race: ExoticChances::forRace(). Those of UK greyhounds go by the odds and by how each dog ran before: 'own' says
     * why (DogHistory::ownThree(), with picks = true). All others, and these too while the history of the dogs is not here, go by the
     * odds alone. Null = the race has none.
     *
     * @param array $race RacingFeeds::ladbrokesRace()['race']
     */
    public function tickets(array $race): ?array
    {
        if (ExoticChances::unavailableReason($race) !== null) {
            return null;
        }

        try {
            $own = $this->dogs->ownThree($race);
        } catch (Throwable $e) { // a race never goes without its tickets because of them
            log_message('error', 'Tickets: no own 3 for {race}: {msg}', ['race' => "{$race['meeting']} {$race['title']}", 'msg' => $e->getMessage()]);
            $own = null;
        }
        if ($own === null) {
            return ExoticChances::forRace($race);
        }
        $picks = config('Puntino')->ownPicks;

        return ExoticChances::forRace(($picks ? ['push' => $own['push']] : []) + $race) + ['own' => ['picks' => $picks] + $own];
    }

    /**
     * True when a race can still be bet on and its odds are from the last two minutes: only those tickets are saved.
     *
     * @param array   $race RacingFeeds::ladbrokesRace()['race']
     * @param ?string $asOf when the feed wrote the odds; null = just now
     */
    public static function isLate(array $race, ?string $asOf): bool
    {
        $start = strtotime((string) ($race['start'] ?? ''));

        return $start !== false && strcasecmp((string) ($race['status'] ?? ''), 'Open') === 0
            && ($asOf === null ? time() : strtotime($asOf)) >= $start - self::LATE;
    }

    /**
     * Saves a race's tickets and bankers, unless better ones are already saved (RaceTicketModel::keep()).
     *
     * @param array  $tickets tickets() of $race
     * @param string $date    the meeting's own date, as the race list gives it
     * @param int    $bar     the bar (ExoticChances::BARS) and the tickets (TicketStats::TICKETS) chosen on the page: they decide
     *                        which bets it called strong
     */
    public function save(string $raceId, array $race, ?string $asOf, array $tickets, string $date, int $bar = ExoticChances::BAR, string $quinella = 'qgrow', string $trifecta = 'tgrow'): void
    {
        $start = strtotime((string) $race['start']);
        $time  = static fn (int $t): string => date('Y-m-d H:i:s', $t);
        $saved = self::slim($tickets);

        $this->tickets->keep([
            'race_id'         => $raceId,
            'race_date'       => abs((int) strtotime($date) - $start) <= 2 * DAY ? date('Y-m-d', strtotime($date)) : date('Y-m-d', $start),
            'race_start'      => $time($start),
            'meeting'         => mb_substr((string) $race['meeting'], 0, 120),
            'race_title'      => mb_substr((string) $race['title'], 0, 255),
            'discipline'      => $race['discipline'],
            'field'           => count($tickets['runners']),
            'odds_at'         => $time($asOf === null ? time() : strtotime($asOf)),
            'quinella_strong' => (int) TicketStats::strong($saved, $quinella, $bar),
            'trifecta_strong' => (int) TicketStats::strong($saved, $trifecta, $bar),
            'bankers'         => count($tickets['bankers']),
            'odds'            => json_encode(array_column($tickets['runners'], 'odds', 'number')),
            'tickets'         => json_encode($saved + ['country' => (string) ($race['country'] ?? '')]), // the country is for TicketPatterns
            'check_at'        => $time($start + self::FIRST_LOOK),
        ]);
    }

    /**
     * The bets and bankers of a race, the fit of its first 3, its roughies, what goes outside our five and our own 3 as they are saved, and as TicketStats reads them.
     *
     * @param array $tickets tickets()
     */
    public static function slim(array $tickets): array
    {
        $slim    = static fn (array $t): array => ['chance' => round($t['chance'], 5)] + $t;
        $weighed = static fn (array $x): array => ['said' => round($x['said'], 5)] + $slim($x); // against what the odds alone say

        return [
            'quinella' => array_map($slim, $tickets['quinella']['pairs']),
            'trifecta' => array_map($slim, $tickets['trifecta']['tickets']),
            'bankers'  => array_map($slim, $tickets['bankers']),
            'fit'      => ['score' => round($tickets['fit']['score'], 3)] + $tickets['fit'],
            'roughies' => array_map($weighed, $tickets['roughies']),
            'outside'  => [
                'any'     => round($tickets['outside']['any'], 5),
                'places'  => array_map(static fn (array $p): array => ['runners' => array_map($slim, $p['runners'])] + $slim($p), $tickets['outside']['places']),
                'runners' => array_map($weighed, $tickets['outside']['runners']),
            ],
        ] + (isset($tickets['own']) ? ['own' => ['runners' => array_map($weighed, $tickets['own']['runners'])] + $slim($tickets['own'])] : []);
    }

    // ---------------- The background check ----------------

    /**
     * Reads the races that are about to start, saves their tickets, sends their notifications and looks for results.
     *
     * @return array{races: int, saved: int, sent: int, settled: int}|null saved = races with a ticket on late odds; null =
     *     the check of a minute ago is still running
     */
    public function watch(?TicketNotifier $notifier = null): ?array
    {
        $lock = fopen(self::watchFile(), 'c');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            return null;
        }
        touch(self::watchFile());
        $notifier ??= new TicketNotifier();
        $from       = microtime(true);
        $did        = ['races' => 0, 'saved' => 0, 'sent' => 0, 'settled' => 0];

        foreach ($this->aboutToStart() as $r) {
            if (microtime(true) - $from > self::WATCH_SECONDS) {
                break;
            }
            $did['races']++;

            try {
                ['race' => $race, 'as_of' => $asOf] = $this->feeds->ladbrokesRace($r['id']);
                $tickets = self::isLate($race, $asOf) ? $this->tickets($race) : null;
                if ($tickets === null) {
                    continue;
                }
                $did['sent'] += $notifier->race($r['id'], $race, $tickets); // first: a race is about to start
                $this->save($r['id'], $race, $asOf, $tickets, $r['date']);
                $did['saved']++;
            } catch (Throwable $e) {
                log_message('warning', 'Tickets: background check of race {race}: {msg}', ['race' => $r['id'], 'msg' => $e->getMessage()]);
            }
        }

        $did['settled'] = $this->settle()['settled'];
        cache()->deleteMatching('racing_feed_*'); // each reply is good for a minute and then stays on disk
        fclose($lock);

        return $did;
    }

    /** Did the background check run in the last three minutes? */
    public static function isWatched(): bool
    {
        return is_file(self::watchFile()) && filemtime(self::watchFile()) > time() - 3 * MINUTE;
    }

    /** Locked while a check runs; its time is that of the last check. */
    private static function watchFile(): string
    {
        return WRITEPATH . 'cache' . DIRECTORY_SEPARATOR . 'tickets-watch.lock';
    }

    /** @return list<array{id: string, date: string, start: int}> races whose odds are late, or soon will be; earliest first */
    private function aboutToStart(): array
    {
        $races = cache('tickets_watch_races');
        if (! is_array($races)) {
            $races  = [];
            $failed = false;
            foreach (RacingFeeds::CATEGORIES as $type) {
                try {
                    foreach ($this->feeds->ladbrokesMeetingsAround(1, $type)['meetings'] as $meeting) {
                        foreach ($meeting['races'] as $race) {
                            $races[] = ['id' => $race['id'], 'date' => $meeting['date'], 'start' => (int) strtotime((string) $race['start'])];
                        }
                    }
                } catch (Throwable $e) {
                    $failed = true;
                    log_message('warning', 'Tickets: background check, list of {type} races: {msg}', ['type' => $type, 'msg' => $e->getMessage()]);
                }
            }
            if (! $failed) {
                cache()->save('tickets_watch_races', $races, self::LIST_EVERY);
            }
        }

        $now   = time();
        $races = array_filter($races, static fn ($r) => $r['start'] > $now - self::WATCH_AFTER && $r['start'] <= $now + self::LATE);
        usort($races, static fn ($a, $b) => $a['start'] <=> $b['start']);

        return $races;
    }

    // ---------------- Results ----------------

    /** The saved tickets of a race, with its result: looked up now while that or the dividends are missing. Null = none were saved. */
    public function saved(string $raceId): ?array
    {
        $row = $this->tickets->where('race_id', $raceId)->first();
        if ($row !== null && $row['check_at'] !== null && $this->lookUp($row)) { // its result or its dividends are still missing
            $row = $this->tickets->find($row['id']);
        }

        return $row === null ? null : TicketStats::complete($row);
    }

    /**
     * Looks up the tickets that are due, a few at a time.
     *
     * @return array{checked: int, settled: int, remaining: int} settled = tickets that got a result or dividends now
     */
    public function settle(int $limit = 6): array
    {
        $checked = $settled = 0;
        $from    = microtime(true);

        foreach ($this->tickets->due($limit) as $row) {
            if (microtime(true) - $from > self::MAX_SECONDS) {
                break;
            }
            $checked++;
            $settled += $this->lookUp($row) ? 1 : 0;
        }

        return ['checked' => $checked, 'settled' => $settled, 'remaining' => $this->tickets->countDue()];
    }

    /** True when the race's result or its dividends were found now. */
    private function lookUp(array $row): bool
    {
        try {
            $race = $this->feeds->ladbrokesRace($row['race_id'])['race'];
        } catch (Throwable $e) {
            log_message('warning', 'Tickets: could not check race {race}: {msg}', ['race' => $row['race_id'], 'msg' => $e->getMessage()]);
            $race = [];
        }

        $age    = time() - strtotime($row['race_start']);
        $result = self::result($race, array_keys(json_decode($row['odds'], true)));
        $status = $row['status'] ?? match (true) {
            $result !== null                                                        => 'resulted',
            (bool) preg_match('/abandon|annul/i', (string) ($race['status'] ?? '')) => 'abandoned',
            $age > self::GIVE_UP                                                    => 'unavailable',
            default                                                                 => null,
        };
        $dividends = $status === 'resulted' ? self::dividends($race) : [];

        $found = $row['status'] === null && $status !== null ? ['status' => $status, 'result' => $result === null ? null : json_encode($result)] : [];
        if ($dividends !== []) {
            $found['dividends'] = json_encode($dividends);
        }
        $missing = $status === null || ($status === 'resulted' && $dividends === [] && $age < self::DIVIDENDS_UNTIL);
        $this->tickets->update($row['id'], $found + ['check_at' => $missing ? date('Y-m-d H:i:s', time() + max(self::FIRST_LOOK, $age)) : null]);

        return $found !== [];
    }

    /**
     * An official result: finishing places by runner number, and which of the ticket's runners were scratched after it was
     * saved. Null until the feed calls it final and has the first three.
     *
     * @param list<int|string> $runners the runners in the race when the ticket was saved
     *
     * @return array{places: array<int|string, int>, scratched: list<int|string>}|null
     */
    private static function result(array $race, array $runners): ?array
    {
        if (strcasecmp((string) ($race['status'] ?? ''), 'Final') !== 0) {
            return null;
        }

        $places = array_filter(array_column($race['runners'], 'position', 'number'));
        asort($places);

        return count($places) < 3 ? null : [
            'places'    => $places,
            'scratched' => array_values(array_intersect(array_column(array_filter($race['runners'], static fn ($r) => ! empty($r['scratched'])), 'number'), $runners)),
        ];
    }

    /**
     * What $1 on each winning combination paid: the average of the totes, as in the test on past races.
     *
     * @return array<string, array<string, float>> 'quinella' and 'trifecta' => combination (TicketStats::combination()) => dividend
     */
    private static function dividends(array $race): array
    {
        $paid = [];
        foreach ($race['dividends'] ?? [] as $d) { // e.g. label "Quinella (NSW)", runners "4-2", amount "$1,234.50"
            $amount = (float) str_replace(['$', ','], '', $d['amount']);
            if ($amount > 0 && preg_match('/^(Quinella|Trifecta)\b/', $d['label'], $m)) {
                $bet = strtolower($m[1]);
                $paid[$bet][TicketStats::combination($bet, explode('-', $d['runners']))][] = $amount;
            }
        }

        return array_map(static fn ($bets) => array_map(static fn ($totes) => round(array_sum($totes) / count($totes), 2), $bets), $paid);
    }
}
