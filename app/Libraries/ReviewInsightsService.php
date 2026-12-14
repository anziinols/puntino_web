<?php

namespace App\Libraries;

use App\Models\AiGuidelineModel;
use App\Models\RaceAnalysisModel;
use InvalidArgumentException;
use RuntimeException;

/**
 * Learnings from reviews (feature key: review_insights).
 *
 * An admin asks the AI to read the post-race reviews and the current guidelines and write an
 * updated guideline list. Each list is saved as a new version in ai_guidelines; the newest one is
 * attached to the race analysis prompt (promptBlock()), filtered to the race type.
 * Admins can also edit the list by hand, which saves a new version too.
 */
class ReviewInsightsService
{
    public const FEATURE = 'review_insights';

    /** applies_to values: all races or one discipline (RacingFeeds: T, H, G), added to the race analysis prompt. */
    public const SCOPES = ['all' => 'All races', 'T' => 'Thoroughbred', 'H' => 'Harness', 'G' => 'Greyhound'];

    /** Scope of guidelines for the removed tip decision model: older versions still hold some; they are dropped. */
    private const REMOVED_SCOPE = 'D';

    public const PRIORITIES = ['high', 'medium', 'low'];

    private const OUTPUT_FORMAT = <<<'TXT'
        Reply with ONE JSON object only — no prose, no code fences — in exactly this shape:
        {
          "guidelines": [{"text": "one concrete instruction", "applies_to": "all|T|H|G", "support": 0}],
          "summary": "1-3 sentences: what changed compared with the current guidelines and why",
          "analysis_assessment": "3-6 sentences on the race analysis AI: strengths, recurring mistakes, and whether it is improving",
          "market_assessment": "3-6 sentences comparing the tips with the market: pick 1 against simply backing the favourite; whether the AI's adjustments make the final chances more accurate than the market's (error_score_final vs error_score_market, lower is better); what happened when pick 1 was moved off the favourite",
          "improvements": [{"area": "analysis prompt|market|data|model choice|workflow|other", "suggestion": "a concrete upgrade to the system", "priority": "high|medium|low"}]
        }
        applies_to: all = every race, T = thoroughbred, H = harness, G = greyhound.
        support: how many of the reviews given show this guideline's pattern. Guidelines with support under {min} are dropped by the
        system, so do not write them. Only guidelines on how to rate runners against the market: the system ranks the picks, picks
        the value tip and keeps the avoid list consistent itself. The tip decision model has been removed.
        Most important guidelines first. 3-8 improvements. Base the assessments on the measured stats given, not on impressions.
        If the market data is thin (few races with an odds snapshot), say so instead of guessing.
        Races with no odds are no longer analysed (the system refuses them), so do not suggest fixes for missing odds.
        TXT;

    public function __construct(
        private ?OpenRouterService $ai = null,
        private ?AiFeatureService $features = null,
        private ?AiGuidelineModel $guidelines = null,
        private ?RaceAnalysisModel $analyses = null,
    ) {
        $this->ai         ??= service('openRouter');
        $this->features   ??= new AiFeatureService();
        $this->guidelines ??= new AiGuidelineModel();
        $this->analyses   ??= new RaceAnalysisModel();
    }

    /** The guidelines in use: decoded list plus the version row, or null. */
    public function current(): ?array
    {
        try {
            $row = $this->guidelines->current();
        } catch (\Throwable $e) {
            // e.g. the ai_guidelines migration has not been run yet: analyses carry on without guidelines
            log_message('error', 'AI guidelines could not be read: {msg}', ['msg' => $e->getMessage()]);

            return null;
        }

        $list = json_decode((string) ($row['guidelines'] ?? ''), true) ?: [];

        return $row === null ? null : [
            'list'    => array_values(array_filter($list, static fn ($g) => ($g['applies_to'] ?? '') !== self::REMOVED_SCOPE)),
            'reportData' => json_decode((string) ($row['report'] ?? ''), true) ?: null,
        ] + $row;
    }

    /**
     * Reads the reviews and current guidelines and saves an updated list as a new version.
     *
     * @param string|null $from       only reviews written from this time on (UTC, Y-m-d H:i:s); null = all
     * @param bool        $marketOnly only reviews of analyses made on the market baseline
     *
     * @return array the saved version (as current() returns it)
     */
    public function generate(?string $userId, ?string $from = null, bool $marketOnly = false): array
    {
        $config  = config('Ai');
        $reviews = $this->analyses->reviewed($config->insightsMaxReviews, $from, $marketOnly);

        if ($reviews === []) {
            throw new InvalidArgumentException($from !== null || $marketOnly
                ? 'No post-race reviews match that choice. Pick an earlier start time' . ($marketOnly ? ' or include older analyses.' : '.')
                : 'There are no post-race reviews yet. Review some analyses on the form guide first.');
        }

        // What was read, kept with the report: the range asked for and the reviews actually found
        $times = array_column($reviews, 'reviewed_at');
        $range = [
            'from'        => $from,
            'to'          => date('Y-m-d H:i:s'),
            'market_only' => $marketOnly,
            'first'       => min($times),
            'last'        => max($times),
            'capped'      => count($reviews) >= $config->insightsMaxReviews,
        ];

        $current = $this->current();
        $stats   = $this->stats($reviews);

        $messages = [
            ['role' => 'system', 'content' => $this->features->settings(self::FEATURE)['prompt'] . "\n\n"
                . str_replace('{min}', (string) $config->insightsMinSupport, self::OUTPUT_FORMAT)],
            ['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => 'Current guidelines:' . "\n" . ($current ? $this->json($current['list']) : '(none yet)')],
                ['type' => 'text', 'text' => 'Measured performance over these reviews (worked out by the system, exact). They were written from '
                    . $range['first'] . ' to ' . $range['last'] . ' UTC' . ($marketOnly ? ', all of analyses made on the market baseline' : '') . ":\n" . $this->json($stats)],
                ['type' => 'text', 'text' => 'Post-race reviews, newest first (' . count($reviews) . "). Each has the tips, where they finished, and the market at analysis time when it was recorded:\n" . $this->json(array_map([$this, 'compact'], $reviews))],
                ...$this->features->contextParts(self::FEATURE),
                ['type' => 'text', 'text' => 'Write the updated guidelines in the JSON format described. At most ' . $config->insightsMaxGuidelines . ' guidelines.'],
            ]],
        ];

        $reply = $this->ai->chat(self::FEATURE, $messages, $this->options($config->insightsMaxTokens));

        // Reasoning ("thinking") models can spend the whole allowance before answering: retry once with double
        if ($reply['finish'] === 'length' && $this->extract($reply['content']) === null) {
            log_message('warning', 'AI review insights: {model} hit the output limit; retrying with a larger allowance.', ['model' => $reply['model']]);
            $reply = $this->ai->chat(self::FEATURE, $messages, $this->options($config->insightsMaxTokens * 2));
        }

        $data = $this->decode($reply);
        $list = $this->clean($data['guidelines'] ?? [], $config->insightsMinSupport);

        if ($list === []) {
            throw new RuntimeException('The AI returned no guidelines that at least ' . $config->insightsMinSupport
                . ' reviews support. Wait for more reviews, or include more of them (an earlier start time).');
        }

        $this->guidelines->insert([
            'guidelines'   => $this->json($list),
            'summary'      => mb_substr(trim(is_scalar($data['summary'] ?? null) ? (string) $data['summary'] : ''), 0, 1000),
            'report'       => $this->json($this->report($data, $stats) + ['range' => $range]),
            'review_count' => count($reviews),
            'model'        => mb_substr($reply['model'], 0, 120),
            'tokens'       => (int) ($reply['usage']['total_tokens'] ?? 0),
            'cost'         => isset($reply['usage']['cost']) ? (float) $reply['usage']['cost'] : null,
            'created_by'   => $userId,
        ]);

        return $this->current();
    }

    /** Most guidelines a hand-edited list may hold (the AI's own limit is Config\Ai::$insightsMaxGuidelines). */
    private const MANUAL_MAX = 40;

    /**
     * Saves a hand-edited list (one guideline per line, optional "[T] ", "[H] ", "[G] " prefix) as a new version.
     * Lines left unchanged keep the review support count the AI gave them.
     */
    public function saveManual(string $text, ?string $userId, ?string $summary = null): array
    {
        $current = $this->current();
        $support = [];
        foreach ($current['list'] ?? [] as $g) {
            if (isset($g['support'])) {
                $support[$g['applies_to'] . '|' . mb_strtolower($g['text'])] = $g['support'];
            }
        }

        $list = [];

        foreach (preg_split('/\R/', $text) as $line) {
            $line  = trim(preg_replace('/^(?:[-*•]|\d+[.)])\s+/u', '', trim($line)) ?? ''); // list markers
            $scope = 'all';

            if (preg_match('/^\[(all|T|H|G)\]\s*(.*)$/i', $line, $m)) {
                $scope = strtolower($m[1]) === 'all' ? 'all' : strtoupper($m[1]);
                $line  = trim($m[2]);
            }

            $list[] = ['text' => $line, 'applies_to' => $scope]
                + (isset($support[$scope . '|' . mb_strtolower($line)]) ? ['support' => $support[$scope . '|' . mb_strtolower($line)]] : []);
        }

        $list = $this->clean($list, 0, self::MANUAL_MAX);

        $this->guidelines->insert([
            'guidelines'   => $this->json($list),
            'summary'      => $list === [] ? 'Guidelines cleared by hand.' : ($summary ?? 'Edited by hand.'),
            'report'       => $current['report'] ?? null, // the performance report is not edited: keep the last one
            'review_count' => (int) ($current['review_count'] ?? 0),
            'model'        => null,
            'created_by'   => $userId,
        ]);

        return $this->current();
    }

    /** The list as editable text: one guideline per line, "[T] " etc. for a single race type. */
    public static function toText(array $list): string
    {
        return implode("\n", array_map(static fn ($g) => ($g['applies_to'] !== 'all' ? "[{$g['applies_to']}] " : '') . $g['text'], $list));
    }

    /**
     * The guideline block appended to the race analysis prompt, or '' when the feature is off or
     * there is nothing for this race type. $discipline is T, H, G or '' (unknown: general ones only).
     */
    public function promptBlock(string $discipline): string
    {
        if (! $this->features->settings(self::FEATURE)['enabled'] || ($current = $this->current()) === null) {
            return '';
        }

        $lines = [];
        foreach ($current['list'] as $g) {
            if ($g['applies_to'] === 'all' || $g['applies_to'] === $discipline) {
                $lines[] = '- ' . $g['text'];
            }
        }

        return $lines === [] ? '' : "House guidelines learned from reviewing past analyses against results (follow them where they apply):\n" . implode("\n", $lines);
    }

    /**
     * The market at analysis time from a saved pre-race snapshot: baseline used, favourite (shortest
     * price) and its odds. Null for analyses saved before snapshots were kept.
     *
     * @return array{baseline: string, favourite: ?string, odds: ?float}|null
     */
    private static function market(?string $preRace): ?array
    {
        $pre = json_decode((string) $preRace, true);
        if (! is_array($pre) || ! isset($pre['runners'])) {
            return null;
        }

        $fav = null;
        $min = INF;
        foreach ($pre['runners'] as $r) {
            if (empty($r['scr']) && is_numeric($r['odd'] ?? null) && (float) $r['odd'] > 1 && (float) $r['odd'] < $min) {
                $min = (float) $r['odd'];
                $fav = (string) $r['n'];
            }
        }

        return ['baseline' => (string) ($pre['baseline'] ?? ''), 'favourite' => $fav, 'odds' => $fav === null ? null : $min];
    }

    /**
     * Brier scores of one race from its pre-race snapshot: the sum over runners of (chance − won)², for the
     * system's final chances and for the market's. 0 = certain and right; lower is better. Null when the
     * snapshot lacks either chance or the winner is unknown.
     *
     * @return array{final: float, market: float}|null
     */
    private static function errorScores(?string $preRace, string $winner): ?array
    {
        $pre = json_decode((string) $preRace, true);
        if ($winner === '' || ! is_array($pre['runners'] ?? null)) {
            return null;
        }

        $final = $market = 0.0;
        $seen  = false;
        foreach ($pre['runners'] as $r) {
            if (! empty($r['scr'])) {
                continue;
            }
            if (! isset($r['prob'], $r['mkt'])) {
                return null;
            }
            $won     = (string) $r['n'] === $winner ? 1 : 0;
            $seen    = $seen || $won === 1;
            $final  += ($r['prob'] / 100 - $won) ** 2;
            $market += ($r['mkt'] / 100 - $won) ** 2;
        }

        return $seen ? ['final' => $final, 'market' => $market] : null;
    }

    /**
     * Exact performance figures over the reviewed analyses, for the AI and the page: hit rate and pick 1,
     * and against the market — does pick 1 beat backing the favourite, what happened when the AI moved
     * pick 1 off the favourite, and how analyses made without odds did.
     */
    public function stats(array $rows): array
    {
        $n = $hits = $topWon = 0;
        $byType = [];
        $m      = ['priced' => 0, 'favWon' => 0, 'p1Won' => 0, 'p1Fav' => 0, 'off' => 0, 'offP1Won' => 0, 'offFavWon' => 0,
            'noOdds' => 0, 'noOddsP1Won' => 0, 'noOddsHits' => 0, 'noSnapshot' => 0, 'value' => 0, 'valueWon' => 0,
            'scored' => 0, 'errFinal' => 0.0, 'errMarket' => 0.0];

        foreach ($rows as $row) {
            $review   = json_decode((string) $row['review'], true) ?: [];
            $analysis = json_decode((string) $row['analysis'], true) ?: [];
            $hit      = ($review['verdict'] ?? '') === 'hit';
            $won      = ! empty($review['topWon']);
            $n++;
            $hits   += $hit ? 1 : 0;
            $topWon += $won ? 1 : 0;

            $type = self::SCOPES[$row['discipline'] ?? ''] ?? 'Unknown';
            $byType[$type] ??= ['races' => 0, 'hits' => 0, 'pick1_won' => 0];
            $byType[$type]['races']++;
            $byType[$type]['hits']      += $hit ? 1 : 0;
            $byType[$type]['pick1_won'] += $won ? 1 : 0;

            $winner = (string) ($review['winner']['number'] ?? '');
            $market = self::market($row['pre_race'] ?? null);

            // Only value tips the system picked from the market (older analyses let the AI name one itself)
            if (($analysis['baseline'] ?? '') === 'market' && ! empty($analysis['value']['number'])) {
                $m['value']++;
                $m['valueWon'] += (string) $analysis['value']['number'] === $winner ? 1 : 0;
            }

            if ($market === null) {
                $m['noSnapshot']++;
            } elseif ($market['baseline'] !== 'market' || $market['favourite'] === null) {
                $m['noOdds']++;
                $m['noOddsP1Won'] += $won ? 1 : 0;
                $m['noOddsHits']  += $hit ? 1 : 0;
            } else {
                $pick1  = (string) ($analysis['picks'][0]['number'] ?? '');
                $favWon = $winner !== '' && $market['favourite'] === $winner;
                $m['priced']++;
                if (($err = self::errorScores($row['pre_race'] ?? null, $winner)) !== null) {
                    $m['scored']++;
                    $m['errFinal']  += $err['final'];
                    $m['errMarket'] += $err['market'];
                }
                $m['p1Won']  += $won ? 1 : 0;
                $m['favWon'] += $favWon ? 1 : 0;
                if ($pick1 === $market['favourite']) {
                    $m['p1Fav']++;
                } else {
                    $m['off']++;
                    $m['offP1Won']  += $won ? 1 : 0;
                    $m['offFavWon'] += $favWon ? 1 : 0;
                }
            }
        }

        $pct = static fn ($a, $b) => $b > 0 ? round($a / $b * 100) : null;

        return [
            'analysis' => [
                'reviews'           => $n,
                'hits'              => $hits,
                'hit_rate_pct'      => $pct($hits, $n),
                'top_pick_won'      => $topWon,
                'top_pick_rate_pct' => $pct($topWon, $n),
                'by_race_type'      => array_map(static fn ($t) => $t + ['hit_rate_pct' => $pct($t['hits'], $t['races']), 'pick1_rate_pct' => $pct($t['pick1_won'], $t['races'])], $byType),
            ],
            'market' => [
                'races_with_odds'                 => $m['priced'],
                'pick1_won'                       => $m['p1Won'],
                'pick1_rate_pct'                  => $pct($m['p1Won'], $m['priced']),
                'favourite_won'                   => $m['favWon'],
                'favourite_rate_pct'              => $pct($m['favWon'], $m['priced']),
                'pick1_was_favourite'             => $m['p1Fav'],
                'pick1_off_favourite'             => $m['off'],
                'off_favourite_pick1_won'         => $m['offP1Won'],
                'off_favourite_favourite_won'     => $m['offFavWon'],
                'races_without_odds'              => $m['noOdds'],
                'without_odds_pick1_rate_pct'     => $pct($m['noOddsP1Won'], $m['noOdds']),
                'without_odds_hit_rate_pct'       => $pct($m['noOddsHits'], $m['noOdds']),
                'races_before_odds_were_recorded' => $m['noSnapshot'],
                'value_tips'                      => $m['value'],
                'value_won'                       => $m['valueWon'],
                // Brier score per race (lower is better): the final chances against the market's alone
                'error_races'                     => $m['scored'],
                'error_score_final'               => $m['scored'] ? round($m['errFinal'] / $m['scored'], 4) : null,
                'error_score_market'              => $m['scored'] ? round($m['errMarket'] / $m['scored'], 4) : null,
                'error_vs_market_pct'             => $m['scored'] && $m['errMarket'] > 0
                    ? round(($m['errMarket'] - $m['errFinal']) / $m['errMarket'] * 100, 1) : null, // + = better than the market
            ],
        ];
    }

    /** The saved report: exact stats plus the AI's assessments and improvement list, cleaned. */
    private function report(array $data, array $stats): array
    {
        $str = static fn ($v, int $max) => mb_substr(trim(is_scalar($v) ? (string) $v : ''), 0, $max);

        $improvements = [];
        foreach (array_slice((array) ($data['improvements'] ?? []), 0, 10) as $i) {
            $suggestion = is_array($i) ? $str($i['suggestion'] ?? '', 500) : '';
            if ($suggestion !== '') {
                $priority       = strtolower($str($i['priority'] ?? '', 10));
                $improvements[] = [
                    'area'       => $str($i['area'] ?? '', 40) ?: 'other',
                    'suggestion' => $suggestion,
                    'priority'   => in_array($priority, self::PRIORITIES, true) ? $priority : 'medium',
                ];
            }
        }
        usort($improvements, static fn ($a, $b) => array_search($a['priority'], self::PRIORITIES, true) <=> array_search($b['priority'], self::PRIORITIES, true));

        return [
            'stats'               => $stats,
            'analysis_assessment' => $str($data['analysis_assessment'] ?? '', 2000),
            'market_assessment'   => $str($data['market_assessment'] ?? '', 2000),
            'improvements'        => $improvements,
        ];
    }

    /** Changes whenever the guidelines in use change (for the analysis cache key). */
    public function fingerprint(): string
    {
        return $this->features->settings(self::FEATURE)['enabled'] ? (string) ($this->current()['id'] ?? '') : 'off';
    }

    /** What the model needs from one review, kept small. */
    private function compact(array $row): array
    {
        $r   = json_decode((string) $row['review'], true) ?: [];
        $a   = json_decode((string) ($row['analysis'] ?? ''), true) ?: [];
        $mkt = self::market($row['pre_race'] ?? null);
        $pos = $r['positions'] ?? [];
        $tip = static fn ($x, $label) => ! empty($x['number'])
            ? "{$label} #{$x['number']} {$x['name']}" . (isset($x['win_chance']) && $x['win_chance'] !== '' ? " ({$x['win_chance']})" : '')
                . ' → ' . (isset($pos[$x['number']]) && $pos[$x['number']] ? 'finished ' . $pos[$x['number']] : 'unplaced')
            : null;

        return array_filter([
            'race'            => $row['race_title'],
            'type'            => self::SCOPES[$row['discipline'] ?? ''] ?? null,
            'date'            => $row['race_date'],
            'analysis_model'  => $row['model'] ?? null,
            'winner'          => isset($r['winner']['number']) ? "#{$r['winner']['number']} " . ($r['winner']['name'] ?? '') . (isset($r['winner']['odds']) ? " (odds {$r['winner']['odds']})" : '') : null,
            'tips'            => array_values(array_filter([
                ...array_map(static fn ($p, $i) => $tip($p, 'pick ' . ($i + 1)), $a['picks'] ?? [], array_keys($a['picks'] ?? [])),
                $tip($a['value'] ?? null, 'value'),
                $tip($a['roughie'] ?? null, 'roughie'),
            ])),
            'market'          => match (true) {
                $mkt === null                                                  => null, // analysed before odds were recorded
                $mkt['baseline'] !== 'market' || $mkt['favourite'] === null => 'no odds at analysis time: tips were the AI\'s own estimate',
                default => "favourite #{$mkt['favourite']} at \${$mkt['odds']}; pick 1 " . ((string) ($a['picks'][0]['number'] ?? '') === $mkt['favourite'] ? 'was' : 'was not') . ' the favourite',
            },
            'verdict'         => $r['verdict'] ?? null,
            'caught_by'       => $r['caughtBy'] ?? null,
            'summary'         => $r['summary'] ?? null,
            'went_wrong'      => $r['went_wrong'] ?? null,
            'winner_missed'   => $r['winner_missed'] ?? null,
            'recommendations' => $r['recommendations'] ?? null,
            'lessons'         => $r['lessons'] ?? null,
        ], static fn ($v) => $v !== null && $v !== '' && $v !== []);
    }

    /**
     * Plain-text guidelines with a known scope, no duplicates, capped. With $minSupport (AI-written lists), a
     * guideline must say how many reviews support it, and fewer than $minSupport drops it; the count is kept.
     * $max defaults to Config\Ai::$insightsMaxGuidelines (the AI's limit); hand-edited lists pass their own.
     */
    public function clean(mixed $list, int $minSupport = 0, ?int $max = null): array
    {
        $max ??= config('Ai')->insightsMaxGuidelines;
        $out  = [];
        $seen = [];

        foreach ((array) $list as $g) {
            $text    = is_array($g) && is_scalar($g['text'] ?? null) ? mb_substr(trim((string) $g['text']), 0, 400) : '';
            $scope   = is_array($g) && is_scalar($g['applies_to'] ?? null) ? (string) $g['applies_to'] : 'all';
            $support = is_array($g) && is_numeric($g['support'] ?? null) ? max(0, (int) $g['support']) : null;
            $key     = mb_strtolower($text);

            if ($text === '' || isset($seen[$key]) || $scope === self::REMOVED_SCOPE
                || ($minSupport > 0 && ($support ?? 0) < $minSupport)) {
                continue;
            }

            $seen[$key] = true;
            $out[]      = ['text' => $text, 'applies_to' => isset(self::SCOPES[$scope]) ? $scope : 'all']
                + ($support !== null ? ['support' => $support] : []);

            if (count($out) >= $max) {
                break;
            }
        }

        return $out;
    }

    private function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    /** Same reasoning-effort cap as race analysis (Config\Ai::$raceAnalysisReasoning) so thinking leaves room for the answer. */
    private function options(int $maxTokens): array
    {
        $options = ['temperature' => 0.2, 'max_tokens' => $maxTokens];
        $effort  = config('Ai')->raceAnalysisReasoning;

        if (in_array($effort, ['low', 'medium', 'high'], true)) {
            $options['reasoning'] = ['effort' => $effort];
        }

        return $options;
    }

    /** LLMs sometimes wrap JSON in prose or fences: take the first { to the last }. */
    private function extract(string $content): ?array
    {
        $start = strpos($content, '{');
        $end   = strrpos($content, '}');
        $data  = ($start !== false && $end > $start) ? json_decode(substr($content, $start, $end - $start + 1), true) : null;

        return is_array($data) ? $data : null;
    }

    private function decode(array $reply): array
    {
        $data = $this->extract($reply['content']);

        if ($data === null) {
            log_message('error', 'AI review insights: unreadable reply from {model} (finish: {finish}, content {len} chars, reasoning {rlen} chars).', [
                'model' => $reply['model'], 'finish' => $reply['finish'] ?: '?', 'len' => strlen($reply['content']), 'rlen' => strlen($reply['reasoning']),
            ]);

            throw new RuntimeException($reply['finish'] === 'length'
                ? "The AI ({$reply['model']}) ran out of reply space before writing the guidelines, even after a retry with more room. Choose a non-reasoning model for \"Learnings from reviews\" under System → AI → Model per feature."
                : 'The AI reply could not be read. Try again, or choose a different model.');
        }

        return $data;
    }
}
