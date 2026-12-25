<?php

namespace App\Libraries;

use App\Models\RaceAnalysisModel;
use App\Models\RaceProfileModel;
use InvalidArgumentException;
use RuntimeException;

/**
 * Merger (feature key: race_merger): a third prediction for a race that has both a saved analysis with odds and one
 * without. Every runner starts on the average of its win chances in the two; the AI reads both and adjusts that
 * for what one of them saw better, by at most Config\Ai::$raceAnalysisMaxAdjust points. The system then ranks the
 * picks (RaceAnalysisService::rate()), so a merger has the same shape, hit rule, result and review as the others.
 */
class RaceMergerService
{
    public const FEATURE = 'race_merger';

    private const OUTPUT_FORMAT = <<<'TXT'
        Reply with ONE JSON object only — no prose, no code fences — in exactly this shape:
        {
          "summary": "2-4 sentences: where the two analyses agree, where they differ, and which one you followed on the differences and why",
          "ratings": [
            {"number": 0, "name": "", "adjust": 0, "confidence": "high|medium|low", "reason": "1-2 sentences: what each analysis said about this runner and why the merged chance is right",
             "advantages": ["short point in its favour, with a figure"], "risks": ["short point against it, with a figure"]}
          ],
          "roughie": {"number": 0, "name": "", "reason": "", "advantages": [], "risks": []},
          "avoid": [{"number": 0, "name": "", "reason": ""}],
          "bets": ["short suggested bets, e.g. \"#4 place\", \"4-7-2 trifecta box\""],
          "warnings": ["what makes this merger uncertain, e.g. the analyses disagree on the top pick"]
        }
        "start_pct" is the average of the runner's win chance in the two analyses: the starting point of the merger.
        Rules for "ratings":
        - Rate every runner that is a pick in either analysis, plus any other runner you would move.
        - "adjust" is your change to start_pct in percentage points, from -{max} to +{max}. Use 0 when the average is fair. Move a runner only
          for a reason: evidence one analysis used and the other overlooked or got wrong, or a claim the race data does not support.
        - Where the two agree, that is not new evidence: do not move a runner just because both like it. The one with odds already has the
          market in it, so do not add the market a second time.
        - Advantages and risks (1-3 each) must have a figure in digits, copied from the data, and say what it is compared with.
        The system turns the ratings into final win chances, ranks the picks and names a value bet only where the price beats the final
        chance: do not rank picks or name a value runner yourself.
        "roughie" is a longer-priced runner with a real case for a place; it may be null.
        Use runner numbers and names exactly as given. Only include runners that are in the field and not scratched.
        TXT;

    private RaceAnalysisService $base;

    public function __construct(
        private ?OpenRouterService $ai = null,
        private ?AiFeatureService $features = null,
        private ?RacingFeeds $feeds = null,
        private ?RaceAnalysisModel $analyses = null,
    ) {
        $this->ai       ??= service('openRouter');
        $this->features ??= new AiFeatureService();
        $this->feeds    ??= new RacingFeeds();
        $this->analyses ??= new RaceAnalysisModel();
        $this->base       = new RaceAnalysisService($this->ai, $this->features, $this->feeds);
    }

    /** Why the merger cannot be used right now, or null when it can. */
    public static function unavailableReason(): ?string
    {
        return match (true) {
            ! (new AiFeatureService())->settings(self::FEATURE)['enabled'] => 'The merger is switched off. An admin can turn it on under System → AI.',
            ! service('openRouterKey')->exists()                           => 'AI is not set up yet: an admin needs to save an OpenRouter API key under System → AI.',
            service('aiSettings')->modelFor(self::FEATURE) === null        => 'AI is not set up yet: an admin needs to choose a model under System → AI.',
            default                                                       => null,
        };
    }

    /**
     * Merges the user's two saved analyses of a race and saves the result as the race's merger.
     *
     * @return array{analysis: array, model: string, tokens: int, cost: ?float, generatedAt: string, race: string}
     */
    public function merge(string $userId, string $source, string $raceId): array
    {
        if (! $this->features->settings(self::FEATURE)['enabled']) {
            throw new InvalidArgumentException('The merger is switched off. An admin can turn it on under System → AI.');
        }

        $saved = $this->analyses->allFor($userId, $source, $raceId);
        foreach (['odds' => 'with odds', 'no_odds' => 'without odds'] as $variant => $label) {
            if (! isset($saved[$variant])) {
                throw new InvalidArgumentException("The merger needs both analyses: this race has none {$label} yet.");
            }
        }

        $race = $this->feeds->ladbrokesRace($raceId)['race'] ?? null;
        if (! is_array($race) || empty($race['runners'])) {
            throw new RuntimeException('The race has no runners to analyse.');
        }
        if (! empty($race['resulted'])) {
            $race = self::beforeTheResult($race, $saved['odds']['pre_race']);
        }

        $chances = array_map(static fn ($row) => self::chances($row, $race), ['odds' => $saved['odds'], 'no_odds' => $saved['no_odds']]);
        $start   = self::average($chances['odds'], $chances['no_odds']);
        if ($chances['odds'] === [] || $chances['no_odds'] === []) {
            throw new InvalidArgumentException('One of the two analyses is from before win chances were saved with it. Re-run it, then merge.');
        }

        $context  = $this->base->raceContext($race);
        $measured = MeasuredPoints::forField($race);
        $config   = config('Ai');
        $json     = static fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        $reply    = $this->ai->chatJson(self::FEATURE, [
            ['role' => 'system', 'content' => $this->features->settings(self::FEATURE)['prompt'] . "\n\n"
                . strtr(self::OUTPUT_FORMAT, ['{max}' => (string) max(0, $config->raceAnalysisMaxAdjust)])],
            ['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => "Race data (Ladbrokes):\n" . $json($context)],
                ['type' => 'text', 'text' => "Analysis WITH odds (starts from the market, then adjusted on the form):\n" . $json(self::brief($saved['odds']))],
                ['type' => 'text', 'text' => "Analysis WITHOUT odds (the form only: it never saw a price):\n" . $json(self::brief($saved['no_odds']))],
                ['type' => 'text', 'text' => "Win chance of every runner in the two analyses, in %, and the starting point of the merger:\n" . $json(self::table($race, $chances, $start))],
                ...$this->features->contextParts(self::FEATURE),
                ['type' => 'text', 'text' => 'Merge the two analyses into one prediction in the JSON format described.'],
            ]],
        ], $this->base->options());

        $data   = $this->base->decode($reply);
        $rating = $this->base->rate($data, $race['runners'], $config, [], $start);
        $pct    = static fn (?float $v) => $v === null ? null : (int) round($v * 100);
        foreach ($rating['picks'] as &$pick) { // what each analysis gave the runner, shown beside the merged chance
            $pick['sources'] = ['odds' => $pct($chances['odds'][$pick['number']] ?? null), 'no_odds' => $pct($chances['no_odds'][$pick['number']] ?? null)];
        }
        unset($pick);

        $scores = null;
        try {
            $scores = (new RaceProfileModel())->profileScores($race, $raceId);
        } catch (\Throwable $e) {
            log_message('warning', 'Merger: profile scores failed: {msg}', ['msg' => $e->getMessage()]);
        }

        $result = [
            'analysis'    => MeasuredPoints::apply($this->base->clean($data, $race['runners'], $rating), $measured, json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
                + ['merged' => ['odds' => self::origin($saved['odds']), 'no_odds' => self::origin($saved['no_odds'])]]
                + ($scores !== null ? ['profile_match' => $scores] : []),
            'model'       => $reply['model'],
            'tokens'      => (int) ($reply['usage']['total_tokens'] ?? 0),
            'cost'        => isset($reply['usage']['cost']) ? (float) $reply['usage']['cost'] : null,
            'generatedAt' => date('c'),
            'race'        => (string) ($race['title'] ?? ''),
            'discipline'  => (string) ($race['discipline'] ?? ''),
            'meeting'     => (string) ($race['meeting'] ?? ''),
            'preRace'     => MeasuredPoints::addTopics($this->base->preRace($race, $rating), $measured),
        ];
        $this->analyses->saveFor($userId, $source, $raceId, (string) $saved['odds']['race_date'], $result);

        return $result;
    }

    /**
     * The win chances (0-1, adding up to 1) a saved analysis ended on, for the runners still in the race.
     *
     * @return array<string, float>
     */
    public static function chances(array $row, array $race): array
    {
        $prob = array_column((array) (json_decode((string) $row['pre_race'], true)['runners'] ?? []), 'prob', 'n');
        $p    = [];
        foreach ($race['runners'] as $r) {
            $n = (string) ($r['number'] ?? '');
            if (empty($r['scratched']) && is_numeric($prob[$n] ?? null)) {
                $p[$n] = (float) $prob[$n];
            }
        }
        $total = array_sum($p);

        return $total > 0 ? array_map(static fn ($v) => $v / $total, $p) : [];
    }

    /**
     * The average of the two per runner, adding up to 1. A runner only one of them had (back in the race since) keeps
     * that chance.
     *
     * @param array<string, float> $a
     * @param array<string, float> $b
     *
     * @return array<string, float>
     */
    public static function average(array $a, array $b): array
    {
        $p = [];
        foreach (array_keys($a + $b) as $n) {
            $p[(string) $n] = (($a[$n] ?? $b[$n]) + ($b[$n] ?? $a[$n])) / 2;
        }
        $total = array_sum($p);

        return $total > 0 ? array_map(static fn ($v) => $v / $total, $p) : [];
    }

    /** A race that has run, with the prices the analysis with odds saw: the final ones would say more than was known. */
    private static function beforeTheResult(array $race, ?string $preRace): array
    {
        $now      = array_column($race['runners'], 'scratched', 'number');
        [$before] = (new RaceReviewService())->beforeRace($race, $preRace);
        foreach ($before['runners'] as &$r) {
            $r['scratched'] = ! empty($r['scratched']) || ! empty($now[$r['number'] ?? '']); // a runner that did not start is no tip
        }

        return $before;
    }

    /** A saved analysis as the AI reads it: the tips and their reasons. */
    private static function brief(array $row): array
    {
        $a = json_decode((string) $row['analysis'], true) ?: [];

        return ['minutes_before_the_start' => $row['minutes_to_jump'] ?? null]
            + array_intersect_key($a, array_flip(['summary', 'picks', 'value', 'roughie', 'avoid', 'bets', 'warnings']));
    }

    private static function table(array $race, array $chances, array $start): array
    {
        $pct = static fn (?float $v) => $v === null ? null : round($v * 100, 1);

        return array_values(array_map(static fn ($r) => [
            'number' => $r['number'], 'name' => $r['name'] ?? '',
            'with_odds_pct' => $pct($chances['odds'][(string) $r['number']] ?? null), 'without_odds_pct' => $pct($chances['no_odds'][(string) $r['number']] ?? null),
            'start_pct' => $pct($start[(string) $r['number']] ?? null),
        ], array_filter($race['runners'], static fn ($r) => empty($r['scratched']) && isset($r['number']))));
    }

    /** Which version of an analysis was merged, so the page can say when it was re-run since. */
    private static function origin(array $row): array
    {
        $pick = json_decode((string) $row['analysis'], true)['picks'][0] ?? [];

        return ['generatedAt' => date('c', strtotime($row['generated_at'])), 'pick1' => trim('#' . ($pick['number'] ?? '?') . ' ' . ($pick['name'] ?? ''))];
    }
}
