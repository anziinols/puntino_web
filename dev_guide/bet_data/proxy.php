<?php
/**
 * proxy.php — server-side proxy for horse_api.html
 *
 * Why this exists:
 *  - Racing and Sports and Betfair do not send CORS headers, so a browser
 *    page cannot read their responses directly. The server can.
 *  - Betfair also requires a real App Key AND a logged-in session token
 *    (X-Authentication). There is no anonymous access.
 *
 * Requirements: PHP 7.4+ with the cURL extension.
 * Usage: proxy.php?source=ras   or   proxy.php?source=betfair
 */
declare(strict_types=1);

// ---------------- Configuration ----------------
// Prefer environment variables. Otherwise fill in the fallbacks below,
// and keep this file out of public repositories.
define('BF_APP_KEY',  getenv('BETFAIR_APP_KEY')  ?: '');   // Your own App Key (the free "delayed" key works)
define('BF_USERNAME', getenv('BETFAIR_USERNAME') ?: '');
define('BF_PASSWORD', getenv('BETFAIR_PASSWORD') ?: '');

// Accounts registered in Australia/NZ log in at https://identitysso.betfair.com.au/api/login
define('BF_LOGIN_URL', 'https://identitysso.betfair.com/api/login');
define('BF_API_URL',   'https://api.betfair.com/exchange/betting/rest/v1.0/');
define('BF_COUNTRIES', ['GB', 'IE', 'AU', 'NZ', 'US', 'FR', 'ZA']);
define('BF_MAX_MARKETS', 20);

define('RAS_URL', 'https://www.racingandsports.com.au/todays-racing-json-v2');

define('CACHE_DIR', sys_get_temp_dir());
define('RAS_CACHE_SECONDS', 60);        // avoid hammering RAS (and Cloudflare)
define('FG_CACHE_SECONDS', 600);        // form guide PDFs change rarely
define('FEED_CACHE_SECONDS', 60);       // Ladbrokes / PMU form guide JSON

// Ladbrokes public affiliate feed (no key). It asks callers to identify themselves with
// a "From" (contact) and "X-Partner" (app name) header. Set your own via env if you like.
define('LAD_API_URL', 'https://api.ladbrokes.com.au/affiliates/v1/racing/');
define('LAD_FROM',    getenv('LADBROKES_FROM')    ?: 'form-guide-viewer');
define('LAD_PARTNER', getenv('LADBROKES_PARTNER') ?: 'Form Guide Viewer');

// PMU (France) public turfinfo feed (no key). Covers French and many international meetings.
define('PMU_API_URL', 'https://online.turfinfo.api.pmu.fr/rest/client/1/programme/');
define('BF_SESSION_SECONDS', 3 * 3600); // reuse the Betfair session token
// ------------------------------------------------

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respond(int $code, array $data): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function http_request(string $method, string $url, array $headers = [], ?string $body = null): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_ENCODING       => '', // accept gzip/deflate
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36',
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $resp   = curl_exec($ch);
    $error  = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    return ['status' => $status, 'body' => $resp === false ? '' : (string) $resp, 'error' => $error];
}

// ---------------- Racing and Sports ----------------
function fetch_ras(): void
{
    $cacheFile = CACHE_DIR . '/horse_ras_cache.json';
    if (is_file($cacheFile) && time() - filemtime($cacheFile) < RAS_CACHE_SECONDS) {
        $cached = json_decode((string) file_get_contents($cacheFile), true);
        if (is_array($cached)) {
            // age = seconds since fetch, so the page can correct "Remaining" countdowns
            respond(200, ['source' => 'ras', 'cached' => true, 'age' => time() - filemtime($cacheFile), 'data' => $cached]);
        }
    }

    $r = http_request('GET', RAS_URL, [
        'Accept: application/json, text/plain, */*',
        'Accept-Language: en-AU,en;q=0.9',
        'Referer: https://www.racingandsports.com.au/',
    ]);

    if ($r['error'] !== '') {
        respond(502, ['error' => 'Could not reach Racing and Sports: ' . $r['error']]);
    }

    $data = json_decode($r['body'], true);
    if ($r['status'] !== 200 || !is_array($data)) {
        $hint = stripos($r['body'], 'cloudflare') !== false
            ? ' Cloudflare blocked the server request; try again later or run the proxy from a different host/IP.'
            : '';
        respond(502, ['error' => "Racing and Sports returned HTTP {$r['status']} without valid JSON.$hint"]);
    }

    file_put_contents($cacheFile, $r['body'], LOCK_EX);
    respond(200, ['source' => 'ras', 'cached' => false, 'age' => 0, 'data' => $data]);
}

// ---------------- Racing and Sports form guide (PDF race field) ----------------
// Usage: proxy.php?source=formguide_pdf&path=/form-guide/GenerateRaceField/thoroughbred/<country>/<course>/<yyyy-mm-dd>
// Only RAS "GenerateRaceField" paths are allowed, so this cannot be used as an open proxy.
function fetch_formguide_pdf(): void
{
    $path = (string) ($_GET['path'] ?? '');
    if (!preg_match('#^/form-guide/GenerateRaceField/[a-z0-9-]+/[a-z0-9-]+/[a-z0-9-]+/\d{4}-\d{2}-\d{2}$#i', $path)) {
        respond(400, ['error' => 'Invalid form guide path.']);
    }

    $cacheFile = CACHE_DIR . '/horse_fg_' . md5(strtolower($path)) . '.pdf';
    $body = null;
    if (is_file($cacheFile) && time() - filemtime($cacheFile) < FG_CACHE_SECONDS) {
        $body = (string) file_get_contents($cacheFile);
    } else {
        $r = http_request('GET', 'https://www.racingandsports.com.au' . $path, [
            'Accept: application/pdf,*/*',
            'Accept-Language: en-AU,en;q=0.9',
            'Referer: https://www.racingandsports.com.au/',
        ]);
        if ($r['error'] !== '') {
            respond(502, ['error' => 'Could not reach Racing and Sports: ' . $r['error']]);
        }
        if ($r['status'] !== 200 || strncmp($r['body'], '%PDF', 4) !== 0) {
            $hint = stripos($r['body'], 'cloudflare') !== false || stripos($r['body'], 'Just a moment') !== false
                ? ' Cloudflare blocked the server request. Use "Open on website" instead.'
                : '';
            respond(502, ['error' => "Racing and Sports returned HTTP {$r['status']} without a PDF.$hint"]);
        }
        $body = $r['body'];
        file_put_contents($cacheFile, $body, LOCK_EX);
    }

    header_remove('Content-Type');
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . basename($path) . '-field.pdf"');
    header('Content-Length: ' . strlen($body));
    echo $body;
    exit;
}

// ---------------- Shared: cached JSON GET ----------------
function cached_json(string $url, array $headers, string $label): array
{
    $cacheFile = CACHE_DIR . '/horse_feed_' . md5($url) . '.json';
    if (is_file($cacheFile) && time() - filemtime($cacheFile) < FEED_CACHE_SECONDS) {
        $j = json_decode((string) file_get_contents($cacheFile), true);
        if (is_array($j)) {
            return $j;
        }
    }
    $r = http_request('GET', $url, array_merge(['Accept: application/json'], $headers));
    if ($r['error'] !== '') {
        respond(502, ['error' => "Could not reach $label: " . $r['error']]);
    }
    $j = json_decode($r['body'], true);
    if ($r['status'] !== 200 || !is_array($j)) {
        respond(502, ['error' => "$label returned HTTP {$r['status']} without valid JSON."]);
    }
    file_put_contents($cacheFile, $r['body'], LOCK_EX);
    return $j;
}

function req_date(): string
{
    $d = (string) ($_GET['date'] ?? '');
    if ($d === '') {
        return date('Y-m-d');
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
        respond(400, ['error' => 'Invalid date. Use YYYY-MM-DD.']);
    }
    return $d;
}

// ---------------- Ladbrokes affiliate feed ----------------
function lad_get(string $path): array
{
    $j = cached_json(LAD_API_URL . $path, ['From: ' . LAD_FROM, 'X-Partner: ' . LAD_PARTNER], 'Ladbrokes');
    return $j['data'] ?? [];
}

function fetch_lad_meetings(): void
{
    $date = req_date();
    $cat  = strtoupper((string) ($_GET['category'] ?? 'T'));
    if (!in_array($cat, ['T', 'H', 'G'], true)) {
        respond(400, ['error' => 'Invalid category. Use T, H or G.']);
    }
    $data = lad_get('meetings?' . http_build_query(['date_from' => $date, 'date_to' => $date, 'category' => $cat]));

    $out = [];
    foreach ($data['meetings'] ?? [] as $m) {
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
    respond(200, ['source' => 'ladbrokes', 'date' => $date, 'meetings' => $out]);
}

function fetch_lad_race(): void
{
    $id = (string) ($_GET['id'] ?? '');
    if (!preg_match('/^[0-9a-f-]{36}$/i', $id)) {
        respond(400, ['error' => 'Invalid race id.']);
    }
    $d    = lad_get('events/' . $id);
    $race = $d['race'] ?? [];

    $runners = [];
    foreach ($d['runners'] ?? [] as $r) {
        if (isset($r['primary_market']) && !$r['primary_market']) {
            continue;
        }
        $stats = [];
        foreach (($r['jockey_past_performances'] ?? []) ?: [] as $k => $s) {
            if (is_array($s) && !empty($s['number_of_starts'])) {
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
            'odds'      => $r['odds']['fixed_win'] ?? null,
            'scratched' => !empty($r['is_scratched']),
            'silk'      => $r['silk_url_64x64'] ?? '',
            'comment'   => $r['form_comment'] ?? '',
            'details'   => array_values(array_filter([
                ($r['sire'] ?? '') !== '' ? 'Breeding: ' . $r['sire'] . ' – ' . ($r['dam'] ?? '') : '',
                ($r['gear'] ?? '') !== '' ? 'Gear: ' . $r['gear'] : '',
                ($r['prize_money'] ?? '') !== '' ? 'Prize money: $' . number_format((float) $r['prize_money']) : '',
                ($r['owners'] ?? '') !== '' ? 'Owners: ' . $r['owners'] : '',
                ...$stats,
            ])),
            'recent'    => [],
        ];
    }
    usort($runners, fn($a, $b) => ($a['number'] ?? 99) <=> ($b['number'] ?? 99));

    // Tips are entrant ids in order: map to runner numbers
    $byId = array_column($runners, 'number', 'id');
    $tips = [];
    foreach ($race['tips'] ?? [] as $tid) {
        if (isset($byId[$tid])) {
            $tips[] = $byId[$tid];
        }
    }

    respond(200, ['source' => 'ladbrokes', 'race' => [
        'title'      => 'R' . ($race['race_number'] ?? '?') . ' ' . ($race['description'] ?? ''),
        'start'      => isset($race['advertised_start']) ? gmdate('c', (int) $race['advertised_start']) : null,
        'distance'   => $race['distance'] ?? null,
        'status'     => $race['status'] ?? '',
        'info'       => array_values(array_filter([
            ($race['track_condition'] ?? '') !== '' ? 'Track: ' . $race['track_condition'] : '',
            ($race['weather'] ?? '') !== '' ? 'Weather: ' . $race['weather'] : '',
            ($race['rail_position'] ?? '') !== '' ? 'Rail: ' . $race['rail_position'] : '',
            isset($race['prize_monies']['total_value']) ? 'Prize: $' . number_format((float) $race['prize_monies']['total_value']) : '',
            $tips ? 'Tips: ' . implode('-', $tips) : '',
        ])),
        'comment'    => $race['comment'] ?? '',
        'runners'    => $runners,
    ]]);
}

// ---------------- PMU turfinfo feed ----------------
function pmu_date(string $ymd): string
{
    [$y, $m, $d] = explode('-', $ymd);
    return $d . $m . $y; // PMU wants DDMMYYYY
}

function fetch_pmu_meetings(): void
{
    $date = req_date();
    $j = cached_json(PMU_API_URL . pmu_date($date), [], 'PMU');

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
    respond(200, ['source' => 'pmu', 'date' => $date, 'meetings' => $out]);
}

function fetch_pmu_race(): void
{
    $date = req_date();
    $id   = strtoupper((string) ($_GET['id'] ?? ''));
    if (!preg_match('/^R(\d{1,2})C(\d{1,2})$/', $id, $mm)) {
        respond(400, ['error' => 'Invalid race id. Use e.g. R1C3.']);
    }
    $base = PMU_API_URL . pmu_date($date) . "/R{$mm[1]}/C{$mm[2]}";

    // Race header comes from the day's programme
    $prog = cached_json(PMU_API_URL . pmu_date($date), [], 'PMU');
    $course = [];
    foreach ($prog['programme']['reunions'] ?? [] as $re) {
        if ((int) $re['numOfficiel'] === (int) $mm[1]) {
            foreach ($re['courses'] ?? [] as $c) {
                if ((int) $c['numOrdre'] === (int) $mm[2]) {
                    $course = $c;
                }
            }
        }
    }

    $parts = cached_json($base . '/participants', [], 'PMU');

    // Detailed past performances (optional: not every race has them)
    $recent = [];
    $r = http_request('GET', $base . '/performances-detaillees/pretty', ['Accept: application/json']);
    $perf = $r['status'] === 200 ? json_decode($r['body'], true) : null;
    foreach (($perf['participants'] ?? []) as $p) {
        $rows = [];
        foreach (array_slice($p['coursesCourues'] ?? [], 0, 6) as $cc) {
            $place = '';
            foreach ($cc['participants'] ?? [] as $cp) {
                if (!empty($cp['itsHim'])) {
                    $place = $cp['place']['place'] ?? ($cp['place']['rawValue'] ?? '');
                    $st = (string) ($cp['place']['statusArrivee'] ?? '');
                    if ($st !== 'PLACE' && empty($cp['place']['place'])) {
                        $map = ['DISQUALIFIE' => 'DQ', 'TOMBE' => 'Fell', 'ARRETE' => 'PU', 'NON_PARTANT' => 'NR', 'DEROBE' => 'RO', 'NON_PLACE' => 'Unpl'];
                        $place = $st !== '' ? ucfirst(strtolower(str_replace('_', ' ', $st))) : $place;
                        foreach ($map as $prefix => $short) {
                            if (strpos($st, $prefix) === 0) {
                                $place = $short;
                                break;
                            }
                        }
                    }
                }
            }
            $rows[] = [
                'date'     => isset($cc['date']) ? gmdate('Y-m-d', intdiv((int) $cc['date'] + (int) ($cc['timezoneOffset'] ?? 0), 1000)) : '',
                'track'    => $cc['hippodrome'] ?? '',
                'race'     => $cc['nomPrix'] ?? '',
                'distance' => $cc['distance'] ?? null,
                'place'    => $place,
                'field'    => $cc['nbParticipants'] ?? null,
            ];
        }
        $recent[$p['numPmu']] = $rows;
    }

    $runners = [];
    foreach ($parts['participants'] ?? [] as $p) {
        $g = $p['gainsParticipant'] ?? [];
        $runners[] = [
            'id'        => $p['idCheval'] ?? '',
            'number'    => $p['numPmu'] ?? null,
            'name'      => $p['nom'] ?? '',
            'barrier'   => $p['placeCorde'] ?? null,
            'jockey'    => $p['driver'] ?? '',
            'trainer'   => $p['entraineur'] ?? '',
            'weight'    => !empty($p['handicapPoids']) ? ($p['handicapPoids'] / 10) . 'kg' : '',
            'age'       => $p['age'] ?? null,
            'sex'       => $p['sexe'] ?? '',
            'form'      => $p['musique'] ?? '',
            'odds'      => $p['dernierRapportDirect']['rapport'] ?? ($p['dernierRapportReference']['rapport'] ?? null),
            'scratched' => ($p['statut'] ?? '') === 'NON_PARTANT',
            'silk'      => $p['urlCasaque'] ?? '',
            'comment'   => '',
            'details'   => array_values(array_filter([
                isset($p['nombreCourses']) ? "Career: {$p['nombreCourses']} starts, " . ($p['nombreVictoires'] ?? 0) . ' wins, ' . ($p['nombrePlaces'] ?? 0) . ' places' : '',
                isset($g['gainsCarriere']) ? 'Earnings: €' . number_format($g['gainsCarriere'] / 100) : '',
                ($p['nomPere'] ?? '') !== '' ? 'Breeding: ' . $p['nomPere'] . ' – ' . ($p['nomMere'] ?? '') : '',
                ($p['proprietaire'] ?? '') !== '' ? 'Owner: ' . $p['proprietaire'] : '',
                !empty($p['handicapDistance']) && ($p['allure'] ?? '') === 'TROT' ? 'Distance: ' . $p['handicapDistance'] . 'm' : '',
                ($p['avisEntraineur'] ?? '') !== '' && $p['avisEntraineur'] !== 'NEUTRE' ? 'Trainer view: ' . $p['avisEntraineur'] : '',
            ])),
            'recent'    => $recent[$p['numPmu'] ?? 0] ?? [],
        ];
    }

    respond(200, ['source' => 'pmu', 'race' => [
        'title'    => "R{$mm[1]}C{$mm[2]} " . ($course['libelle'] ?? ''),
        'start'    => isset($course['heureDepart']) ? gmdate('c', intdiv((int) $course['heureDepart'], 1000)) : null,
        'distance' => $course['distance'] ?? null,
        'status'   => $course['statut'] ?? '',
        'info'     => array_values(array_filter([
            ($course['discipline'] ?? '') !== '' ? 'Discipline: ' . $course['discipline'] : '',
            isset($course['montantPrix']) ? 'Prize: €' . number_format((float) $course['montantPrix']) : '',
            ($course['corde'] ?? '') !== '' ? 'Rail: ' . str_replace('CORDE_', '', $course['corde']) : '',
        ])),
        'comment'  => $course['conditions'] ?? '',
        'runners'  => $runners,
    ]]);
}

// ---------------- Betfair ----------------
function bf_session(bool $forceNew = false): string
{
    $file = CACHE_DIR . '/horse_bf_session_' . md5(BF_USERNAME . BF_APP_KEY) . '.txt';

    if (!$forceNew && is_file($file) && time() - filemtime($file) < BF_SESSION_SECONDS) {
        $token = trim((string) file_get_contents($file));
        if ($token !== '') {
            return $token;
        }
    }

    $r = http_request('POST', BF_LOGIN_URL, [
        'X-Application: ' . BF_APP_KEY,
        'Accept: application/json',
        'Content-Type: application/x-www-form-urlencoded',
    ], http_build_query(['username' => BF_USERNAME, 'password' => BF_PASSWORD]));

    if ($r['error'] !== '') {
        respond(502, ['error' => 'Betfair login failed: ' . $r['error']]);
    }

    $j = json_decode($r['body'], true);
    if (!is_array($j) || ($j['status'] ?? '') !== 'SUCCESS' || empty($j['token'])) {
        $why = is_array($j) ? ($j['error'] ?: ($j['status'] ?? 'unknown')) : "HTTP {$r['status']}";
        respond(502, ['error' => "Betfair login failed: $why"]);
    }

    file_put_contents($file, $j['token'], LOCK_EX);
    @chmod($file, 0600);
    return $j['token'];
}

function bf_call(string $operation, array $params, bool $retried = false): array
{
    $token = bf_session($retried);

    // REST endpoint: the body is the params object itself (NOT a JSON-RPC envelope)
    $r = http_request('POST', BF_API_URL . $operation . '/', [
        'X-Application: ' . BF_APP_KEY,
        'X-Authentication: ' . $token,
        'Content-Type: application/json',
        'Accept: application/json',
    ], json_encode($params));

    if ($r['error'] !== '') {
        respond(502, ['error' => "Betfair $operation failed: " . $r['error']]);
    }

    $j = json_decode($r['body'], true);
    if ($r['status'] === 200 && is_array($j)) {
        return $j;
    }

    $code = $j['detail']['APINGException']['errorCode'] ?? ($j['faultstring'] ?? "HTTP {$r['status']}");

    // Expired session: log in again once and retry
    if (!$retried && in_array($code, ['INVALID_SESSION_INFORMATION', 'NO_SESSION'], true)) {
        return bf_call($operation, $params, true);
    }

    respond(502, ['error' => "Betfair $operation error: $code"]);
    return []; // unreachable
}

function fetch_betfair(): void
{
    if (BF_APP_KEY === '' || BF_USERNAME === '' || BF_PASSWORD === '') {
        respond(500, ['error' => 'Betfair is not configured. Set BETFAIR_APP_KEY, BETFAIR_USERNAME and BETFAIR_PASSWORD '
            . '(environment variables, or the fallbacks at the top of proxy.php).']);
    }

    // 1) Upcoming horse-racing WIN markets
    $catalogue = bf_call('listMarketCatalogue', [
        'filter' => [
            'eventTypeIds'    => ['7'], // 7 = Horse Racing
            'marketCountries' => BF_COUNTRIES,
            'marketTypeCodes' => ['WIN'],
            'marketStartTime' => ['from' => gmdate('Y-m-d\TH:i:s\Z')],
        ],
        'sort'             => 'FIRST_TO_START',
        'maxResults'       => BF_MAX_MARKETS,
        'marketProjection' => ['EVENT', 'RUNNER_DESCRIPTION', 'MARKET_START_TIME'],
    ]);

    // 2) Best back/lay prices for those markets
    $books = [];
    $ids = array_column($catalogue, 'marketId');
    if ($ids) {
        $bookList = bf_call('listMarketBook', [
            'marketIds'       => $ids,
            'priceProjection' => ['priceData' => ['EX_BEST_OFFERS']],
        ]);
        foreach ($bookList as $b) {
            $books[$b['marketId']] = $b;
        }
    }

    // 3) Merge into a simple shape for the page
    $markets = [];
    foreach ($catalogue as $m) {
        $book = $books[$m['marketId']] ?? [];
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
            $p = $prices[$run['selectionId']] ?? [];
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

    respond(200, ['source' => 'betfair', 'markets' => $markets]);
}

// ---------------- Router ----------------
if (!function_exists('curl_init')) {
    respond(500, ['error' => 'The PHP cURL extension is not enabled on this server.']);
}

switch ($_GET['source'] ?? '') {
    case 'ras':
        fetch_ras();
        break;
    case 'betfair':
        fetch_betfair();
        break;
    case 'formguide_pdf':
        fetch_formguide_pdf();
        break;
    case 'lad_meetings':
        fetch_lad_meetings();
        break;
    case 'lad_race':
        fetch_lad_race();
        break;
    case 'pmu_meetings':
        fetch_pmu_meetings();
        break;
    case 'pmu_race':
        fetch_pmu_race();
        break;
    default:
        respond(400, ['error' => 'Unknown source. Use ras, betfair, formguide_pdf, lad_meetings, lad_race, pmu_meetings or pmu_race']);
}
