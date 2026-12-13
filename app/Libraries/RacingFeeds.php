<?php

namespace App\Libraries;

use RuntimeException;

/**
 * Server-side access to the racing data feeds shown on the dashboard.
 * Ported from dev_guide/bet_data/proxy.php (the feeds block direct browser requests via CORS).
 *
 * Every public method returns an array ready for JSON, or throws RuntimeException
 * whose code is the HTTP status to send back.
 *
 * Betfair credentials come from .env: BETFAIR_APP_KEY, BETFAIR_USERNAME, BETFAIR_PASSWORD.
 */
class RacingFeeds
{
    private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

    private const RAS_URL = 'https://www.racingandsports.com.au/todays-racing-json-v2';
    private const LAD_URL = 'https://api.ladbrokes.com.au/affiliates/v1/racing/';
    private const PMU_URL = 'https://online.turfinfo.api.pmu.fr/rest/client/1/programme/';

    // Accounts registered in Australia/NZ log in at https://identitysso.betfair.com.au/api/login
    private const BF_LOGIN_URL = 'https://identitysso.betfair.com/api/login';
    private const BF_API_URL   = 'https://api.betfair.com/exchange/betting/rest/v1.0/';
    private const BF_COUNTRIES = ['GB', 'IE', 'AU', 'NZ', 'US', 'FR', 'ZA'];
    private const BF_MAX_MARKETS = 20;

    private const RAS_CACHE_SECONDS  = 60;        // avoid hammering RAS (and Cloudflare)
    private const FEED_CACHE_SECONDS = 60;        // Ladbrokes / PMU JSON
    private const BF_SESSION_SECONDS = 3 * 3600;  // reuse the Betfair session token

    public const CATEGORIES = ['T', 'H', 'G']; // Thoroughbred, Harness, Greyhound

    // ---------------- Racing and Sports ----------------

    public function ras(): array
    {
        $cached = cache('racing_ras');
        if (is_array($cached)) {
            // age = seconds since fetch, so the page can correct "Remaining" countdowns
            return ['source' => 'ras', 'cached' => true, 'age' => time() - $cached['t'], 'data' => $cached['data']];
        }

        $r = $this->request('GET', self::RAS_URL, [
            'Accept: application/json, text/plain, */*',
            'Accept-Language: en-AU,en;q=0.9',
            'Referer: https://www.racingandsports.com.au/',
        ]);
        if ($r['error'] !== '') {
            throw new RuntimeException('Could not reach Racing and Sports: ' . $r['error'], 502);
        }

        $data = json_decode($r['body'], true);
        if ($r['status'] !== 200 || ! is_array($data)) {
            $hint = stripos($r['body'], 'cloudflare') !== false
                ? ' Cloudflare blocked the server request; try again later.'
                : '';
            throw new RuntimeException("Racing and Sports returned HTTP {$r['status']} without valid JSON.{$hint}", 502);
        }

        cache()->save('racing_ras', ['t' => time(), 'data' => $data], self::RAS_CACHE_SECONDS);

        return ['source' => 'ras', 'cached' => false, 'age' => 0, 'data' => $data];
    }

    // ---------------- Ladbrokes affiliate feed (no key) ----------------

    public function ladbrokesMeetings(string $date, string $category): array
    {
        if (! in_array($category, self::CATEGORIES, true)) {
            throw new RuntimeException('Invalid category. Use T, H or G.', 400);
        }

        $query = http_build_query(['date_from' => $date, 'date_to' => $date, 'category' => $category]);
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
                'country' => $m['country'] ?? '',
                'state'   => $m['state'] ?? '',
                'group'   => $m['category_name'] ?? '',
                'track'   => $m['track_condition'] ?? '',
                'races'   => $races,
            ];
        }

        return ['source' => 'ladbrokes', 'date' => $date, 'meetings' => $out];
    }

    // ---------------- PMU turfinfo feed (no key) ----------------

    public function pmuMeetings(string $date): array
    {
        [$y, $m, $d] = explode('-', $date);
        $j = $this->cachedJson(self::PMU_URL . $d . $m . $y, [], 'PMU'); // PMU wants DDMMYYYY

        $out = [];
        foreach ($j['programme']['reunions'] ?? [] as $re) {
            $races = [];
            foreach ($re['courses'] ?? [] as $c) {
                $races[] = [
                    'id'       => 'R' . $re['numOfficiel'] . 'C' . $c['numOrdre'],
                    'number'   => $c['numOrdre'],
                    'name'     => $c['libelle'] ?? '',
                    'start'    => isset($c['heureDepart']) ? gmdate('c', intdiv((int) $c['heureDepart'], 1000)) : null,
                    'distance' => $c['distance'] ?? null,
                    'status'   => $c['statut'] ?? '',
                ];
            }
            $out[] = [
                'id'      => 'R' . $re['numOfficiel'],
                'name'    => 'R' . $re['numOfficiel'] . ' ' . ($re['hippodrome']['libelleCourt'] ?? ''),
                'country' => $re['pays']['code'] ?? '',
                'state'   => '',
                'group'   => implode('/', $re['disciplinesMere'] ?? []),
                'track'   => '',
                'races'   => $races,
            ];
        }

        return ['source' => 'pmu', 'date' => $date, 'meetings' => $out];
    }

    // ---------------- Betfair Exchange (needs credentials) ----------------

    public function betfair(): array
    {
        if ($this->bfAppKey() === '' || (string) env('BETFAIR_USERNAME') === '' || (string) env('BETFAIR_PASSWORD') === '') {
            throw new RuntimeException('Betfair is not configured. Set BETFAIR_APP_KEY, BETFAIR_USERNAME and BETFAIR_PASSWORD in the .env file.', 500);
        }

        // 1) Upcoming horse-racing WIN markets
        $catalogue = $this->bfCall('listMarketCatalogue', [
            'filter' => [
                'eventTypeIds'    => ['7'], // 7 = Horse Racing
                'marketCountries' => self::BF_COUNTRIES,
                'marketTypeCodes' => ['WIN'],
                'marketStartTime' => ['from' => gmdate('Y-m-d\TH:i:s\Z')],
            ],
            'sort'             => 'FIRST_TO_START',
            'maxResults'       => self::BF_MAX_MARKETS,
            'marketProjection' => ['EVENT', 'RUNNER_DESCRIPTION', 'MARKET_START_TIME'],
        ]);

        // 2) Best back/lay prices for those markets
        $books = [];
        $ids   = array_column($catalogue, 'marketId');
        if ($ids) {
            foreach ($this->bfCall('listMarketBook', ['marketIds' => $ids, 'priceProjection' => ['priceData' => ['EX_BEST_OFFERS']]]) as $b) {
                $books[$b['marketId']] = $b;
            }
        }

        // 3) Merge into a simple shape for the page
        $markets = [];
        foreach ($catalogue as $m) {
            $book   = $books[$m['marketId']] ?? [];
            $prices = [];
            foreach ($book['runners'] ?? [] as $rb) {
                $prices[$rb['selectionId']] = [
                    'status' => $rb['status'] ?? '',
                    'back'   => $rb['ex']['availableToBack'][0]['price'] ?? null,
                    'lay'    => $rb['ex']['availableToLay'][0]['price'] ?? null,
                ];
            }

            $runners = [];
            foreach ($m['runners'] ?? [] as $run) {
                $p         = $prices[$run['selectionId']] ?? [];
                $runners[] = [
                    'name'         => $run['runnerName'] ?? '',
                    'sortPriority' => $run['sortPriority'] ?? null,
                    'status'       => $p['status'] ?? '',
                    'back'         => $p['back'] ?? null,
                    'lay'          => $p['lay'] ?? null,
                ];
            }

            $markets[] = [
                'marketId'   => $m['marketId'],
                'marketName' => $m['marketName'] ?? '',
                'startTime'  => $m['marketStartTime'] ?? null,
                'venue'      => $m['event']['venue'] ?? ($m['event']['name'] ?? ''),
                'country'    => $m['event']['countryCode'] ?? '',
                'status'     => $book['status'] ?? '',
                'runners'    => $runners,
            ];
        }

        return ['source' => 'betfair', 'markets' => $markets];
    }

    private function bfAppKey(): string
    {
        return (string) env('BETFAIR_APP_KEY');
    }

    private function bfSession(bool $forceNew = false): string
    {
        $key = 'racing_bf_session_' . md5(env('BETFAIR_USERNAME') . $this->bfAppKey());

        if (! $forceNew && ($token = cache($key))) {
            return $token;
        }

        $r = $this->request('POST', self::BF_LOGIN_URL, [
            'X-Application: ' . $this->bfAppKey(),
            'Accept: application/json',
            'Content-Type: application/x-www-form-urlencoded',
        ], http_build_query(['username' => env('BETFAIR_USERNAME'), 'password' => env('BETFAIR_PASSWORD')]));

        if ($r['error'] !== '') {
            throw new RuntimeException('Betfair login failed: ' . $r['error'], 502);
        }

        $j = json_decode($r['body'], true);
        if (! is_array($j) || ($j['status'] ?? '') !== 'SUCCESS' || empty($j['token'])) {
            $why = is_array($j) ? ($j['error'] ?: ($j['status'] ?? 'unknown')) : "HTTP {$r['status']}";
            throw new RuntimeException("Betfair login failed: {$why}", 502);
        }

        cache()->save($key, $j['token'], self::BF_SESSION_SECONDS);

        return $j['token'];
    }

    private function bfCall(string $operation, array $params, bool $retried = false): array
    {
        // REST endpoint: the body is the params object itself (NOT a JSON-RPC envelope)
        $r = $this->request('POST', self::BF_API_URL . $operation . '/', [
            'X-Application: ' . $this->bfAppKey(),
            'X-Authentication: ' . $this->bfSession($retried),
            'Content-Type: application/json',
            'Accept: application/json',
        ], json_encode($params));

        if ($r['error'] !== '') {
            throw new RuntimeException("Betfair {$operation} failed: " . $r['error'], 502);
        }

        $j = json_decode($r['body'], true);
        if ($r['status'] === 200 && is_array($j)) {
            return $j;
        }

        $code = $j['detail']['APINGException']['errorCode'] ?? ($j['faultstring'] ?? "HTTP {$r['status']}");

        // Expired session: log in again once and retry
        if (! $retried && in_array($code, ['INVALID_SESSION_INFORMATION', 'NO_SESSION'], true)) {
            return $this->bfCall($operation, $params, true);
        }

        throw new RuntimeException("Betfair {$operation} error: {$code}", 502);
    }

    // ---------------- HTTP helpers ----------------

    private function cachedJson(string $url, array $headers, string $label): array
    {
        $key = 'racing_feed_' . md5($url);
        if (is_array($j = cache($key))) {
            return $j;
        }

        $r = $this->request('GET', $url, array_merge(['Accept: application/json'], $headers));
        if ($r['error'] !== '') {
            throw new RuntimeException("Could not reach {$label}: " . $r['error'], 502);
        }

        $j = json_decode($r['body'], true);
        if ($r['status'] !== 200 || ! is_array($j)) {
            throw new RuntimeException("{$label} returned HTTP {$r['status']} without valid JSON.", 502);
        }

        cache()->save($key, $j, self::FEED_CACHE_SECONDS);

        return $j;
    }

    private function request(string $method, string $url, array $headers = [], ?string $body = null): array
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

        $resp   = curl_exec($ch);
        $error  = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return ['status' => $status, 'body' => $resp === false ? '' : (string) $resp, 'error' => $error];
    }
}
