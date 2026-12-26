<?php

namespace App\Libraries;

use App\Models\AiReviewReportModel;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Review analysis (Racing → Guidelines, feature key: review_analysis): the AI reads the post-race reviews and reports
 * how the tips are doing, with suggested updates and fixes to the system for an admin to act on. Each report is saved
 * in ai_review_reports. It never changes the guidelines: that is ReviewInsightsService.
 *
 * Every matching review is read, however many there are: start() fixes the list, batch() has the AI note what one part
 * of it shows, finish() writes the report from those notes and stats measured over all of them. The page calls the steps
 * one by one (public/js/guidelines.js). What is done is kept for a few hours, so a failed step can be tried again alone.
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

    /** Reply format of one part: findings for finish() to put together, not a report. */
    private const BATCH_FORMAT = <<<'TXT'
        This is part {n} of {parts} of the reviews. Do not write the report yet: note what these reviews show, for the report written from all parts later.
        Reply with ONE JSON object only — no prose, no code fences — in exactly this shape:
        {
          "findings": [{"finding": "one recurring mistake, strength or missing piece of data, in one or two sentences", "reviews": how many of these reviews show it, "race_types": "all|thoroughbred|harness|greyhound", "example": "one review that shows it, in a few words"}],
          "market": "1-3 sentences: what these reviews show about following or leaving the market"
        }
        findings: up to 12, most common first. Count honestly; a finding of one review only when it is serious.
        TXT;

    private const RUN_TTL = 21600;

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
     * Fixes which reviews are read: all that match, up to now.
     *
     * @param string|null $from       only reviews written from this time on (UTC, Y-m-d H:i:s); null = all
     * @param bool        $marketOnly only reviews of analyses made on the market baseline
     *
     * @return array{run: string, reviews: int, batches: int}
     */
    public function start(?string $userId, ?string $from = null, bool $marketOnly = false): array
    {
        if (! $this->features->settings(self::FEATURE)['enabled']) {
            throw new RuntimeException('Review analysis is switched off under System → AI.');
        }

        try {
            $this->reports->latest(); // before paying for an answer that could not be saved
        } catch (Throwable $e) {
            throw new RuntimeException('The reports table is missing. Run the database migrations first.', 0, $e);
        }

        $ids = $this->insights->matchingIds($from, $marketOnly);
        $run = bin2hex(random_bytes(12));
        $this->keep($run, ['user' => $userId, 'from' => $from, 'market_only' => $marketOnly, 'batches' => array_chunk($ids, max(1, config('Ai')->reviewAnalysisBatch))]);

        return ['run' => $run, 'reviews' => count($ids), 'batches' => count($this->run($run, $userId)['batches'])];
    }

    /** Has the AI read part $index (from 0) of the run. Done before: returns at once, without asking again. */
    public function batch(?string $userId, string $run, int $index): void
    {
        $state = $this->run($run, $userId);
        $key   = self::key($run) . '_' . $index;
        $ids   = $state['batches'][$index] ?? throw new InvalidArgumentException('There is no such part.');

        if (is_array(cache($key))) {
            return;
        }

        $reviews = $this->insights->reviewsById($ids);
        $notes   = ['reviews' => count($reviews), 'findings' => [], 'market' => '', 'tokens' => 0, 'cost' => null];

        if ($reviews !== []) { // all deleted since the start: nothing to read
            $reply = $this->ai->chatJson(self::FEATURE, [
                ['role' => 'system', 'content' => $this->features->settings(self::FEATURE)['prompt'] . "\n\n"
                    . strtr(self::BATCH_FORMAT, ['{n}' => (string) ($index + 1), '{parts}' => (string) count($state['batches'])])],
                ['role' => 'user', 'content' => [
                    $this->insights->reviewsPart($reviews),
                    ...$this->features->contextParts(self::FEATURE),
                    ['type' => 'text', 'text' => 'Note what these reviews show, in the JSON format described.'],
                ]],
            ], $this->options());

            $notes = $this->cleanNotes((array) $reply['data']) + ['tokens' => (int) ($reply['usage']['total_tokens'] ?? 0),
                'cost' => isset($reply['usage']['cost']) ? (float) $reply['usage']['cost'] : null] + $notes;
            if ($notes['findings'] === []) {
                throw $this->unusable($reply);
            }
        }

        cache()->save($key, $notes, self::RUN_TTL);
    }

    /**
     * Writes and saves the report once every part is read.
     *
     * @return array the saved report (as current() returns it)
     */
    public function finish(?string $userId, string $run): array
    {
        $state = $this->run($run, $userId);
        if ($state['done'] ?? false) {
            return $this->current(); // the answer to the first request got lost on the way
        }

        $notes = [];
        foreach (array_keys($state['batches']) as $i) {
            $notes[$i] = cache(self::key($run) . '_' . $i);
            if (! is_array($notes[$i])) {
                throw new RuntimeException('Part ' . ($i + 1) . ' of the reviews has not been read yet.');
            }
        }

        $reviews = $this->insights->reviewsById(array_merge(...$state['batches']));
        if ($reviews === []) {
            throw new InvalidArgumentException('Those reviews have been deleted.');
        }

        $data       = $this->insights->measured($reviews, $state['from'], $state['market_only']);
        $past       = AnalysisStats::citations($reviews);
        $guidelines = array_map(static fn ($g) => '[' . ReviewInsightsService::scopeLabel($g) . '] ' . $g['text'], $this->insights->current()['list'] ?? []);
        $found      = array_map(static fn ($n, $i) => ['part' => $i + 1, 'reviews' => $n['reviews'], 'findings' => $n['findings'], 'market' => $n['market']], $notes, array_keys($notes));

        $reply = $this->ai->chatJson(self::FEATURE, [
            ['role' => 'system', 'content' => $this->features->settings(self::FEATURE)['prompt'] . "\n\n" . self::OUTPUT_FORMAT],
            ['role' => 'user', 'content' => [
                ...$data['parts'],
                ['type' => 'text', 'text' => 'What all ' . count($reviews) . ' reviews show. You read them in ' . count($found) . ' parts, newest first, and noted this for each. '
                    . 'The counts are per part: the same finding in several parts adds up. A finding in most parts is a pattern; one that is only in the older parts may be fixed already. '
                    . "Say in how many reviews a problem was found:\n" . json_encode($found, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)],
                ['type' => 'text', 'text' => 'Past races as a help (exact): analyses shown case notes of similar past races ("with") against those that were not ("without"), '
                    . "then how analyses did that cited case notes or winner profiles (guidelines are measured elsewhere):\n" . json_encode($past['learning'] + [
                        'cited' => self::mostCited($past['references'])], JSON_UNESCAPED_UNICODE)],
                ['type' => 'text', 'text' => "Guidelines the race analysis has now (for information):\n" . (implode("\n", $guidelines) ?: '(none)')],
                ...$this->features->contextParts(self::FEATURE),
                ['type' => 'text', 'text' => 'Write the report in the JSON format described.'],
            ]],
        ], $this->options());

        $report = $this->clean((array) $reply['data']);

        if ($report['analysis_assessment'] === '' && $report['improvements'] === []) {
            throw $this->unusable($reply);
        }

        $costs = array_filter([...array_column($notes, 'cost'), $reply['usage']['cost'] ?? null], 'is_numeric');
        $this->reports->insert([
            'report'       => json_encode(['range' => $data['range'], 'stats' => $data['stats']] + $report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'review_count' => count($reviews),
            'model'        => mb_substr($reply['model'], 0, 120),
            'tokens'       => array_sum(array_column($notes, 'tokens')) + (int) ($reply['usage']['total_tokens'] ?? 0),
            'cost'         => $costs === [] ? null : array_sum($costs),
            'created_by'   => $userId,
        ]);

        $this->keep($run, ['done' => true] + $state);
        foreach (array_keys($notes) as $i) {
            cache()->delete(self::key($run) . '_' . $i);
        }

        return $this->current();
    }

    private static function key(string $run): string
    {
        return 'review_analysis_' . $run;
    }

    private function keep(string $run, array $state): void
    {
        cache()->save(self::key($run), $state, self::RUN_TTL);
    }

    /** The run as start() kept it: only for the user who started it. */
    private function run(string $run, ?string $userId): array
    {
        $state = preg_match('/^[0-9a-f]{24}$/', $run) ? cache(self::key($run)) : null;

        if (! is_array($state) || $state['user'] !== $userId) {
            throw new InvalidArgumentException('This analysis is no longer available. Start it again.');
        }

        return $state;
    }

    /** Case notes and winner profiles cited most, so the list stays short over many reviews. */
    private static function mostCited(array $references): array
    {
        $list = array_values(array_filter($references, static fn ($r) => $r['kind'] !== 'guideline'));
        usort($list, static fn ($a, $b) => ($b['analyses'] ?? 0) <=> ($a['analyses'] ?? 0));

        return array_slice($list, 0, 30);
    }

    private function unusable(array $reply): RuntimeException
    {
        log_message('error', 'AI review analysis: unusable reply from {model} (finish: {finish}, {len} chars).', [
            'model' => $reply['model'], 'finish' => $reply['finish'] ?: '?', 'len' => strlen($reply['content']),
        ]);

        return new RuntimeException($reply['finish'] === 'length'
            ? 'The AI ran out of reply space before finishing. Try again, or choose a non-reasoning model for "Review analysis" under System → AI.'
            : 'The AI reply could not be read. Try again, or choose a different model for "Review analysis" under System → AI.');
    }

    /** One part's notes: plain strings, at most 12 findings. */
    private function cleanNotes(array $data): array
    {
        $str      = static fn ($v, int $max) => mb_substr(trim(is_scalar($v) ? (string) $v : ''), 0, $max);
        $findings = [];
        foreach ((array) ($data['findings'] ?? []) as $f) {
            if (is_array($f) && $str($f['finding'] ?? '', 500) !== '') {
                $findings[] = ['finding' => $str($f['finding'], 500), 'reviews' => max(1, (int) $str($f['reviews'] ?? 1, 6)),
                    'race_types' => $str($f['race_types'] ?? '', 60), 'example' => $str($f['example'] ?? '', 250)];
            }
        }

        return ['findings' => array_slice($findings, 0, 12), 'market' => $str($data['market'] ?? '', 800)];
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
