<?php

namespace App\Libraries;

use App\Models\AiReviewReportModel;
use RuntimeException;
use Throwable;

/**
 * Review analysis (Racing → Guidelines, feature key: review_analysis): the AI reads the post-race reviews and reports
 * how the tips are doing, with suggested updates and fixes to the system for an admin to act on. Each report is saved
 * in ai_review_reports. It never changes the guidelines: that is ReviewInsightsService.
 */
class ReviewAnalysisService
{
    public const FEATURE = 'review_analysis';

    public const PRIORITIES = ['high', 'medium', 'low'];

    private const OUTPUT_FORMAT = <<<'TXT'
        Reply with ONE JSON object only — no prose, no code fences — in exactly this shape:
        {
          "analysis_assessment": "3-6 sentences on the race analysis AI: strengths, recurring mistakes, and whether it is improving",
          "market_assessment": "3-6 sentences comparing the tips with the market: pick 1 against simply backing the favourite; whether the AI's adjustments make the final chances more accurate than the market's (error_score_final vs error_score_market, lower is better); what happened when pick 1 was moved off the favourite",
          "improvements": [{"area": "analysis prompt|market|data|model choice|workflow|other", "suggestion": "a concrete update or fix to the system, and what in the reviews shows it is needed", "priority": "high|medium|low"}]
        }
        Base the assessments on the measured stats given, not on impressions. If the market data is thin (few races with an odds
        snapshot), say so instead of guessing.
        improvements: up to 8, only ones the reviews show are needed; an empty list is fine. One race is not a pattern.
        Do not write or change guidelines: another feature does that. They are given only so you know what is already covered.
        Already in place, so do not suggest them:
        - Races with no odds are analysed on purpose, on the AI's own win chances, to measure how those tips do against the ones made
          with odds. Report how they compare (without_odds_… in the stats); do not suggest refusing them.
        - Each runner's price move is worked out by the system and labelled firmed, drifted or steady, where the feed has a price
          history. A price that moved after the analysis was made is not a mistake of the analysis.
        - The system ranks the picks, picks the value tip, caps the adjustments and keeps the avoid list clear of picks.
        TXT;

    public function __construct(
        private ?OpenRouterService $ai = null,
        private ?AiFeatureService $features = null,
        private ?AiReviewReportModel $reports = null,
        private ?ReviewInsightsService $insights = null,
    ) {
        $this->ai       ??= service('openRouter');
        $this->features ??= new AiFeatureService();
        $this->reports  ??= new AiReviewReportModel();
        $this->insights ??= new ReviewInsightsService();
    }

    /** The newest report ('reportData' = decoded) plus its row, or null when there is none or it can't be read. */
    public function current(): ?array
    {
        try {
            $row = $this->reports->latest();
        } catch (Throwable $e) {
            log_message('error', 'AI review reports could not be read: {msg}', ['msg' => $e->getMessage()]); // e.g. migrations not run yet

            return null;
        }

        return $row === null ? null : ['reportData' => json_decode((string) $row['report'], true) ?: []] + $row;
    }

    /**
     * Has the AI assess the tips and suggest system improvements from the reviews, and saves the report.
     *
     * @param string|null $from       only reviews written from this time on (UTC, Y-m-d H:i:s); null = all
     * @param bool        $marketOnly only reviews of analyses made on the market baseline
     *
     * @return array the saved report (as current() returns it)
     */
    public function analyse(?string $userId, ?string $from = null, bool $marketOnly = false): array
    {
        if (! $this->features->settings(self::FEATURE)['enabled']) {
            throw new RuntimeException('Review analysis is switched off under System → AI.');
        }

        try {
            $this->reports->latest(); // before paying for an answer that could not be saved
        } catch (Throwable $e) {
            throw new RuntimeException('The reports table is missing. Run the database migrations first.', 0, $e);
        }

        $data       = $this->insights->reviewData($from, $marketOnly);
        $past       = AnalysisStats::citations($data['reviews']);
        $guidelines = array_map(static fn ($g) => '[' . ReviewInsightsService::scopeLabel($g) . '] ' . $g['text'], $this->insights->current()['list'] ?? []);

        $reply = $this->ai->chatJson(self::FEATURE, [
            ['role' => 'system', 'content' => $this->features->settings(self::FEATURE)['prompt'] . "\n\n" . self::OUTPUT_FORMAT],
            ['role' => 'user', 'content' => [
                ...$data['parts'],
                ['type' => 'text', 'text' => 'Past races as a help (exact): analyses shown case notes of similar past races ("with") against those that were not ("without"), '
                    . "then how analyses did that cited case notes or winner profiles (guidelines are measured elsewhere):\n" . json_encode($past['learning'] + [
                        'cited' => array_values(array_filter($past['references'], static fn ($r) => $r['kind'] !== 'guideline'))], JSON_UNESCAPED_UNICODE)],
                ['type' => 'text', 'text' => "Guidelines the race analysis has now (for information):\n" . (implode("\n", $guidelines) ?: '(none)')],
                ...$this->features->contextParts(self::FEATURE),
                ['type' => 'text', 'text' => 'Write the report in the JSON format described.'],
            ]],
        ], $this->options());

        $report = $this->clean((array) $reply['data']);

        if ($report['analysis_assessment'] === '' && $report['improvements'] === []) {
            log_message('error', 'AI review analysis: unusable reply from {model} (finish: {finish}, {len} chars).', [
                'model' => $reply['model'], 'finish' => $reply['finish'] ?: '?', 'len' => strlen($reply['content']),
            ]);

            throw new RuntimeException($reply['finish'] === 'length'
                ? 'The AI ran out of reply space before finishing. Try again, or choose a non-reasoning model for "Review analysis" under System → AI.'
                : 'The AI reply could not be read. Try again, or choose a different model for "Review analysis" under System → AI.');
        }

        $this->reports->insert([
            'report'       => json_encode(['range' => $data['range'], 'stats' => $data['stats']] + $report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'review_count' => count($data['reviews']),
            'model'        => mb_substr($reply['model'], 0, 120),
            'tokens'       => (int) ($reply['usage']['total_tokens'] ?? 0),
            'cost'         => isset($reply['usage']['cost']) ? (float) $reply['usage']['cost'] : null,
            'created_by'   => $userId,
        ]);

        return $this->current();
    }

    /** The AI's assessments and improvement list: known keys, plain strings, most important first. */
    public function clean(array $data): array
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
            'analysis_assessment' => $str($data['analysis_assessment'] ?? '', 2000),
            'market_assessment'   => $str($data['market_assessment'] ?? '', 2000),
            'improvements'        => $improvements,
        ];
    }

    /** Same reasoning-effort cap as race analysis, so thinking leaves room for the answer. */
    private function options(): array
    {
        $config  = config('Ai');
        $options = ['temperature' => 0.2, 'max_tokens' => $config->insightsMaxTokens];

        if (in_array($config->raceAnalysisReasoning, ['low', 'medium', 'high'], true)) {
            $options['reasoning'] = ['effort' => $config->raceAnalysisReasoning];
        }

        return $options;
    }
}
