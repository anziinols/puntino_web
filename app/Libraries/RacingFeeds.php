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
    private const FG_CACHE_SECONDS   = 600;       // form guide PDFs change rarely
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

    // ---------------- Form guide: Ladbrokes race ----------------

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

        return ['source' => 'ladbrokes', 'race' => [
            'discipline' => in_array($race['type'] ?? '', self::CATEGORIES, true) ? $race['type'] : '', // T, H or G
            'meeting'    => (string) ($race['meeting_name'] ?? ''),
            'title'    => 'R' . ($race['race_number'] ?? '?') . ' ' . ($race['description'] ?? ''),
            'start'    => isset($race['advertised_start']) ? gmdate('c', (int) $race['advertised_start']) : null,
            'distance' => $race['distance'] ?? null,
            'status'   => $race['status'] ?? '',
            'info'     => array_values(array_filter([
                ($race['track_condition'] ?? '') !== '' ? 'Track: ' . $race['track_condition'] : '',
                ($race['weather'] ?? '') !== '' ? 'Weather: ' . $race['weather'] : '',
                ($race['rail_position'] ?? '') !== '' ? 'Rail: ' . $race['rail_position'] : '',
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

    /**
     * Ladbrokes price history as one line, e.g. "Price moves: opened $26, now $11 (firmed)", or ''.
     * Firming/drifting is a move of more than 10% from the opening price.
     */
    public function priceMoves(array $r): string
    {
        $f    = $r['flucs_with_timestamp'] ?? null;
        $open = is_array($f) && is_numeric($f['open']['fluc'] ?? null) ? (float) $f['open']['fluc'] : 0.0;
        $last = is_array($f) && is_array($f['last_six'] ?? null) && $f['last_six'] !== [] ? end($f['last_six']) : null;
        $now  = is_array($last) && is_numeric($last['fluc'] ?? null) ? (float) $last['fluc'] : 0.0;

        if ($open <= 1 || $now <= 1) {
            return '';
        }

        $money = static fn (float $v): string => '$' . rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
        $trend = $now < $open * 0.9 ? 'firmed' : ($now > $open * 1.1 ? 'drifted' : 'steady');

        return 'Price moves: opened ' . $money($open) . ', now ' . $money($now) . " ({$trend})" . (! empty($r['mover']) ? ', market mover' : '');
    }

    // ---------------- Form guide: PMU race ----------------

    public function pmuRace(string $date, string $id): array
    {
        if (! preg_match('/^R(\d{1,2})C(\d{1,2})$/', strtoupper($id), $mm)) {
            throw new RuntimeException('Invalid race id. Use e.g. R1C3.', 400);
        }

        [$y, $m, $d] = explode('-', $date);
        $progUrl     = self::PMU_URL . $d . $m . $y;
        $base        = $progUrl . "/R{$mm[1]}/C{$mm[2]}";

        // Race header comes from the day's programme
        $prog   = $this->cachedJson($progUrl, [], 'PMU');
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

        $parts = $this->cachedJson($base . '/participants', [], 'PMU');

        // Detailed past performances (optional: not every race has them)
        $recent = [];
        $r      = $this->request('GET', $base . '/performances-detaillees/pretty', ['Accept: application/json']);
        $perf   = $r['status'] === 200 ? json_decode($r['body'], true) : null;
        $places = ['DISQUALIFIE' => 'DQ', 'TOMBE' => 'Fell', 'ARRETE' => 'PU', 'NON_PARTANT' => 'NR', 'DEROBE' => 'RO', 'NON_PLACE' => 'Unpl'];

        foreach (($perf['participants'] ?? []) as $p) {
            $rows = [];
            foreach (array_slice($p['coursesCourues'] ?? [], 0, 6) as $cc) {
                $place = '';
                foreach ($cc['participants'] ?? [] as $cp) {
                    if (empty($cp['itsHim'])) {
                        continue;
                    }
                    $place = $cp['place']['place'] ?? ($cp['place']['rawValue'] ?? '');
                    $st    = (string) ($cp['place']['statusArrivee'] ?? '');
                    if ($st !== 'PLACE' && empty($cp['place']['place'])) {
                        $place = $st !== '' ? ucfirst(strtolower(str_replace('_', ' ', $st))) : $place;
                        foreach ($places as $prefix => $short) {
                            if (str_starts_with($st, $prefix)) {
                                $place = $short;
                                break;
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
            $g         = $p['gainsParticipant'] ?? [];
            $runners[] = [
                'id'        => $p['idCheval'] ?? '',
                'number'    => $p['numPmu'] ?? null,
                'name'      => $p['nom'] ?? '',
                'barrier'   => $p['placeCorde'] ?? null,
                'jockey'    => $p['driver'] ?? '',
                'trainer'   => $p['entraineur'] ?? '',
                'weight'    => ! empty($p['handicapPoids']) ? ($p['handicapPoids'] / 10) . 'kg' : '',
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
                    ! empty($p['handicapDistance']) && ($p['allure'] ?? '') === 'TROT' ? 'Distance: ' . $p['handicapDistance'] . 'm' : '',
                    ($p['avisEntraineur'] ?? '') !== '' && $p['avisEntraineur'] !== 'NEUTRE' ? 'Trainer view: ' . $p['avisEntraineur'] : '',
                ])),
                'recent'    => $recent[$p['numPmu'] ?? 0] ?? [],
                // Result (once the race has run): finishing position + race time (or km reduction for trotters)
                'position'  => ! empty($p['ordreArrivee']) ? (int) $p['ordreArrivee'] : null,
                'note'      => ! empty($p['reductionKilometrique'])
                    ? 'Red. km ' . $this->pmuTime((int) $p['reductionKilometrique'])
                    : (! empty($p['tempsObtenu']) ? $this->pmuTime((int) $p['tempsObtenu']) : ''),
            ];
        }

        // Final dividends, e.g. "Simple Gagnant  1  €8.20" (PMU pays per €1)
        $dividends = [];
        $resulted  = array_filter(array_column($runners, 'position')) !== [];
        if ($resulted && ! empty($course['rapportsDefinitifsDisponibles'])) {
            $r    = $this->request('GET', $base . '/rapports-definitifs', ['Accept: application/json']);
            $paris = $r['status'] === 200 ? json_decode($r['body'], true) : null;
            foreach (is_array($paris) ? $paris : [] as $pari) {
                foreach ($pari['rapports'] ?? [] as $rap) {
                    if (! isset($rap['dividendePourUnEuro'])) {
                        continue;
                    }
                    $dividends[] = [
                        'label'   => $rap['libelle'] ?? ($pari['typePari'] ?? ''),
                        'runners' => (string) ($rap['combinaison'] ?? ''),
                        'amount'  => '€' . number_format($rap['dividendePourUnEuro'] / 100, 2),
                    ];
                }
            }
        }

        return ['source' => 'pmu', 'race' => [
            // Trot (ATTELE / MONTE) is harness; flat and jumps are thoroughbred. PMU has no greyhounds.
            'discipline' => in_array($course['discipline'] ?? '', ['ATTELE', 'MONTE'], true) ? 'H' : (($course['discipline'] ?? '') !== '' ? 'T' : ''),
            'meeting'    => (string) ($course['hippodrome']['libelleCourt'] ?? ''),
            'resulted'  => $resulted,
            'dividends' => $dividends,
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
        ]];
    }

    /**
     * PMU times are in milliseconds: 153050 → 2'33"05, 70400 → 1'10"40.
     */
    private function pmuTime(int $ms): string
    {
        return sprintf("%d'%02d\"%02d", intdiv($ms, 60000), intdiv($ms % 60000, 1000), intdiv($ms % 1000, 10));
    }

    // ---------------- Form guide: Racing and Sports race-field PDF ----------------

    /**
     * Returns the PDF bytes. Only RAS "GenerateRaceField" paths are allowed, so this cannot act as an open proxy.
     * e.g. /form-guide/GenerateRaceField/thoroughbred/<country>/<course>/<yyyy-mm-dd>
     */
    public function rasFormGuidePdf(string $path): string
    {
        if (! preg_match('#^/form-guide/GenerateRaceField/[a-z0-9-]+/[a-z0-9-]+/[a-z0-9-]+/\d{4}-\d{2}-\d{2}$#i', $path)) {
            throw new RuntimeException('Invalid form guide path.', 400);
        }

        $key = 'racing_fg_' . md5(strtolower($path));
        if (is_string($pdf = cache($key))) {
            return $pdf;
        }

        $r = $this->request('GET', 'https://www.racingandsports.com.au' . $path, [
            'Accept: application/pdf,*/*',
            'Accept-Language: en-AU,en;q=0.9',
            'Referer: https://www.racingandsports.com.au/',
        ]);
        if ($r['error'] !== '') {
            throw new RuntimeException('Could not reach Racing and Sports: ' . $r['error'], 502);
        }
        if ($r['status'] !== 200 || ! str_starts_with($r['body'], '%PDF')) {
            $hint = stripos($r['body'], 'cloudflare') !== false || stripos($r['body'], 'Just a moment') !== false
                ? ' Cloudflare blocked the server request. Use "Open PDF on website" instead.'
                : '';
            throw new RuntimeException("Racing and Sports returned HTTP {$r['status']} without a PDF.{$hint}", 502);
        }

        cache()->save($key, $r['body'], self::FG_CACHE_SECONDS);

        return $r['body'];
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
