<?php

namespace App\Libraries;

use InvalidArgumentException;
use RuntimeException;

/**
 * AI race analysis for the form guide (feature key: race_analysis).
 *
 * The race is fetched server-side from the same feed the form guide shows, so the
 * model sees exactly what is on the page and the browser cannot inject data.
 * Results are hidden from the model so a finished race is analysed as pre-race.
 * The reply is a fixed JSON shape; it is validated against the field before display.
 */
class RaceAnalysisService
{
    public const FEATURE = 'race_analysis';

    private const CACHE_TTL = 600; // 10 minutes: same race, prompt, files and model → same answer

    /**
     * Appended to the admin's prompt so the page can always render the reply. {max} is Config\Ai::$raceAnalysisMaxAdjust.
     *
     * The market is the baseline: the model rates runners as an adjustment to their odds-implied chance, and
     * rate() turns that into final chances, the ranked picks and the value tip. Reviews showed the model losing
     * most when it ranked runners itself against the market.
     */
    private const OUTPUT_FORMAT = <<<'TXT'
        Reply with ONE JSON object only — no prose, no code fences — in exactly this shape:
        {
          "summary": "2-4 sentences: race shape, likely pace, key factors",
          "ratings": [
            {"number": 0, "name": "", "adjust": 0, "confidence": "high|medium|low", "reason": "1-2 sentences: the evidence in the data for this rating"}
          ],
          "roughie": {"number": 0, "name": "", "reason": ""},
          "avoid": [{"number": 0, "name": "", "reason": ""}],
          "bets": ["short suggested bets, e.g. \"#4 place\", \"4-7-2 trifecta box\""],
          "warnings": ["data gaps or risks, e.g. wet track, first-up runners, missing form"]
        }
        The market is the baseline. Each runner's market_pct is its win chance implied by its odds, bookmaker margin removed.
        Over many races the market is more accurate than form reading: start from it and disagree only on specific evidence.
        Rules for "ratings":
        - Rate every runner with one of the 4 highest market_pct values, plus any other runner you would move.
        - "adjust" is your change to market_pct in percentage points, from -{max} to +{max}. Use 0 when the data gives no clear
          reason to disagree with the market. The reason must name the evidence (form, distance, track, condition, barrier,
          weight, jockey or driver, trainer, pace).
        - If no runner has a market_pct (no odds yet), give "chance" (your win chance in percent) instead of "adjust".
        The system turns the ratings into final win chances, ranks the picks from them and names a value bet only where the
        price beats the final chance: do not rank picks or name a value runner yourself.
        "roughie" is a longer-priced runner with a real case for a place; it may be null. Suggest win bets only on runners you
        adjusted upward; otherwise prefer place or exotic bets.
        Use runner numbers and names exactly as given. Only include runners that are in the field and not scratched.
        TXT;

    public function __construct(
        private ?OpenRouterService $ai = null,
        private ?AiFeatureService $features = null,
        private ?RacingFeeds $feeds = null,
    ) {
        $this->ai       ??= service('openRouter');
        $this->features ??= new AiFeatureService();
        $this->feeds    ??= new RacingFeeds();
    }

    /** True when the feature is switched on and a key + model are available. */
    public static function ready(): bool
    {
        return self::unavailableReason() === null;
    }

    /** Why the AI button cannot be used right now, or null when it can. */
    public static function unavailableReason(): ?string
    {
        return match (true) {
            ! (new AiFeatureService())->settings(self::FEATURE)['enabled'] => 'AI race analysis is switched off. An admin can turn it on under System → AI.',
            ! service('openRouterKey')->exists()                           => 'AI is not set up yet: an admin needs to save an OpenRouter API key under System → AI.',
            service('aiSettings')->modelFor(self::FEATURE) === null        => 'AI is not set up yet: an admin needs to choose a model under System → AI.',
            default                                                       => null,
        };
    }

    /**
     * @return array{analysis: array, model: string, tokens: int, cost: ?float, cached: bool, generatedAt: string, race: string}
     */
    public function analyse(string $source, string $raceId, string $date, bool $force = false): array
    {
        $settings = $this->features->settings(self::FEATURE);

        if (! $settings['enabled']) {
            throw new InvalidArgumentException('AI race analysis is switched off. An admin can turn it on under System → AI.');
        }

        if (! in_array($source, ['ladbrokes', 'pmu'], true) || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $raceId)) {
            throw new InvalidArgumentException('AI analysis works on Ladbrokes and PMU races only.');
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = date('Y-m-d');
        }

        $cacheKey = $this->cacheKey($source, $raceId, $date);

        if (! $force && is_array($hit = cache($cacheKey))) {
            return ['cached' => true] + $hit;
        }

        $race = ($source === 'ladbrokes'
            ? $this->feeds->ladbrokesRace($raceId)
            : $this->feeds->pmuRace($date, $raceId))['race'] ?? null;

        if (! is_array($race) || empty($race['runners'])) {
            throw new RuntimeException('The race has no runners to analyse.');
        }

        $context   = $this->raceContext($race);
        $userParts = [
            ['type' => 'text', 'text' => "Race data (" . ($source === 'ladbrokes' ? 'Ladbrokes' : 'PMU France') . "), as shown on the form guide:\n"
                . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)],
            ...$this->features->contextParts(self::FEATURE),
            ['type' => 'text', 'text' => 'Analyse this race and give your tips in the JSON format described.'],
        ];

        // Guidelines learned from post-race reviews (System → AI → Learnings from reviews)
        $guidelines = (new ReviewInsightsService())->promptBlock((string) ($race['discipline'] ?? ''));

        $config = config('Ai');
        $format = str_replace('{max}', (string) max(0, $config->raceAnalysisMaxAdjust), self::OUTPUT_FORMAT);

        $reply = $this->ai->chat(self::FEATURE, [
            ['role' => 'system', 'content' => $settings['prompt'] . ($guidelines !== '' ? "\n\n" . $guidelines : '') . "\n\n" . $format],
            ['role' => 'user', 'content' => $userParts],
        ], $this->options());

        $data   = $this->decode($reply);
        $rating = $this->rate($data, $race['runners'], $config);

        $result = [
            'analysis'    => $this->clean($data, $race['runners'], $rating),
            'model'       => $reply['model'],
            'tokens'      => (int) ($reply['usage']['total_tokens'] ?? 0),
            'cost'        => isset($reply['usage']['cost']) ? (float) $reply['usage']['cost'] : null,
            'generatedAt' => date('c'),
            'race'        => (string) ($race['title'] ?? ''),
            'discipline'  => (string) ($race['discipline'] ?? ''),
            'meeting'     => (string) ($race['meeting'] ?? ''),
            'preRace'     => $this->preRace($race, $rating),
        ];

        $result = $this->withDecision($result, $context);

        cache()->save($cacheKey, $result, self::CACHE_TTL);

        return ['cached' => false] + $result;
    }

    /**
     * The analysis last shown for this race under the current model and settings, without calling the AI.
     * Saving reads it from here so what is stored is what the server produced, not what a client sent.
     */
    public function cachedResult(string $source, string $raceId, string $date): ?array
    {
        $hit = cache($this->cacheKey($source, $raceId, $date));

        return is_array($hit) ? $hit : null;
    }

    /**
     * Adds the tip decision model's verdict (analysis.decision) when that feature is on.
     * It is optional: if it fails, the analysis is still shown, just without the green dot.
     */
    private function withDecision(array $result, array $context): array
    {
        $decider = new TipDecisionService($this->ai, $this->features);

        if (! $decider->ready()) {
            return $result;
        }

        try {
            $d = $decider->decide($context, $result['analysis']);
        } catch (\Throwable $e) {
            log_message('error', 'AI tip decision failed: {msg}', ['msg' => $e->getMessage()]);

            return $result;
        }

        $result['analysis']['decision'] = $d['decision'];
        $result['tokens'] += $d['tokens'];
        if ($d['cost'] !== null) {
            $result['cost'] = ($result['cost'] ?? 0) + $d['cost'];
        }

        return $result;
    }

    private function cacheKey(string $source, string $raceId, string $date): string
    {
        $model    = service('aiSettings')->modelFor(self::FEATURE) ?? '';
        $config   = config('Ai');
        $decision = (service('aiSettings')->modelFor(TipDecisionService::FEATURE) ?? '') . $this->features->fingerprint(TipDecisionService::FEATURE)
            . "|cal:{$config->decisionModelWeight}/{$config->decisionMaxProbability}/{$config->decisionThinDataCap}"
            . "|mb1:{$config->raceAnalysisMaxAdjust}/{$config->valueMinEdge}/{$config->valueMinChance}";

        return 'ai_race_' . md5(implode('|', [$source, $raceId, $date, $model, $this->features->fingerprint(self::FEATURE), $decision,
            (new ReviewInsightsService())->fingerprint()]));
    }

    private function options(): array
    {
        $config  = config('Ai');
        $options = ['temperature' => 0.3, 'max_tokens' => $config->raceAnalysisMaxTokens];

        if (in_array($config->raceAnalysisReasoning, ['low', 'medium', 'high'], true)) {
            $options['reasoning'] = ['effort' => $config->raceAnalysisReasoning];
        }

        return $options;
    }

    /** The race as the model sees it: everything on the page except results, silks and ids. Also used by the post-race review. */
    public function raceContext(array $race): array
    {
        $runners = [];
        $market  = MarketOdds::chances($race['runners']);

        foreach ($race['runners'] as $r) {
            $runners[] = array_filter([
                'number'    => $r['number'] ?? null,
                'name'      => $r['name'] ?? '',
                'scratched' => ! empty($r['scratched']) ?: null,
                'barrier'   => $r['barrier'] ?? null,
                'age_sex'   => trim((! empty($r['age']) ? $r['age'] . 'yo ' : '') . ($r['sex'] ?? '')),
                'weight'    => $r['weight'] ?? '',
                'jockey'    => $r['jockey'] ?? '',
                'trainer'   => $r['trainer'] ?? '',
                'form'      => $r['form'] ?? '',
                'odds'      => $r['odds'] ?? null,
                'market_pct' => isset($r['number'], $market[(string) $r['number']]) ? round($market[(string) $r['number']] * 100, 1) : null,
                'comment'   => $r['comment'] ?? '',
                'details'   => $r['details'] ?? [],
                'recent'    => $r['recent'] ?? [],
            ], static fn ($v) => $v !== null && $v !== '' && $v !== []);
        }

        return array_filter([
            'race'       => $race['title'] ?? '',
            'start'      => $race['start'] ?? null,
            'distance_m' => $race['distance'] ?? null,
            'status'     => ! empty($race['resulted']) ? 'already run (results hidden — analyse as pre-race)' : ($race['status'] ?? ''),
            'conditions' => $race['info'] ?? [],
            'comment'    => $race['comment'] ?? '',
            'runners'    => $runners,
        ], static fn ($v) => $v !== null && $v !== '' && $v !== []);
    }

    /** LLMs sometimes wrap JSON in prose or fences: take the first { to the last }. */
    private function decode(array $reply): array
    {
        $content = $reply['content'];
        $start = strpos($content, '{');
        $end   = strrpos($content, '}');
        $data  = ($start !== false && $end > $start) ? json_decode(substr($content, $start, $end - $start + 1), true) : null;

        if (! is_array($data) && $reply['finish'] === 'length') {
            log_message('error', 'AI race analysis: {model} hit the output limit (content {len} chars, reasoning {rlen} chars).', [
                'model' => $reply['model'], 'len' => strlen($content), 'rlen' => strlen($reply['reasoning']),
            ]);

            throw new RuntimeException('The AI ran out of reply space before finishing (it spent it thinking). Try again, or choose a non-reasoning model under System → AI.');
        }

        if (! is_array($data)) {
            log_message('error', 'AI race analysis: unreadable reply from {model} (finish: {finish}, content {len} chars, reasoning {rlen} chars): {preview} … {tail}', [
                'model' => $reply['model'], 'finish' => $reply['finish'] ?: '?', 'len' => strlen($content), 'rlen' => strlen($reply['reasoning']),
                'preview' => mb_substr($content, 0, 400), 'tail' => mb_substr($content, -200),
            ]);
            throw new RuntimeException('The AI reply could not be read. Try again, or choose a different model under System → AI.');
        }

        return $data;
    }

    /**
     * Final win chances from the market baseline and the model's ratings, and the picks and value tip ranked from them.
     *
     * With a market: chance = market + adjust (clamped to ±$raceAnalysisMaxAdjust points), renormalised over the field.
     * Unrated runners keep their market chance. Without a market (no odds yet): the model's own "chance" for the rated
     * runners, the rest of 100% shared by the others. Value = the runner with the best expected return
     * (chance × odds − 1), if it reaches $valueMinEdge and its chance $valueMinChance.
     *
     * @return array{baseline: string, picks: list<array>, value: ?array, chances: array<string, float>, market: ?array<string, float>, adjust: array<string, int>}
     */
    public function rate(array $data, array $runners, \Config\Ai $config): array
    {
        $field = [];
        foreach ($runners as $r) {
            if (empty($r['scratched']) && isset($r['number'])) {
                $field[(string) $r['number']] = $r;
            }
        }

        $ratings = [];
        foreach ((array) ($data['ratings'] ?? []) as $x) {
            $n = is_array($x) ? self::text($x['number'] ?? '', 10) : '';
            if (! isset($field[$n]) || isset($ratings[$n])) {
                continue;
            }
            $confidence  = strtolower(self::text($x['confidence'] ?? '', 10));
            $chance      = rtrim(self::text($x['chance'] ?? '', 10), '% ');
            $ratings[$n] = [
                'adjust'     => is_numeric($x['adjust'] ?? null) ? (float) $x['adjust'] : null,
                'chance'     => is_numeric($chance) ? (float) $chance : null,
                'confidence' => in_array($confidence, ['high', 'medium', 'low'], true) ? $confidence : '',
                'reason'     => self::text($x['reason'] ?? ''),
            ];
        }

        if ($ratings === []) {
            throw new RuntimeException('The AI did not rate any runners in this race. Try again.');
        }

        $market = MarketOdds::chances($runners);
        $max    = max(0, $config->raceAnalysisMaxAdjust);
        $p      = $adjust = [];

        if ($market !== null) {
            foreach (array_keys($field) as $n) {
                $n = (string) $n;
                if (! isset($market[$n])) {
                    $p[$n] = 0.01; // an unpriced runner in a priced race

                    continue;
                }
                $a          = max(-$max, min($max, $ratings[$n]['adjust'] ?? 0.0));
                $adjust[$n] = (int) round($a);
                $p[$n]      = max(0.005, $market[$n] + $a / 100);
            }
        } else {
            foreach ($ratings as $n => $x) {
                if ($x['chance'] !== null) {
                    $p[(string) $n] = max(1.0, min(90.0, $x['chance'])) / 100;
                }
            }
            if ($p === []) {
                throw new RuntimeException('This race has no odds yet and the AI gave no win chances. Try again.');
            }
            $rest = array_diff_key($field, $p);
            $left = max(0.0, 1 - array_sum($p));
            foreach (array_keys($rest) as $n) {
                $p[(string) $n] = max(0.005, $left / count($rest));
            }
        }

        $total = array_sum($p);
        $p     = array_map(static fn ($v) => $v / $total, $p);

        // Highest chance first; ties go to the shorter price, then the lower number
        $order = array_map('strval', array_keys($p));
        usort($order, static fn ($a, $b) => [$p[$b], $market[$b] ?? 0, (int) $a] <=> [$p[$a], $market[$a] ?? 0, (int) $b]);

        $pct   = static fn (?float $v): ?int => $v === null ? null : (int) round($v * 100);
        $entry = function (string $n) use ($field, $ratings, $market, $adjust, $p, $pct): array {
            $x = $ratings[$n] ?? null;

            return [
                'number'     => $n,
                'name'       => (string) $field[$n]['name'],
                'reason'     => $x['reason'] ?? 'Not rated by the AI: ranked on the market.',
                'confidence' => $x['confidence'] ?? '',
                'win_chance' => $pct($p[$n]) . '%',
                'chance'     => $pct($p[$n]),
                'market_pct' => $pct($market[$n] ?? null),
                'adjust'     => $adjust[$n] ?? null,
            ];
        };

        $picks = array_map($entry, array_slice($order, 0, count($field) >= 8 ? 4 : 3));

        $value = null;
        $best  = $config->valueMinEdge;
        foreach ($order as $n) {
            $odds = MarketOdds::odds($field[$n]['odds'] ?? null);
            if ($odds === null || $p[$n] * 100 < $config->valueMinChance) {
                continue;
            }
            $edge = $p[$n] * $odds - 1;
            if ($edge >= $best) {
                $best  = $edge + 1e-9;
                $value = ['number' => $n, 'odds' => $odds, 'edge' => $edge];
            }
        }

        if ($value !== null) {
            $v     = $entry($value['number']);
            $value = $v + ['odds' => $value['odds'], 'edge' => (int) round($value['edge'] * 100)];
            $value['reason'] = trim(($ratings[$v['number']]['reason'] ?? '') . sprintf(
                ' Rated %d%% to win; at $%s the price needs only %d%% (expected return +%d%%).',
                $v['chance'], rtrim(rtrim(number_format($value['odds'], 2, '.', ''), '0'), '.'), (int) round(100 / $value['odds']), $value['edge'],
            ));
        }

        return [
            'baseline' => $market !== null ? 'market' : 'ai',
            'picks'    => $picks,
            'value'    => $value,
            'chances'  => $p,
            'market'   => $market,
            'adjust'   => $adjust,
        ];
    }

    /** Never trust the model: keep known keys, plain strings, and only runners that are in the field. */
    private function clean(array $data, array $runners, array $rating): array
    {
        $field = [];

        foreach ($runners as $r) {
            if (empty($r['scratched']) && isset($r['number'])) {
                $field[(string) $r['number']] = (string) $r['name'];
            }
        }

        $runner = static function ($item) use ($field): ?array {
            if (! is_array($item)) {
                return null;
            }

            $number = self::text($item['number'] ?? '', 10);

            if (! isset($field[$number])) {
                return null;
            }

            return ['number' => $number, 'name' => $field[$number], 'reason' => self::text($item['reason'] ?? '')];
        };

        $list = static fn ($v, int $max) => array_values(array_filter(array_map(static fn ($s) => self::text($s, 300), array_slice((array) $v, 0, $max))));

        return [
            'summary'  => self::text($data['summary'] ?? '', 1200),
            'baseline' => $rating['baseline'],
            'picks'    => $rating['picks'],
            'value'    => $rating['value'],
            'roughie'  => $runner($data['roughie'] ?? null),
            'avoid'    => array_values(array_filter(array_map($runner, array_slice((array) ($data['avoid'] ?? []), 0, 4)))),
            'bets'     => $list($data['bets'] ?? [], 6),
            'warnings' => $list($data['warnings'] ?? [], 6),
        ];
    }

    /**
     * What the race looked like when the analysis was made, for judging it later: the odds the model saw
     * (the result snapshot only has the post-race prices), the market and final chances, and time to the jump.
     */
    private function preRace(array $race, array $rating): array
    {
        $start   = isset($race['start']) ? strtotime((string) $race['start']) : false;
        $runners = [];

        foreach ($race['runners'] as $r) {
            $n         = (string) ($r['number'] ?? '');
            $runners[] = array_filter([
                'n'    => $n,
                'nm'   => $r['name'] ?? null,
                'scr'  => ! empty($r['scratched']) ? 1 : null,
                'odd'  => MarketOdds::odds($r['odds'] ?? null),
                'mkt'  => isset($rating['market'][$n]) ? round($rating['market'][$n] * 100, 1) : null,
                'prob' => isset($rating['chances'][$n]) ? round($rating['chances'][$n] * 100, 1) : null,
                'adj'  => $rating['adjust'][$n] ?? null,
            ], static fn ($v) => $v !== null && $v !== '');
        }

        return [
            'captured_at'     => date('c'),
            'start'           => $start !== false ? date('c', $start) : null,
            'minutes_to_jump' => $start !== false ? (int) round(($start - time()) / 60) : null,
            'baseline'        => $rating['baseline'],
            'runners'         => $runners,
        ];
    }

    private static function text(mixed $v, int $max = 600): string
    {
        return mb_substr(trim(is_scalar($v) ? (string) $v : ''), 0, $max);
    }
}
