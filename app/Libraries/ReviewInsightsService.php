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

    /**
     * applies_to values: all races or one discipline (RacingFeeds: T, H, G) → race analysis prompt;
     * D → the tip decision model's instructions.
     */
    public const SCOPES = ['all' => 'All races', 'T' => 'Thoroughbred', 'H' => 'Harness', 'G' => 'Greyhound', 'D' => 'Decision model'];

    public const PRIORITIES = ['high', 'medium', 'low'];

    private const OUTPUT_FORMAT = <<<'TXT'
        Reply with ONE JSON object only — no prose, no code fences — in exactly this shape:
        {
          "guidelines": [{"text": "one concrete instruction", "applies_to": "all|T|H|G|D"}],
          "summary": "1-3 sentences: what changed compared with the current guidelines and why",
          "analysis_assessment": "3-6 sentences on the race analysis AI: strengths, recurring mistakes, and whether it is improving",
          "decision_assessment": "3-6 sentences on the tip decision model (green dot): does it add value over the analyst's pick 1, is it calibrated, when does it go wrong",
          "improvements": [{"area": "analysis prompt|decision model|data|model choice|workflow|other", "suggestion": "a concrete upgrade to the system", "priority": "high|medium|low"}]
        }
        applies_to: all = every race, T = thoroughbred, H = harness, G = greyhound, D = instructions for the tip decision model.
        Most important guidelines first. 3-8 improvements. Base the assessments on the measured stats given, not on impressions.
        If the decision model data is thin, say so instead of guessing.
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

        return $row === null ? null : [
            'list'    => json_decode($row['guidelines'], true) ?: [],
            'reportData' => json_decode((string) ($row['report'] ?? ''), true) ?: null,
        ] + $row;
    }

    /**
     * Reads the reviews and current guidelines and saves an updated list as a new version.
     *
     * @return array the saved version (as current() returns it)
     */
    public function generate(?string $userId): array
    {
        $config  = config('Ai');
        $reviews = $this->analyses->reviewed($config->insightsMaxReviews);

        if ($reviews === []) {
            throw new InvalidArgumentException('There are no post-race reviews yet. Review some analyses on the form guide first.');
        }

        $current = $this->current();
        $stats   = $this->stats($reviews);

        $messages = [
            ['role' => 'system', 'content' => $this->features->settings(self::FEATURE)['prompt'] . "\n\n" . self::OUTPUT_FORMAT],
            ['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => 'Current guidelines:' . "\n" . ($current ? $this->json($current['list']) : '(none yet)')],
                ['type' => 'text', 'text' => "Measured performance over these reviews (worked out by the system, exact):\n" . $this->json($stats)],
                ['type' => 'text', 'text' => 'Post-race reviews, newest first (' . count($reviews) . "). Each has the analysis AI's tips and the decision model's verdict:\n" . $this->json(array_map([$this, 'compact'], $reviews))],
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
        $list = $this->clean($data['guidelines'] ?? []);

        if ($list === []) {
            throw new RuntimeException('The AI returned no guidelines. Try again.');
        }

        $this->guidelines->insert([
            'guidelines'   => $this->json($list),
            'summary'      => mb_substr(trim(is_scalar($data['summary'] ?? null) ? (string) $data['summary'] : ''), 0, 1000),
            'report'       => $this->json($this->report($data, $stats)),
            'review_count' => count($reviews),
            'model'        => mb_substr($reply['model'], 0, 120),
            'tokens'       => (int) ($reply['usage']['total_tokens'] ?? 0),
            'cost'         => isset($reply['usage']['cost']) ? (float) $reply['usage']['cost'] : null,
            'created_by'   => $userId,
        ]);

        return $this->current();
    }

    /** Saves a hand-edited list (one guideline per line, optional "[T] ", "[H] ", "[G] " prefix) as a new version. */
    public function saveManual(string $text, ?string $userId): array
    {
        $list = [];

        foreach (preg_split('/\R/', $text) as $line) {
            $line  = trim(preg_replace('/^(?:[-*•]|\d+[.)])\s+/u', '', trim($line)) ?? ''); // list markers
            $scope = 'all';

            if (preg_match('/^\[(all|T|H|G|D)\]\s*(.*)$/i', $line, $m)) {
                $scope = strtolower($m[1]) === 'all' ? 'all' : strtoupper($m[1]);
                $line  = trim($m[2]);
            }

            $list[] = ['text' => $line, 'applies_to' => $scope];
        }

        $list = $this->clean($list);
        $current = $this->current();

        $this->guidelines->insert([
            'guidelines'   => $this->json($list),
            'summary'      => $list === [] ? 'Guidelines cleared by hand.' : 'Edited by hand.',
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

    /** Guidelines for the tip decision model (applies_to D), appended to its question instructions, or ''. */
    public function decisionBlock(): string
    {
        if (! $this->features->settings(self::FEATURE)['enabled'] || ($current = $this->current()) === null) {
            return '';
        }

        $lines = array_map(static fn ($g) => '- ' . $g['text'], array_filter($current['list'], static fn ($g) => $g['applies_to'] === 'D'));

        return $lines === [] ? '' : "Lessons from reviewing past decisions against results:\n" . implode("\n", $lines);
    }

    /**
     * Exact performance figures over the reviewed analyses, for the AI and the page:
     * analysis AI (hit rate, top pick), tip decision model (green dot), and where they disagreed.
     */
    public function stats(array $rows): array
    {
        $n = $hits = $topWon = 0;
        $d = ['races' => 0, 'won' => 0, 'probSum' => 0, 'agree' => 0, 'agreeWon' => 0, 'disagree' => 0,
            'disagreeDotWon' => 0, 'disagreePick1Won' => 0, 'otherSum' => 0, 'otherN' => 0, 'untippedWon' => 0];
        $byType = [];

        foreach ($rows as $row) {
            $review   = json_decode((string) $row['review'], true) ?: [];
            $analysis = json_decode((string) $row['analysis'], true) ?: [];
            $hit      = ($review['verdict'] ?? '') === 'hit';
            $n++;
            $hits   += $hit ? 1 : 0;
            $topWon += ! empty($review['topWon']) ? 1 : 0;

            $type = self::SCOPES[$row['discipline'] ?? ''] ?? 'Unknown';
            $byType[$type] ??= ['races' => 0, 'hits' => 0];
            $byType[$type]['races']++;
            $byType[$type]['hits'] += $hit ? 1 : 0;

            $dec = $analysis['decision'] ?? null;
            if (! is_array($dec) || ! isset($dec['likely']) || ! array_key_exists('likelyWon', $review) || $review['likelyWon'] === null) {
                continue;
            }

            $won   = (bool) $review['likelyWon'];
            $pick1 = (string) ($analysis['picks'][0]['number'] ?? '');
            $d['races']++;
            $d['won']     += $won ? 1 : 0;
            $d['probSum'] += (float) ($dec['probabilities'][$dec['likely']] ?? 0);

            if ((string) $dec['likely'] === $pick1) {
                $d['agree']++;
                $d['agreeWon'] += $won ? 1 : 0;
            } else {
                $d['disagree']++;
                $d['disagreeDotWon']   += $won ? 1 : 0;
                $d['disagreePick1Won'] += ! empty($review['topWon']) ? 1 : 0;
            }

            if (isset($dec['other']) && is_numeric($dec['other'])) {
                $d['otherSum'] += (float) $dec['other'];
                $d['otherN']++;
                $d['untippedWon'] += $hit ? 0 : 1;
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
                'by_race_type'      => array_map(static fn ($t) => $t + ['hit_rate_pct' => $pct($t['hits'], $t['races'])], $byType),
            ],
            'decision' => [
                'races_scored'               => $d['races'],
                'likely_hit_won'             => $d['won'],
                'likely_hit_rate_pct'        => $pct($d['won'], $d['races']),
                'avg_likely_probability_pct' => $d['races'] ? round($d['probSum'] / $d['races']) : null, // vs actual rate = calibration
                'agreed_with_pick1'          => $d['agree'],
                'agreed_and_won'             => $d['agreeWon'],
                'disagreed_with_pick1'       => $d['disagree'],
                'disagreed_dot_won'          => $d['disagreeDotWon'],
                'disagreed_pick1_won'        => $d['disagreePick1Won'],
                'avg_untipped_probability_pct' => $d['otherN'] ? round($d['otherSum'] / $d['otherN']) : null,
                'untipped_winner_rate_pct'   => $pct($d['untippedWon'], $d['otherN']),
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
            'decision_assessment' => $str($data['decision_assessment'] ?? '', 2000),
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
        $dec = $a['decision'] ?? null;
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
            'decision_model'  => is_array($dec) && isset($dec['likely']) ? array_filter([
                'model'          => $dec['model'] ?? null,
                'green_dot'      => '#' . $dec['likely'] . ' at ' . ($dec['probabilities'][$dec['likely']] ?? '?') . '%',
                'probabilities'  => $dec['probabilities'] ?? null,
                'untipped_wins'  => isset($dec['other']) ? $dec['other'] . '%' : null,
                'confidence'     => isset($dec['confidence']) ? $dec['confidence'] . '%' : null,
                'green_dot_won'  => $r['likelyWon'] ?? null,
            ], static fn ($v) => $v !== null) : 'not used for this race',
            'verdict'         => $r['verdict'] ?? null,
            'caught_by'       => $r['caughtBy'] ?? null,
            'summary'         => $r['summary'] ?? null,
            'went_wrong'      => $r['went_wrong'] ?? null,
            'winner_missed'   => $r['winner_missed'] ?? null,
            'recommendations' => $r['recommendations'] ?? null,
            'lessons'         => $r['lessons'] ?? null,
        ], static fn ($v) => $v !== null && $v !== '' && $v !== []);
    }

    /** Plain-text guidelines with a known scope, no duplicates, capped. */
    public function clean(mixed $list): array
    {
        $out  = [];
        $seen = [];

        foreach ((array) $list as $g) {
            $text  = is_array($g) && is_scalar($g['text'] ?? null) ? mb_substr(trim((string) $g['text']), 0, 400) : '';
            $scope = is_array($g) && is_scalar($g['applies_to'] ?? null) ? (string) $g['applies_to'] : 'all';
            $key   = mb_strtolower($text);

            if ($text === '' || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $out[]      = ['text' => $text, 'applies_to' => isset(self::SCOPES[$scope]) ? $scope : 'all'];

            if (count($out) >= config('Ai')->insightsMaxGuidelines) {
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
