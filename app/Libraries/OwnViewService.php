<?php

namespace App\Libraries;

use App\Models\OwnViewModel;
use App\Models\RaceAnalysisModel;
use InvalidArgumentException;
use RuntimeException;

/**
 * "AI's own view" test (feature: own_view): the AI rates a race from form, draw, pace and conditions WITHOUT seeing any
 * odds, and gets its own picks from its own win chances. The race analysis starts from the market, so its picks nearly
 * always follow it; this measures what the AI's own judgement is worth beside the current tips and the market.
 *
 * Isolated on purpose: nothing here feeds the race analysis, tips, reviews or guidelines. The market is stored with each
 * view for the comparison only. Views are made before the start only, so no result can leak in.
 */
class OwnViewService
{
    public const FEATURE = 'own_view';

    /** Chance (%) of a runner the AI rated 0 or left out: never quite none. */
    private const MIN_CHANCE = 0.5;

    /** Share of the AI's own view in the "blend" that is tested against the market alone. */
    public const BLEND = 0.25;

    /** Races compared, newest first. */
    private const MAX_ROWS = 2000;

    /** Words that give the market away in comments and details. */
    private const MARKET_WORDS = '/\$\s?\d|\b(odds|markets?|favou?rites?|favou?ritism|fav|prices?|priced|firm(ed|ing|er)|drift(s|ed|ing|er)?|back(ed|ers)|bookmakers?|bookies|punters?|betting|bet|outsiders?|roughie|fancied|long ?shot|each[- ]way|quotes?|value)\b/i';

    private const FORMAT = <<<'TXT'
        Reply with ONE JSON object only — no prose, no code fences — in exactly this shape:
        {
          "summary": "2-4 sentences: race shape, likely pace, key factors",
          "ratings": [
            {"number": 0, "name": "", "win_chance": 0, "confidence": "high|medium|low", "reason": "1-2 sentences: the evidence in the data for this chance",
             "advantages": ["short point in its favour"], "risks": ["short point against it"]}
          ]
        }
        - Rate EVERY runner that is not scratched, best chance first. "win_chance" is its chance of winning in percent; together they add up to 100.
        - Give the first 4 runners 1-3 "advantages" and 1-3 "risks"; for the others leave both empty and keep the reason to a few words.
        - No odds or market information is given, on purpose: this is your own judgement. Do not guess prices or mention a favourite.
        - The system ranks the picks from your chances. Use runner numbers and names exactly as given.
        TXT;

    public function __construct(
        private ?OpenRouterService $ai = null,
        private ?AiFeatureService $features = null,
        private ?RacingFeeds $feeds = null,
        private ?OwnViewModel $views = null,
        private ?RaceAnalysisModel $analyses = null,
    ) {
        $this->ai       ??= service('openRouter');
        $this->features ??= new AiFeatureService();
        $this->feeds    ??= new RacingFeeds();
        $this->views    ??= new OwnViewModel();
        $this->analyses ??= new RaceAnalysisModel();
    }

    /** Why no own view can be made right now, or null when it can. */
    public function unavailableReason(): ?string
    {
        return match (true) {
            ! $this->features->settings(self::FEATURE)['enabled']   => "The AI's own view is switched off. An admin can turn it on under System → AI.",
            ! service('openRouterKey')->exists()                    => 'AI is not set up yet: an admin needs to save an OpenRouter API key under System → AI.',
            service('aiSettings')->modelFor(self::FEATURE) === null => 'AI is not set up yet: an admin needs to choose a model under System → AI.',
            default                                                 => null,
        };
    }

    // ---------------- One race ----------------

    /** The race's saved view for the page, or null. */
    public function saved(string $raceId): ?array
    {
        $row = $this->views->forRace($raceId);

        return $row === null ? null : self::present($row);
    }

    /**
     * The race's own view: the saved one, or a new one when there is none or the scratchings changed since.
     *
     * @return array{view: array, new: bool, tokens?: int, cost?: ?float} view as saved() returns it; tokens and cost when new
     */
    public function make(string $raceId, ?string $userId): array
    {
        if (! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $raceId)) {
            throw new InvalidArgumentException('Unknown race.');
        }
        if (($reason = $this->unavailableReason()) !== null) {
            throw new InvalidArgumentException($reason);
        }

        $race      = $this->feeds->ladbrokesRace($raceId)['race'] ?? [];
        $runners   = $race['runners'] ?? [];
        $scratched = self::scratched($runners);
        $old       = $this->views->forRace($raceId);
        $start     = isset($race['start']) ? strtotime((string) $race['start']) : false;
        $open      = $start && $start > time() && empty($race['resulted']);

        if ($old !== null && (! $open || (json_decode((string) $old['scratched'], true) ?: []) === $scratched)) {
            return ['view' => self::present($old), 'new' => false];
        }
        if (! $open) {
            throw new InvalidArgumentException("The AI's own view can only be made before the race starts.");
        }

        $market = MarketOdds::chances($runners);
        if ($market === null) {
            throw new InvalidArgumentException('This race has no odds yet, so the own view could not be compared with the market. Try again once prices are up.');
        }

        $settings = $this->features->settings(self::FEATURE);
        $config   = config('Ai');
        $options  = ['temperature' => 0.3, 'max_tokens' => $config->raceAnalysisMaxTokens];
        if (in_array($config->raceAnalysisReasoning, ['low', 'medium', 'high'], true)) {
            $options['reasoning'] = ['effort' => $config->raceAnalysisReasoning];
        }

        $reply = $this->ai->chatJson(self::FEATURE, [
            ['role' => 'system', 'content' => $settings['prompt'] . "\n\n" . self::FORMAT],
            ['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => "Race data, as shown on the form guide but without any odds:\n"
                    . json_encode($this->context($race), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)],
                ...$this->features->contextParts(self::FEATURE),
                ['type' => 'text', 'text' => 'Rate every runner in this race in the JSON format described.'],
            ]],
        ], $options);

        if (! is_array($reply['data'])) {
            log_message('error', 'AI own view: unreadable reply from {model} (finish: {finish}).', ['model' => $reply['model'], 'finish' => $reply['finish'] ?: '?']);

            throw new RuntimeException($reply['finish'] === 'length'
                ? 'The AI ran out of reply space before finishing. Try again, or choose a non-reasoning model under System → AI.'
                : 'The AI reply could not be read. Try again, or choose a different model under System → AI.');
        }

        $rated = self::rate($reply['data'], $runners);
        $odds  = array_column($runners, 'odds', 'number');
        $row   = [
            'race_id'    => $raceId,
            'race_title' => mb_substr((string) ($race['title'] ?? ''), 0, 200),
            'meeting'    => mb_substr((string) ($race['meeting'] ?? ''), 0, 120),
            'discipline' => ($race['discipline'] ?? '') ?: null,
            'race_start' => gmdate('Y-m-d H:i:s', $start),
            'summary'    => self::text($reply['data']['summary'] ?? '', 1200),
            'picks'      => self::json($rated['picks']),
            'chances'    => self::json($rated['chances']),
            'market'     => self::json(self::map($market, static fn ($p, $n) => ['pct' => round($p * 100, 1), 'odds' => MarketOdds::odds($odds[$n] ?? null)])),
            'scratched'  => json_encode($scratched),
            'positions'  => null,
            'model'      => mb_substr((string) $reply['model'], 0, 120),
            'tokens'     => (int) ($reply['usage']['total_tokens'] ?? 0),
            'cost'       => isset($reply['usage']['cost']) ? (float) $reply['usage']['cost'] : null,
            'created_by' => $userId ?: null,
        ];

        if ($old !== null) {
            $this->views->update($old['id'], $row);
        } else {
            try {
                $this->views->insert($row);
            } catch (\CodeIgniter\Database\Exceptions\DatabaseException $e) {
                if ($this->views->forRace($raceId) === null) { // else: someone else made it at the same moment, so theirs is kept
                    throw $e;
                }
            }
        }

        return ['view' => $this->saved($raceId), 'new' => true, 'tokens' => $row['tokens'], 'cost' => $row['cost']];
    }

    /**
     * The race as the AI sees it here: the analysis' race data with everything that gives the market or someone else's
     * tips away removed (odds, price moves, tipster order, the race preview, and comment sentences about betting).
     */
    public function context(array $race): array
    {
        $race['comment'] = '';
        $race['info']    = array_values(array_filter((array) ($race['info'] ?? []), static fn ($l) => ! str_starts_with((string) $l, 'Tips:')));

        foreach ($race['runners'] as &$r) {
            $r['odds']    = null;
            $r['details'] = array_values(array_filter((array) ($r['details'] ?? []), static fn ($l) => is_string($l)
                && (preg_match('/^(Prize money|Breeding|Owners|Gear):/', $l) || ! preg_match(self::MARKET_WORDS, $l))));
            $r['comment'] = implode(' ', array_filter(preg_split('/(?<=[.!?])\s+/', trim((string) ($r['comment'] ?? ''))) ?: [],
                static fn ($s) => ! preg_match(self::MARKET_WORDS, $s)));
        }
        unset($r);

        return (new RaceAnalysisService($this->ai, $this->features, $this->feeds))->raceContext($race);
    }

    /**
     * The AI's chances scaled to 100 over the field, and the picks ranked from them (3, or 4 in fields of 8 or more).
     * Level chances keep the AI's own order; the market never decides.
     *
     * @return array{picks: list<array>, chances: array<string, float>}
     */
    public static function rate(array $data, array $runners): array
    {
        $names = [];
        foreach ($runners as $r) {
            if (empty($r['scratched']) && isset($r['number'])) {
                $names[(string) $r['number']] = (string) ($r['name'] ?? '');
            }
        }

        $rated = [];
        foreach ((array) ($data['ratings'] ?? []) as $x) {
            $n      = is_array($x) ? self::text($x['number'] ?? '', 10) : '';
            $chance = is_array($x) ? ($x['win_chance'] ?? null) : null;
            $chance = is_string($chance) ? rtrim(trim($chance), '%') : $chance;
            if (isset($names[$n]) && ! isset($rated[$n]) && is_numeric($chance)) {
                $rated[$n] = ['p' => max(0.0, (float) $chance)] + $x;
            }
        }
        if (count($rated) < 2 || count($rated) < count($names) / 2 || max(array_column($rated, 'p')) <= 0) {
            throw new RuntimeException('The AI did not rate enough runners in this race. Try again.');
        }

        $sum = array_sum(array_column($rated, 'p'));
        $p   = [];
        foreach ([...array_keys($rated), ...array_diff(array_keys($names), array_keys($rated))] as $n) {
            $p[$n] = max(self::MIN_CHANCE, 100 * ($rated[$n]['p'] ?? 0) / $sum);
        }
        $total = array_sum($p);
        $p     = array_map(static fn ($v) => round(100 * $v / $total, 1), $p);
        arsort($p); // stable: level runners stay in the AI's order

        $picks = [];
        foreach (array_slice(array_keys($p), 0, count($names) >= 8 ? 4 : 3) as $n) {
            $x          = $rated[$n] ?? [];
            $confidence = strtolower(self::text($x['confidence'] ?? '', 10));
            $points     = RaceAnalysisService::points($x, []);
            $picks[]    = [
                'number'     => (string) $n,
                'name'       => $names[$n],
                'chance'     => $p[$n],
                'confidence' => in_array($confidence, ['high', 'medium', 'low'], true) ? $confidence : '',
                'reason'     => self::text($x['reason'] ?? ''),
                'advantages' => $points['advantages'],
                'risks'      => $points['risks'],
            ];
        }

        return ['picks' => $picks, 'chances' => $p];
    }

    /** A row as the pages show it, each pick with the market chance the AI did not see. */
    private static function present(array $row): array
    {
        $market    = json_decode((string) $row['market'], true) ?: [];
        $positions = json_decode((string) $row['positions'], true) ?: [];

        return [
            'summary'   => (string) $row['summary'],
            'picks'     => array_map(static fn ($p) => $p + ['market_pct' => $market[$p['number']]['pct'] ?? null, 'position' => $positions[$p['number']] ?? null],
                json_decode((string) $row['picks'], true) ?: []),
            'marketTop' => array_slice(self::order(array_map(static fn ($m) => $m['pct'], $market)), 0, HitRule::TOP),
            'settled'   => $positions !== [],
            'model'     => (string) $row['model'],
            'madeAt'    => date('c', strtotime((string) ($row['updated_at'] ?? $row['created_at']))),
        ];
    }

    // ---------------- Results and comparison ----------------

    /**
     * Fills in finishing positions: from the settled analyses when they have them, else from the feed (at most $feedLimit
     * races). Full placings are waited for until the race is a day old; after three days without a result it stops asking.
     */
    public function collectResults(int $feedLimit = 5): int
    {
        $rows = $this->views->awaitingResult(10, 200);
        if ($rows === []) {
            return 0;
        }

        $known = $this->settledPlaces(array_column($rows, 'race_id'));
        $done  = 0;
        foreach ($rows as $row) {
            $age    = time() - strtotime($row['race_start'] . ' UTC');
            $places = $known[$row['race_id']] ?? [];
            $over   = false;
            if (! self::complete($places, $age) && $feedLimit-- > 0) {
                try {
                    $race   = $this->feeds->ladbrokesRace($row['race_id'])['race'] ?? [];
                    $places = self::places($race['runners'] ?? [], 'number', 'position', 'scratched');
                    $over   = (bool) preg_match('/abandon|annul/i', (string) ($race['status'] ?? ''));
                } catch (\Throwable $e) {
                    log_message('warning', 'AI own view: result of {race} could not be read: {msg}', ['race' => $row['race_id'], 'msg' => $e->getMessage()]);
                }
            }

            if (self::complete($places, $age)) {
                $this->views->update($row['id'], ['positions' => self::json($places)]);
                $done++;
            } elseif ($over || $age > 3 * 86400) {
                $this->views->update($row['id'], ['positions' => '{}']);
            }
        }

        return $done;
    }

    /**
     * Hit or miss of the own view for these races, as the dashboard shows it beside "Our tips"; null = made, but the
     * race has no result yet. Races without an own view are left out.
     *
     * @param list<string> $raceIds
     *
     * @return array<string, array{hit: bool, winnerPick: int, top: int, exotics: array}|null>
     */
    public function scores(array $raceIds): array
    {
        $rows  = $raceIds === [] ? [] : $this->views->select('race_id, picks, positions')->whereIn('race_id', $raceIds)->findAll();
        $open  = array_column(array_filter($rows, static fn ($r) => $r['positions'] === null), 'race_id');
        $known = $open === [] ? [] : $this->settledPlaces($open); // the winner may be known before all placings are

        $out = [];
        foreach ($rows as $row) {
            $positions = $row['positions'] === null ? ($known[$row['race_id']] ?? []) : (json_decode($row['positions'], true) ?: []);
            $picks     = HitRule::picks(['picks' => json_decode((string) $row['picks'], true) ?: []]);

            $out[(string) $row['race_id']] = in_array(1, $positions, true)
                ? HitRule::score($picks, $positions) + ['exotics' => HitRule::exotics($picks, $positions)] : null;
        }

        return $out;
    }

    /** Finishing positions from the settled analyses of these races, the fullest result of each. @return array<string, array<string, int>> */
    private function settledPlaces(array $raceIds): array
    {
        $known = [];
        foreach ($this->analyses->select('race_id, outcome')->whereIn('race_id', $raceIds)->where('settled_at IS NOT NULL')->findAll() as $a) {
            $outcome = json_decode((string) $a['outcome'], true) ?: [];
            $places  = ($outcome['status'] ?? '') === 'resulted' ? self::places((array) ($outcome['runners'] ?? []), 'n', 'pos', 'scr') : [];
            if (count(array_filter($places)) > count(array_filter($known[$a['race_id']] ?? []))) {
                $known[$a['race_id']] = $places;
            }
        }

        return $known;
    }

    /** Finishing position of every runner that ran, 0 = unplaced. Scratched runners are left out: bets on them are refunded. */
    private static function places(array $runners, string $number, string $position, string $scratched): array
    {
        $out = [];
        foreach ($runners as $r) {
            if (isset($r[$number]) && empty($r[$scratched])) {
                $out[(string) $r[$number]] = (int) ($r[$position] ?? 0);
            }
        }

        return $out;
    }

    /** A usable result: a winner, and three placings unless the race is over a day old. */
    private static function complete(array $places, int $age): bool
    {
        return in_array(1, $places, true) && (count(array_filter($places)) >= 3 || $age > 86400);
    }

    /** Everything for the Own view page: the comparison and the races, newest first. */
    public function report(string $userId, string $discipline): array
    {
        $rows  = $this->views->newest($discipline, self::MAX_ROWS);
        $picks = [];
        foreach (array_chunk(array_column($rows, 'race_id'), 500) as $ids) {
            foreach ($this->analyses->select('race_id, analysis')->where('user_id', $userId)->whereIn('race_id', $ids)->findAll() as $a) {
                $picks[$a['race_id']] = HitRule::picks(json_decode((string) $a['analysis'], true) ?: []);
            }
        }

        return self::compare($rows, $picks);
    }

    /**
     * The own view, the current tips, the market and a blend under the same rules, over the races with a result that have
     * all of them.
     *
     * @param list<array>                 $rows    own_views rows
     * @param array<string, list<string>> $current race id => the picks of the user's saved analysis
     */
    public static function compare(array $rows, array $current): array
    {
        $side  = ['hits' => 0, 'first' => 0, 'exotics' => HitRule::NO_EXOTICS, 'bets' => 0, 'back' => 0.0];
        $sides = ['own' => $side, 'current' => $side, 'market' => $side, 'blend' => $side];
        $out   = ['races' => 0, 'waiting' => 0, 'noTips' => 0, 'cost' => 0.0, 'agree' => ['races' => 0, 'hits' => 0],
            'differ' => ['races' => 0, 'own' => 0, 'current' => 0], 'list' => []];
        $log = ['own' => 0.0, 'market' => 0.0, 'n' => 0];

        foreach ($rows as $row) {
            $market    = json_decode((string) $row['market'], true) ?: [];
            $chances   = json_decode((string) $row['chances'], true) ?: [];
            $positions = json_decode((string) $row['positions'], true) ?: [];
            $pct       = array_map(static fn ($m) => (float) $m['pct'], $market);
            $blend     = [];
            foreach ($chances as $n => $p) {
                $blend[$n] = self::BLEND * $p + (1 - self::BLEND) * ($pct[$n] ?? 0);
            }
            $order = [
                'own'     => HitRule::picks(['picks' => json_decode((string) $row['picks'], true) ?: []]),
                'current' => $current[$row['race_id']] ?? [],
                'market'  => array_slice(self::order($pct), 0, 4),
                'blend'   => array_slice(self::order($blend), 0, 4),
            ];
            $winners      = array_map('strval', array_keys($positions, 1, true));
            $out['cost'] += (float) $row['cost'];
            $names        = array_column(json_decode((string) $row['picks'], true) ?: [], 'name', 'number');

            $hit = [];
            if ($winners === []) {
                $out['waiting'] += $row['positions'] === null ? 1 : 0;
            } else {
                foreach ($order as $k => $p) {
                    $hit[$k] = $p === [] ? null : HitRule::score($p, $positions)['hit'];
                }
            }
            $out['list'][] = ['race_id' => $row['race_id'], 'title' => (string) $row['race_title'], 'meeting' => (string) $row['meeting'], 'start' => $row['race_start'],
                'model' => (string) $row['model'], 'picks' => $order, 'names' => $names, 'winners' => $winners, 'hit' => $hit, 'noResult' => $row['positions'] === '{}'];

            if ($winners === []) {
                continue;
            }
            if ($order['current'] === []) {
                $out['noTips']++;

                continue;
            }

            $out['races']++;
            foreach ($order as $k => $p) {
                $s = &$sides[$k];
                $s['hits']  += $hit[$k] ? 1 : 0;
                $s['first'] += in_array($p[0], $winners, true) ? 1 : 0;
                HitRule::addExotics($s['exotics'], HitRule::exotics($p, $positions));
                if (isset($market[$p[0]]['odds'], $positions[$p[0]])) { // no position at all = scratched later: refunded
                    $s['bets']++;
                    $s['back'] += in_array($p[0], $winners, true) ? $market[$p[0]]['odds'] : 0;
                }
                unset($s);
            }

            $top  = static fn (array $p) => array_slice($p, 0, HitRule::TOP);
            if (array_diff($top($order['own']), $top($order['current'])) === []) {
                $out['agree']['races']++;
                $out['agree']['hits'] += $hit['own'] ? 1 : 0;
            } else {
                $out['differ']['races']++;
                $out['differ']['own']     += $hit['own'] && ! $hit['current'] ? 1 : 0;
                $out['differ']['current'] += $hit['current'] && ! $hit['own'] ? 1 : 0;
            }

            if (isset($chances[$winners[0]], $pct[$winners[0]])) {
                $log['own']    += log(max(self::MIN_CHANCE, $chances[$winners[0]]));
                $log['market'] += log(max(self::MIN_CHANCE, $pct[$winners[0]]));
                $log['n']++;
            }
        }

        // The chance typically given to the runner that won (geometric mean): higher = better judged
        $out['winnerChance'] = $log['n'] ? ['own' => exp($log['own'] / $log['n']), 'market' => exp($log['market'] / $log['n'])] : null;

        return $out + ['sides' => $sides];
    }

    // ---------------- Helpers ----------------

    /** Runner numbers, highest value first; ties go to the lower number. @return list<string> */
    private static function order(array $values): array
    {
        $n = array_map('strval', array_keys($values));
        usort($n, static fn ($a, $b) => [$values[$b], (int) $a] <=> [$values[$a], (int) $b]);

        return $n;
    }

    /** @return list<string> numbers of the scratched runners, sorted */
    private static function scratched(array $runners): array
    {
        $n = array_map(static fn ($r) => (string) $r['number'], array_filter($runners, static fn ($r) => ! empty($r['scratched']) && isset($r['number'])));
        sort($n, SORT_NATURAL);

        return $n;
    }

    /** array_map() with the key as the second argument, keeping keys. */
    private static function map(array $a, callable $fn): array
    {
        $out = [];
        foreach ($a as $k => $v) {
            $out[$k] = $fn($v, $k);
        }

        return $out;
    }

    private static function text(mixed $v, int $max = 600): string
    {
        return mb_substr(trim(is_scalar($v) ? (string) $v : ''), 0, $max);
    }

    /** JSON, with an empty or numbered map kept as an object. */
    private static function json(array $data): string
    {
        return json_encode(array_is_list($data) && $data !== [] && is_array($data[0]) ? $data : (object) $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
