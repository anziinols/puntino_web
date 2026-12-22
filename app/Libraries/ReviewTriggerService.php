<?php

namespace App\Libraries;

use App\Models\RaceAnalysisModel;
use Throwable;

/**
 * Review trigger (feature key: review_trigger), using a decision model through OpenRouter's Decisions API.
 *
 * After each post-race review, the decision model sorts the review's recommendations into the review error
 * categories (Config\Ai::$reviewErrorTags, analysis errors only) or "other". The categories are saved on the
 * review (review.themes). The system counts them over the reviews written since the current guideline version;
 * when one reaches Config\Ai::$reviewTriggerMin reviews, the background run starts (php spark reviews:auto):
 * it reviews the other resulted races, then updates the guidelines with the recurring problems as their focus.
 * A new guideline version restarts the count, so the same problem does not keep triggering once addressed.
 */
class ReviewTriggerService
{
    public const FEATURE = 'review_trigger';

    private const OTHER = 'other';

    /** Cache key held while a background run is going, so reviews written meanwhile don't start another. */
    public const LOCK = 'review_trigger_running';

    private const LOCK_TTL = 1800;

    /** Cache key: recurring-review total when the last run failed to update the guidelines or found no update needed (see shouldStart()). */
    public const FAILED_AT = 'review_trigger_failed_at';

    public function __construct(
        private ?OpenRouterService $ai = null,
        private ?AiFeatureService $features = null,
        private ?RaceAnalysisModel $analyses = null,
        private ?ReviewInsightsService $insights = null,
    ) {
        $this->ai       ??= service('openRouter');
        $this->features ??= new AiFeatureService();
        $this->analyses ??= new RaceAnalysisModel();
        $this->insights ??= new ReviewInsightsService();
    }

    /** True when the trigger is switched on and a decision model is chosen. */
    public function ready(): bool
    {
        return $this->features->settings(self::FEATURE)['enabled']
            && service('aiSettings')->modelFor(self::FEATURE) !== null
            && service('openRouterKey')->exists();
    }

    /**
     * Runs after a review is saved (web request): sorts its recommendations, then starts the background run when a
     * category now recurs. Never throws: a trigger failure must not lose the review.
     *
     * @return array{themes: list<array>, recurring: array<string, int>, started: bool, message: string}|null null when the trigger is off
     */
    public function afterReview(string $analysisId, array $review): ?array
    {
        if (! $this->ready()) {
            return null;
        }

        try {
            $themes = $this->classifyAndSave($analysisId, $review);
            $recur  = $this->recurring();
            $start  = $recur !== [] && $this->shouldStart($recur);

            if ($start) {
                cache()->save(self::LOCK, time(), self::LOCK_TTL);
                BackgroundSpark::start('reviews:auto');
            }

            return ['themes' => $themes, 'recurring' => $recur, 'started' => $start, 'message' => $this->message($recur, $start)];
        } catch (Throwable $e) {
            cache()->delete(self::LOCK);
            log_message('error', 'Review trigger failed for {id}: {msg}', ['id' => $analysisId, 'msg' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Sorts one review's recommendations with the decision model and saves them on the review (review.themes).
     *
     * @return list<array{text: string, theme: string, confidence: int}>
     */
    public function classifyAndSave(string $analysisId, array $review): array
    {
        $themes = $this->classify($review);
        $this->analyses->saveThemes($analysisId, $themes);

        return $themes;
    }

    /**
     * One Decisions API call: a "choice" question per recommendation, the categories as options.
     *
     * @return list<array{text: string, theme: string, confidence: int}>
     */
    public function classify(array $review): array
    {
        $recs = array_values(array_filter(array_map(static fn ($r) => is_scalar($r) ? trim((string) $r) : '', (array) ($review['recommendations'] ?? []))));
        if ($recs === []) {
            return [];
        }

        $criteria  = $this->criteria();
        $prompt    = $this->features->settings(self::FEATURE)['prompt'];
        $questions = [];
        foreach ($recs as $i => $text) {
            $questions['rec_' . $i] = [
                'type'         => 'choice',
                'instructions' => $prompt . "\n\nRecommendation: \"{$text}\"",
                'criteria'     => $criteria,
            ];
        }

        $reply = $this->ai->decide(self::FEATURE, [
            'race_review' => array_filter([
                'summary'         => $review['summary'] ?? null,
                'went_wrong'      => $review['went_wrong'] ?? null,
                'winner_missed'   => $review['winner_missed'] ?? null,
                'recommendations' => $recs,
            ]),
        ], $questions);

        $out = [];
        foreach ($recs as $i => $text) {
            $out[] = ['text' => mb_substr($text, 0, 400)] + $this->pick($reply['answers']['rec_' . $i] ?? null, $criteria);
        }

        return $out;
    }

    /**
     * The chosen category from one answer: the most probable option, if it reaches the confidence floor and is a
     * known category; otherwise "other".
     *
     * @return array{theme: string, confidence: int}
     */
    public function pick(mixed $answer, ?array $criteria = null): array
    {
        $criteria ??= $this->criteria();
        $best       = self::OTHER;
        $top        = 0.0;

        foreach ((array) (is_array($answer) ? ($answer['probabilities'] ?? []) : []) as $option => $p) {
            if (isset($criteria[(string) $option]) && is_numeric($p) && (float) $p > $top) {
                $top  = (float) $p;
                $best = (string) $option;
            }
        }

        $floor = config('Ai')->reviewTriggerMinConfidence;

        return ['theme' => $top >= $floor ? $best : self::OTHER, 'confidence' => (int) round(min(1, $top) * 100)];
    }

    /** Options: each analysis-error category (not luck / data_gap), plus "other". */
    private function criteria(): array
    {
        $config   = config('Ai');
        $criteria = [];
        foreach ($config->reviewErrorTags as $tag => $meaning) {
            if (! in_array($tag, $config->reviewNonErrorTags, true)) {
                $criteria[$tag] = "Change how the analysis handles this: it {$meaning}.";
            }
        }
        $criteria[self::OTHER] = 'None of these, or about luck, missing data or the system rather than rating runners.';

        return $criteria;
    }

    /**
     * Categories recurring in the reviews written since the current guideline version (all reviews when there is
     * none): category => number of reviews whose recommendations fall in it, for those at Config\Ai::$reviewTriggerMin
     * or more. A review counts once per category; "other" never counts.
     *
     * @return array<string, int>
     */
    public function recurring(?array $rows = null): array
    {
        $rows ??= $this->analyses->reviewed(1000, $this->since());

        return array_filter($this->themeCounts($rows), static fn ($n) => $n >= config('Ai')->reviewTriggerMin);
    }

    /**
     * Every category's review count over $rows (reviews without themes count for nothing), most frequent first.
     *
     * @return array<string, int>
     */
    public function themeCounts(array $rows): array
    {
        $counts = [];
        foreach ($rows as $row) {
            $review = json_decode((string) ($row['review'] ?? ''), true) ?: [];
            $seen   = [];
            foreach ((array) ($review['themes'] ?? []) as $t) {
                $theme = is_array($t) ? (string) ($t['theme'] ?? '') : '';
                if ($theme !== '' && $theme !== self::OTHER && ! isset($seen[$theme])) {
                    $counts[$theme] = ($counts[$theme] ?? 0) + 1;
                    $seen[$theme]   = true;
                }
            }
        }
        arsort($counts);

        return $counts;
    }

    /** When the guidelines in use were saved (UTC), or null when there are none: counting starts there. */
    public function since(): ?string
    {
        $created = $this->insights->current()['created_at'] ?? null;

        return $created !== null ? (string) $created : null;
    }

    /**
     * Not while a run is going; and after a run that failed to update the guidelines, only once the recurring
     * reviews have grown by Config\Ai::$reviewTriggerMin more, so a failing update is not retried (and paid for)
     * after every review.
     */
    private function shouldStart(array $recurring): bool
    {
        if (cache(self::LOCK) !== null) {
            return false;
        }

        $failedAt = cache(self::FAILED_AT);

        return ! is_int($failedAt) || array_sum($recurring) >= $failedAt + config('Ai')->reviewTriggerMin;
    }

    private function message(array $recurring, bool $started): string
    {
        if ($recurring === []) {
            return '';
        }

        $list = implode(', ', array_map(static fn ($t, $n) => str_replace('_', ' ', $t) . " ({$n} reviews)", array_keys($recurring), $recurring));

        return $started
            ? "Recurring since the current guidelines: {$list}. Reviewing the other resulted races and updating the guidelines in the background."
            : "Recurring since the current guidelines: {$list}. A guideline update is already running or waiting for more reviews.";
    }

    /** Called by the background run when it ends: frees the lock, and remembers a guideline update that failed or changed nothing. */
    public static function finish(?int $failedAtTotal): void
    {
        cache()->delete(self::LOCK);

        if ($failedAtTotal === null) {
            cache()->delete(self::FAILED_AT);
        } else {
            cache()->save(self::FAILED_AT, $failedAtTotal, 30 * DAY);
        }
    }

    /** For the admin page: every category's count since the current guidelines, and whether a run is going. */
    public function status(): array
    {
        try {
            $rows = $this->analyses->reviewed(1000, $this->since());
        } catch (Throwable $e) {
            return ['counts' => [], 'classified' => 0, 'reviews' => 0, 'running' => false, 'since' => null];
        }

        return [
            'counts'     => $this->themeCounts($rows),
            'classified' => count(array_filter($rows, static fn ($r) => array_key_exists('themes', json_decode((string) $r['review'], true) ?: []))),
            'reviews'    => count($rows),
            'running'    => cache(self::LOCK) !== null,
            'since'      => $this->since(),
        ];
    }
}
