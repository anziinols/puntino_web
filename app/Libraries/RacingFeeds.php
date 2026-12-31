<?php

namespace App\Libraries;

use CurlHandle;
use RuntimeException;

/**
 * Server-side access to the racing data feed, for the dashboard, the form guide, the tickets and the AI chat.
 * Ported from dev_guide/bet_data/proxy.php (the feeds block direct browser requests via CORS).
 *
 * Every public method returns an array ready for JSON, or throws RuntimeException
 * whose code is the HTTP status to send back.
 *
 * Ladbrokes is the only feed of races and odds: PMU, Racing and Sports and Betfair were removed in v0.19.0. The results of the
 * UK greyhound board are read once a day, for the history of the dogs (DogHistory).
 */
class RacingFeeds
{
    private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

    private const LAD_URL = 'https://api.ladbrokes.com.au/affiliates/v1/racing/';

    private const GBGB_URL = 'https://api.gbgb.org.uk/api/results';

    private const FEED_CACHE_SECONDS = 60; // Ladbrokes JSON

    /** Pages asked for at the same time: readAll(). */
    private const TOGETHER = 5;

    public const CATEGORIES = ['T', 'H', 'G']; // Thoroughbred, Harness, Greyhound

    // ---------------- Ladbrokes affiliate feed (no key) ----------------

    public function ladbrokesMeetings(string $date, string $category): array
    {
        return ['source' => 'ladbrokes', 'date' => $date, 'meetings' => $this->ladbrokesMeetingList($date, $date, $category)];
    }

    /**
     * Meetings with at least one race starting within $hours either side of now, whatever their calendar date,
     * so the list does not empty out when the date changes at midnight. Meetings are kept whole (every race),
     * and each carries its own date, for the link to its form guide and for its saved tickets.
     */
    public function ladbrokesMeetingsAround(int $hours, string $category): array
    {
        $now  = time();
        $from = $now - $hours * 3600;
        $to   = $now + $hours * 3600;

        // Ladbrokes files meetings under their local (mostly Australian) date: pad a day each side to be sure
        $meetings = $this->ladbrokesMeetingList(
            gmdate('Y-m-d', $from - 86400),
            gmdate('Y-m-d', $to + 86400),
            $category
        );

        $inWindow = static function (array $race) use ($from, $to): bool {
            $t = $race['start'] ? strtotime((string) $race['start']) : false;

            return $t !== false && $t >= $from && $t <= $to;
        };
        $meetings = array_values(array_filter($meetings, static fn ($m) => array_filter($m['races'], $inWindow) !== []));

        return [
            'source'   => 'ladbrokes',
            'from'     => gmdate('c', $from),
            'to'       => gmdate('c', $to),
            'meetings' => $meetings,
        ];
    }

    private function ladbrokesMeetingList(string $dateFrom, string $dateTo, string $category): array
    {
        if (! in_array($category, self::CATEGORIES, true)) {
            throw new RuntimeException('Invalid category. Use T, H or G.', 400);
        }

        $query = http_build_query(['date_from' => $dateFrom, 'date_to' => $dateTo, 'category' => $category]);
        $j     = $this->cachedJson(self::LAD_URL . 'meetings?' . $query, [
            // The feed asks callers to identify themselves
            'From: ' . (env('LADBROKES_FROM') ?: 'puntino'),
            'X-Partner: ' . (env('LADBROKES_PARTNER') ?: 'Puntino'),
        ], 'Ladbrokes');

        $out = [];
        foreach ($j['data']['meetings'] ?? [] as $m) {
            $races = [];
            foreach ($m['races'] ?? [] as $r) {
                $races[] = [
                    'id'       => $r['id'] ?? '',
                    'number'   => $r['race_number'] ?? null,
                    'name'     => $r['name'] ?? '',
                    'start'    => $r['start_time'] ?? null,
                    'distance' => $r['distance'] ?? null,
                    'status'   => $r['status'] ?? '',
                ];
            }
            $out[] = [
                'id'      => $m['meeting'] ?? '',
                'name'    => $m['name'] ?? '',
                'date'    => substr((string) ($m['date'] ?? ''), 0, 10), // the meeting's own date (YYYY-MM-DD)
                'country' => $m['country'] ?? '',
                'state'   => $m['state'] ?? '',
                'group'   => $m['category_name'] ?? '',
                'track'   => $m['track_condition'] ?? '',
                'races'   => $races,
            ];
        }

        return $out;
    }

    // ---------------- One race: runners, odds, result ----------------

    public function ladbrokesRace(string $id): array
    {
        if (! preg_match('/^[0-9a-f-]{36}$/i', $id)) {
            throw new RuntimeException('Invalid race id.', 400);
        }

        $j    = $this->cachedJson(self::LAD_URL . 'events/' . $id, [
            'From: ' . (env('LADBROKES_FROM') ?: 'puntino'),
            'X-Partner: ' . (env('LADBROKES_PARTNER') ?: 'Puntino'),
        ], 'Ladbrokes');
        $d    = $j['data'] ?? [];
        $race = $d['race'] ?? [];

        $runners = [];
        foreach ($d['runners'] ?? [] as $r) {
            if (isset($r['primary_market']) && ! $r['primary_market']) {
                continue;
            }
            $stats = [];
            foreach (($r['jockey_past_performances'] ?? []) ?: [] as $k => $s) {
                if (is_array($s) && ! empty($s['number_of_starts'])) {
                    $label   = $k === 'trainer' ? 'with this trainer' : str_replace('_', ' ', $k);
                    $stats[] = 'Jockey ' . $label . ' (starts:W-2-3): ' . $s['number_of_starts'] . ':'
                        . ($s['number_of_wins'] ?? 0) . '-' . ($s['number_of_seconds'] ?? 0) . '-' . ($s['number_of_thirds'] ?? 0);
                }
            }
            $runners[] = [
                'id'        => $r['entrant_id'] ?? '',
                'number'    => $r['runner_number'] ?? null,
                'name'      => $r['name'] ?? '',
                'barrier'   => $r['barrier'] ?? null,
                'jockey'    => $r['jockey'] ?? '',
                'trainer'   => $r['trainer_name'] ?? '',
                'weight'    => isset($r['weight']['total']) && $r['weight']['total'] !== '' ? $r['weight']['total'] . 'kg' : '',
                'age'       => $r['age'] ?? null,
                'sex'       => $r['sex'] ?? '',
                'form'      => $r['last_twenty_starts'] ?? '',
                // The next three are in the details too, as text; they and the position are here for FirstThreeFit and Roughies
                'speed_map'   => preg_match('/invalid/i', (string) ($r['speedmap']['label'] ?? '')) ? '' : (string) ($r['speedmap']['label'] ?? ''),
                'prize_money' => is_numeric($r['prize_money'] ?? null) ? (float) $r['prize_money'] : null,
                'gear'        => (string) ($r['gear'] ?? ''),
                'barrier_position' => trim((string) ($r['barrier_position'] ?? '')), // harness: "Fr6" = front row, gate 6
                'odds'      => $r['odds']['fixed_win'] ?? null,
                'scratched' => ! empty($r['is_scratched']),
                'silk'      => $r['silk_url_64x64'] ?? '',
                'comment'   => $r['form_comment'] ?? '',
                'details'   => array_values(array_filter([
                    ! empty($r['speedmap']['label']) ? 'Speed map: ' . $r['speedmap']['label'] : '',
                    $this->priceMoves($r),
                    ($r['best_time'] ?? '') !== '' ? 'Best time: ' . $r['best_time'] . 's' : '',
                    ($r['sire'] ?? '') !== '' ? 'Breeding: ' . $r['sire'] . ' – ' . ($r['dam'] ?? '') : '',
                    ($r['gear'] ?? '') !== '' ? 'Gear: ' . $r['gear'] : '',
                    ($r['prize_money'] ?? '') !== '' ? 'Prize money: $' . number_format((float) $r['prize_money']) : '',
                    ($r['owners'] ?? '') !== '' ? 'Owners: ' . $r['owners'] : '',
                    $this->formIndicators($r['form_indicators'] ?? null),
                    ...$stats,
                ])),
                'recent'    => [],
            ];
        }
        usort($runners, static fn ($a, $b) => ($a['number'] ?? 99) <=> ($b['number'] ?? 99));

        // Result (once the race has run): finishing position + margin per runner
        $finish = [];
        foreach ($d['results'] ?? [] as $res) {
            $finish[$res['entrant_id'] ?? ''] = $res;
        }
        foreach ($runners as &$runner) {
            $res                = $finish[$runner['id']] ?? null;
            $runner['position'] = isset($res['position']) ? (int) $res['position'] : null;
            $runner['note']     = ! empty($res['margin_length']) ? $res['margin_length'] . 'L' : '';
        }
        unset($runner);

        // Tote dividends, e.g. "Tote Win (QLD)  6  $24.20"
        $dividends = [];
        foreach ($d['dividends'] ?? [] as $dv) {
            if (! isset($dv['dividend'])) {
                continue;
            }
            $pos = $dv['positions'] ?? [];
            usort($pos, static fn ($a, $b) => ($a['position'] ?? 0) <=> ($b['position'] ?? 0));
            $dividends[] = [
                'label'   => trim(($dv['product_name'] ?? '') . (! empty($dv['tote']) ? ' (' . $dv['tote'] . ')' : '')),
                'runners' => implode('-', array_column($pos, 'runner_number')),
                'amount'  => '$' . number_format((float) $dv['dividend'], 2),
            ];
        }

        // Tips are entrant ids in order: map to runner numbers
        $byId = array_column($runners, 'number', 'id');
        $tips = [];
        foreach ($race['tips'] ?? [] as $tid) {
            if (isset($byId[$tid])) {
                $tips[] = $byId[$tid];
            }
        }

        $surface = ($race['type'] ?? '') === 'T' ? self::surface((string) ($race['meeting_name'] ?? ''), (string) ($race['country'] ?? ''), (string) ($race['description'] ?? '')) : '';

        // When Ladbrokes wrote this reply: a cached one is up to a minute old
        $asOf = strtotime((string) ($j['header']['generated_time'] ?? ''));

        return ['source' => 'ladbrokes', 'as_of' => $asOf !== false ? gmdate('c', $asOf) : null, 'race' => [
            'discipline' => in_array($race['type'] ?? '', self::CATEGORIES, true) ? $race['type'] : '', // T, H or G
            'meeting'    => (string) ($race['meeting_name'] ?? ''),
            'title'    => 'R' . ($race['race_number'] ?? '?') . ' ' . ($race['description'] ?? ''),
            'start'    => isset($race['advertised_start']) ? gmdate('c', (int) $race['advertised_start']) : null,
            'distance' => $race['distance'] ?? null,
            'country'  => (string) ($race['country'] ?? ''),
            'surface'  => preg_match('/^Surface: (\w+)$/', $surface, $m) ? $m[1] : '', // turf, dirt or synthetic; '' = not known
            'status'   => $race['status'] ?? '',
            'info'     => array_values(array_filter([
                ($race['track_condition'] ?? '') !== '' ? 'Track: ' . $race['track_condition'] : '',
                ($race['weather'] ?? '') !== '' ? 'Weather: ' . $race['weather'] : '',
                ($race['rail_position'] ?? '') !== '' ? 'Rail: ' . $race['rail_position'] : '',
                // The course: which way it is run and where, so the AI can weigh track and country form
                $this->direction((string) ($race['track_direction'] ?? '')),
                $surface,
                ! empty($race['track_home_straight']) ? 'Home straight: ' . $race['track_home_straight'] . 'm' : '',
                ($race['country'] ?? '') !== '' ? 'Location: ' . implode(', ', array_unique(array_filter([$race['state'] ?? '', $race['country']]))) : '',
                ($race['group'] ?? '') !== '' ? 'Group: ' . $race['group'] : '',
                // Harness: a mobile (behind the car) or standing start changes what a barrier is worth
                ($race['start_type'] ?? '') !== '' ? 'Start: ' . $race['start_type'] : '',
                isset($race['prize_monies']['total_value']) ? 'Prize: $' . number_format((float) $race['prize_monies']['total_value']) : '',
                $tips ? 'Tips: ' . implode('-', $tips) : '',
            ])),
            'comment'   => $race['comment'] ?? '',
            'runners'   => $runners,
            'resulted'  => $finish !== [],
            'dividends' => $dividends,
        ]];
    }

    // ---------------- Results of the UK greyhound board (no key) ----------------

    /**
     * The meetings of a day in the past with all their races, as the Greyhound Board of Great Britain publishes them. Its terms
     * allow personal, non-commercial use only and no passing on: https://www.gbgb.org.uk/terms-conditions/
     *
     * @return list<array> in the board's own words: trackName, and races with their traps
     */
    public function dogMeetings(string $date): array
    {
        $label = 'the UK greyhound board';
        $ids   = [];
        $page  = 1;
        do {
            $list = $this->read(self::GBGB_URL . '?' . http_build_query(['page' => $page, 'itemsPerPage' => 250, 'date' => $date, 'race_type' => 'race']), [], $label);
            $ids  = array_unique([...$ids, ...array_column($list['items'] ?? [], 'meetingId')]);
        } while ($page++ < ($list['meta']['pageCount'] ?? 0));

        return array_merge(...$this->readAll(array_map(static fn ($id) => self::GBGB_URL . '/meeting/' . (int) $id, $ids), $label)); // each reply is a list of one meeting
    }

    // ---------------- What the feed leaves out, or says in its own words ----------------

    /**
     * "Surface: dirt" for a thoroughbred race, from the venue table (Config\TrackSurfaces) since the feed has no
     * surface. At a venue with several surfaces the race name decides when it names one ("(Turf)", "Polytrack", or
     * "Hurdle" / "Chase" for jumps, run on turf); otherwise the line says the venue has both. '' for unknown venues.
     */
    public static function surface(string $meeting, string $country, string $description): string
    {
        $config   = config('TrackSurfaces');
        $meeting  = trim($meeting);
        $surfaces = null;

        foreach ($config->venues[$country] ?? [] as $name => $list) {
            if (strcasecmp($name, $meeting) === 0) {
                $surfaces = $list;
            }
        }
        if ($surfaces === null && isset($config->countryDefaults[$country])) {
            $suffix   = $config->syntheticSuffix;
            $surfaces = $suffix !== '' && preg_match('/\s' . preg_quote($suffix, '/') . '$/i', $meeting) ? ['synthetic'] : $config->countryDefaults[$country];
        }
        if (! $surfaces) {
            return '';
        }

        if (count($surfaces) > 1) {
            $named = match (true) {
                (bool) preg_match('/\b(?:hurdle|chase|steeplechase|bumper|nh flat|national hunt)\b/i', $description) => 'turf', // jumps
                (bool) preg_match('/\b(?:turf|grass)\b(?!\s+club)/i', $description)                                  => 'turf',
                (bool) preg_match('/\bdirt\b/i', $description)                                                         => 'dirt',
                (bool) preg_match('/\b(?:polytrack|tapeta|all[- ]weather|synthetic|fibresand)\b/i', $description)       => 'synthetic',
                default                                                                                                 => null,
            };
            if ($named === null || ! in_array($named, $surfaces, true)) {
                return 'Surface: ' . implode(' or ', $surfaces) . ' (the venue has both; the feed does not say which this race is on)';
            }
            $surfaces = [$named];
        }

        return 'Surface: ' . $surfaces[0];
    }

    /** "Direction: left-handed (anticlockwise)" from the feed's track_direction, or ''. */
    private function direction(string $dir): string
    {
        return match (strtolower(trim($dir))) {
            ''      => '',
            'left'  => 'Direction: left-handed (anticlockwise)',
            'right' => 'Direction: right-handed (clockwise)',
            default => 'Direction: ' . $dir,
        };
    }

    /**
     * The feed's form flags as one line, e.g. "Form indicators: 4th Up Record, Track / Distance Specialist", with
     * flags against the runner marked "(negative)"; '' when there are none.
     */
    private function formIndicators(mixed $flags): string
    {
        $names = [];
        foreach (is_array($flags) ? $flags : [] as $f) {
            if (is_array($f) && is_string($f['name'] ?? null) && trim($f['name']) !== '') {
                $names[] = trim($f['name']) . (! empty($f['negative']) ? ' (negative)' : '');
            }
        }

        return $names === [] ? '' : 'Form indicators: ' . implode(', ', $names);
    }

    /** Ladbrokes price history as one line (see moveLine()), or ''. */
    public function priceMoves(array $r): string
    {
        $f    = $r['flucs_with_timestamp'] ?? null;
        $open = is_array($f) && is_numeric($f['open']['fluc'] ?? null) ? (float) $f['open']['fluc'] : 0.0;
        $last = is_array($f) && is_array($f['last_six'] ?? null) && $f['last_six'] !== [] ? end($f['last_six']) : null;
        $now  = is_array($last) && is_numeric($last['fluc'] ?? null) ? (float) $last['fluc'] : 0.0;

        $line = self::moveLine($open, $now);

        return $line . ($line !== '' && ! empty($r['mover']) ? ', market mover' : '');
    }

    /**
     * A price move in words, e.g. "Price moves: opened $26, now $11 (firmed)", or '' without both prices.
     * Firming/drifting is a move of more than 10% from the opening price.
     */
    public static function moveLine(float $open, float $now): string
    {
        if ($open <= 1 || $now <= 1) {
            return '';
        }

        $money = static fn (float $v): string => '$' . rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
        $trend = $now < $open * 0.9 ? 'firmed' : ($now > $open * 1.1 ? 'drifted' : 'steady');

        return 'Price moves: opened ' . $money($open) . ', now ' . $money($now) . " ({$trend})";
    }

    // ---------------- HTTP helpers ----------------

    private function cachedJson(string $url, array $headers, string $label): array
    {
        $key = 'racing_feed_' . md5($url);
        if (is_array($j = cache($key))) {
            return $j;
        }

        $j = $this->read($url, $headers, $label);
        cache()->save($key, $j, self::FEED_CACHE_SECONDS);

        return $j;
    }

    private function read(string $url, array $headers, string $label): array
    {
        return $this->decoded($this->request('GET', $url, array_merge(['Accept: application/json'], $headers)), $label);
    }

    /** The JSON of several pages, a few of them asked for at the same time. All or nothing. */
    private function readAll(array $urls, string $label): array
    {
        $pages = [];
        foreach (array_chunk($urls, self::TOGETHER) as $some) {
            $handles = array_map(fn (string $url) => $this->handle('GET', $url, ['Accept: application/json']), $some);
            $multi   = curl_multi_init();
            array_walk($handles, static fn ($ch) => curl_multi_add_handle($multi, $ch));
            do {
                $state = curl_multi_exec($multi, $running);
                curl_multi_select($multi);
            } while ($running && $state === CURLM_OK);
            while (curl_multi_info_read($multi)) {
                // so that curl_error() knows what went wrong with each
            }
            foreach ($handles as $ch) {
                $pages[] = $this->decoded($this->reply($ch, curl_multi_getcontent($ch)), $label);
            }
        }

        return $pages;
    }

    /** @param array $r request() */
    private function decoded(array $r, string $label): array
    {
        if ($r['error'] !== '') {
            throw new RuntimeException("Could not reach {$label}: " . $r['error'], 502);
        }

        $j = json_decode($r['body'], true);
        if ($r['status'] !== 200 || ! is_array($j)) {
            throw new RuntimeException("{$label} returned HTTP {$r['status']} without valid JSON.", 502);
        }

        return $j;
    }

    private function request(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        $ch = $this->handle($method, $url, $headers, $body);

        return $this->reply($ch, curl_exec($ch));
    }

    private function handle(string $method, string $url, array $headers, ?string $body = null): CurlHandle
    {
        if (! function_exists('curl_init')) {
            throw new RuntimeException('The PHP cURL extension is not enabled on this server.', 500);
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 25,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_ENCODING       => '', // accept gzip/deflate
            CURLOPT_USERAGENT      => self::USER_AGENT,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        return $ch;
    }

    /** @return array{status: int, body: string, error: string} */
    private function reply(CurlHandle $ch, string|bool|null $body): array
    {
        return ['status' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'body' => (string) $body, 'error' => curl_error($ch)];
    }
}
