<?php

namespace App\Libraries;

use App\Models\RaceTicketModel;
use Throwable;

/**
 * Saves the tickets and bankers of Racing → Tickets and looks up how their races ended, so their hits can be counted
 * (TicketStats).
 * It reads and writes the race_tickets table only.
 *
 * There is no cron: a ticket is saved when the open page reads its race inside the last two minutes, and results are
 * looked up while that page is open and when the results page opens.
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

    public function __construct(
        private ?RaceTicketModel $tickets = null,
        private ?RacingFeeds $feeds = null,
    ) {
        $this->tickets ??= new RaceTicketModel();
        $this->feeds   ??= new RacingFeeds();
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
     * @param array  $tickets ExoticChances::forRace() of $race
     * @param string $date    the meeting's own date, as the race list gives it
     * @param int    $bar     the bar (ExoticChances::BARS) and the trifecta size (ExoticChances::TRIFECTA_BETS) chosen on the
     * @param int    $bets    page: they decide which bets it called strong
     */
    public function save(string $raceId, array $race, ?string $asOf, array $tickets, string $date, int $bar, int $bets): void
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
            'quinella_strong' => (int) TicketStats::strong($saved, 'q3', $bar),
            'trifecta_strong' => (int) TicketStats::strong($saved, "t{$bets}", $bar),
            'bankers'         => count($tickets['bankers']),
            'odds'            => json_encode(array_column($tickets['runners'], 'odds', 'number')),
            'tickets'         => json_encode($saved),
            'check_at'        => $time($start + self::FIRST_LOOK),
        ]);
    }

    /**
     * The bets and bankers of a race as they are saved, and as TicketStats reads them.
     *
     * @param array $tickets ExoticChances::forRace()
     */
    public static function slim(array $tickets): array
    {
        $slim = static fn (array $t): array => ['chance' => round($t['chance'], 5)] + $t;

        return [
            'quinella' => array_map($slim, $tickets['quinella']['pairs']),
            'trifecta' => array_map($slim, $tickets['trifecta']['tickets']),
            'bankers'  => array_map($slim, $tickets['bankers']),
        ];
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
