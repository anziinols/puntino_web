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

    /** Appended to the admin's prompt so the page can always render the reply. */
    private const OUTPUT_FORMAT = <<<'TXT'
        Reply with ONE JSON object only — no prose, no code fences — in exactly this shape:
        {
          "summary": "2-4 sentences: race shape, likely pace, key factors",
          "picks": [
            {"rank": 1, "number": 0, "name": "", "confidence": "high|medium|low", "win_chance": "e.g. 30%", "reason": "1-2 sentences"}
          ],
          "value": {"number": 0, "name": "", "reason": ""},
          "roughie": {"number": 0, "name": "", "reason": ""},
          "avoid": [{"number": 0, "name": "", "reason": ""}],
          "bets": ["short suggested bets, e.g. \"#4 win\", \"4-7-2 trifecta box\""],
          "warnings": ["data gaps or risks, e.g. wet track, first-up runners, missing form"]
        }
        Rules: 3 or 4 picks ranked best first. Use runner numbers and names exactly as given. "value" and "roughie" may be null.
        Only include runners that are in the field and not scratched.
        Break-even check: decimal win odds imply a chance of 100 ÷ odds (e.g. 4.00 → 25%). Only name a runner as "value",
        or suggest a win bet on it, when your win_chance is clearly above its break-even chance; when the most likely winner
        is under the odds, keep it top of the picks but say so in its reason and prefer place or exotic bets.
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

        $reply = $this->ai->chat(self::FEATURE, [
            ['role' => 'system', 'content' => $settings['prompt'] . ($guidelines !== '' ? "\n\n" . $guidelines : '') . "\n\n" . self::OUTPUT_FORMAT],
            ['role' => 'user', 'content' => $userParts],
        ], $this->options());

        $result = [
            'analysis'    => $this->clean($this->decode($reply), $race['runners']),
            'model'       => $reply['model'],
            'tokens'      => (int) ($reply['usage']['total_tokens'] ?? 0),
            'cost'        => isset($reply['usage']['cost']) ? (float) $reply['usage']['cost'] : null,
            'generatedAt' => date('c'),
            'race'        => (string) ($race['title'] ?? ''),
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
            . "|cal:{$config->decisionModelWeight}/{$config->decisionMaxProbability}/{$config->decisionThinDataCap}|be1";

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

    /** Never trust the model: keep known keys, plain strings, and only runners that are in the field. */
    private function clean(array $data, array $runners): array
    {
        $field = [];

        foreach ($runners as $r) {
            if (empty($r['scratched']) && isset($r['number'])) {
                $field[(string) $r['number']] = (string) $r['name'];
            }
        }

        $str = static fn ($v, int $max = 600): string => mb_substr(trim(is_scalar($v) ? (string) $v : ''), 0, $max);

        $runner = function ($item) use ($field, $str): ?array {
            if (! is_array($item)) {
                return null;
            }

            $number = $str($item['number'] ?? '', 10);

            if (! isset($field[$number])) {
                return null;
            }

            return ['number' => $number, 'name' => $field[$number], 'reason' => $str($item['reason'] ?? '')];
        };

        $picks = [];

        foreach ((array) ($data['picks'] ?? []) as $p) {
            if (($base = $runner($p)) !== null && count($picks) < 4) {
                $confidence = strtolower($str($p['confidence'] ?? '', 10));
                $picks[]    = $base + [
                    'confidence' => in_array($confidence, ['high', 'medium', 'low'], true) ? $confidence : '',
                    'win_chance' => $str($p['win_chance'] ?? '', 12),
                ];
            }
        }

        if ($picks === []) {
            throw new RuntimeException('The AI did not return any tips for runners in this race. Try again.');
        }

        $list = static fn ($v, int $max) => array_values(array_filter(array_map(static fn ($s) => $str($s, 300), array_slice((array) $v, 0, $max))));

        return [
            'summary'  => $str($data['summary'] ?? '', 1200),
            'picks'    => $picks,
            'value'    => $runner($data['value'] ?? null),
            'roughie'  => $runner($data['roughie'] ?? null),
            'avoid'    => array_values(array_filter(array_map($runner, array_slice((array) ($data['avoid'] ?? []), 0, 4)))),
            'bets'     => $list($data['bets'] ?? [], 6),
            'warnings' => $list($data['warnings'] ?? [], 6),
        ];
    }
}
