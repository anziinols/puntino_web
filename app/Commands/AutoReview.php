<?php

namespace App\Commands;

use App\Libraries\GuidelineUpdater;
use App\Libraries\RaceOutcomeService;
use App\Libraries\RaceReviewService;
use App\Libraries\ReviewInsightsService;
use App\Libraries\ReviewTriggerService;
use App\Models\AuditLogModel;
use App\Models\RaceAnalysisModel;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use InvalidArgumentException;
use Throwable;

/**
 * The background run the review trigger starts (ReviewTriggerService) once the decision model finds the same kind
 * of recommendation in Config\Ai::$reviewTriggerMin reviews since the current guidelines. No cron is needed.
 *
 * 1. settles every user's saved analyses whose race has run;
 * 2. reviews each resulted one not reviewed yet, and has the decision model sort its recommendations;
 * 3. sorts older reviews since the current guidelines that have no categories yet;
 * 4. if categories still recur, updates the guidelines with them as the focus.
 *
 * Can also be run by hand: php spark reviews:auto [--days=7] [--limit=10] [--no-insights]
 */
class AutoReview extends BaseCommand
{
    protected $group       = 'Puntino';
    protected $name        = 'reviews:auto';
    protected $description = 'Reviews saved AI analyses of resulted races and updates the guidelines when the review trigger finds recurring mistakes.';
    protected $usage       = 'reviews:auto [options]';
    protected $options     = [
        '--limit'       => 'Most reviews to write this run (default Config\Ai::$autoReviewLimit).',
        '--days'        => 'Review races from this many days back (default Config\Ai::$autoReviewDays).',
        '--no-insights' => 'Write reviews only: do not update the guidelines.',
    ];

    /** Most older reviews (since the current guidelines) given categories per run. */
    private const BACKFILL = 20;

    public function run(array $params)
    {
        $failedAt = null;

        try {
            $failedAt = $this->work();
        } finally {
            ReviewTriggerService::finish($failedAt); // always free the lock, even after an error
        }

        return EXIT_SUCCESS;
    }

    /** @return int|null the recurring-review total when the guideline update failed, else null */
    private function work(): ?int
    {
        $config = config('Ai');
        $limit  = max(1, (int) (CLI::getOption('limit') ?? $config->autoReviewLimit));
        $days   = max(0, (int) (CLI::getOption('days') ?? $config->autoReviewDays));

        if (($reason = RaceReviewService::unavailableReason()) !== null) {
            CLI::write('Skipped: ' . $reason, 'yellow');

            return null;
        }

        $analyses = new RaceAnalysisModel();
        $trigger  = new ReviewTriggerService();
        $sorts    = $trigger->ready();

        // 1. Results
        $settled = (new RaceOutcomeService())->settleAll($limit * 3);
        CLI::write("Checked {$settled['checked']} pending analyses, {$settled['settled']} settled.");

        // 2. Reviews, each sorted by the decision model
        $reviewer = new RaceReviewService();
        $done     = 0;
        foreach ($analyses->dueForReview($limit, $days, $config->autoReviewMaxAttempts) as $row) {
            try {
                $out = $reviewer->reviewRow($row);
                $done++;
                CLI::write('  reviewed ' . $row['race_title'] . ' — ' . strtoupper($out['review']['verdict']), 'green');
                if ($sorts) {
                    $this->sort($trigger, $out['id'], $out['review']);
                }
            } catch (InvalidArgumentException $e) {
                $analyses->recordReviewFailure($row['id']); // e.g. no result in the feed any more: given up on after a few tries
                CLI::write('  skipped ' . $row['race_title'] . ': ' . $e->getMessage(), 'yellow');
            } catch (Throwable $e) {
                $analyses->recordReviewFailure($row['id']);
                log_message('error', 'Auto review of {race} failed: {msg}', ['race' => $row['id'], 'msg' => $e->getMessage()]);
                CLI::write('  failed ' . $row['race_title'] . ': ' . $e->getMessage(), 'red');
            }
        }
        CLI::write("Reviews written: {$done}.");

        if (! $sorts) {
            CLI::write('The review trigger is off or has no decision model: guidelines are not updated automatically.', 'yellow');

            return null;
        }

        // 3. Older reviews since the current guidelines that were never sorted (e.g. written before the trigger existed)
        $backfilled = 0;
        foreach ($analyses->reviewed(1000, $trigger->since()) as $row) {
            $review = json_decode((string) $row['review'], true) ?: [];
            if ($backfilled < self::BACKFILL && ! array_key_exists('themes', $review)) {
                $backfilled += $this->sort($trigger, $row['id'], $review) ? 1 : 0;
            }
        }
        if ($backfilled) {
            CLI::write("Sorted the recommendations of {$backfilled} older reviews.");
        }

        // 4. Guidelines
        $recurring = $trigger->recurring();
        if ($recurring === [] || CLI::getOption('no-insights') !== null) {
            CLI::write($recurring === [] ? 'Nothing recurs often enough: guidelines left as they are.' : 'Guideline update skipped (--no-insights).');

            return null;
        }

        return $this->updateGuidelines($analyses, $recurring);
    }

    private function sort(ReviewTriggerService $trigger, string $id, array $review): bool
    {
        try {
            $trigger->classifyAndSave($id, $review);

            return true;
        } catch (Throwable $e) {
            log_message('error', 'Review trigger: sorting review {id} failed: {msg}', ['id' => $id, 'msg' => $e->getMessage()]);
            CLI::write('  could not sort the recommendations: ' . $e->getMessage(), 'red');

            return false;
        }
    }

    /** @return int|null the recurring total when the update failed or changed nothing (the trigger then waits for more reviews), else null */
    private function updateGuidelines(RaceAnalysisModel $analyses, array $recurring): ?int
    {
        $audit = new AuditLogModel();
        $focus = implode(', ', array_map(static fn ($t, $n) => "{$t} ({$n})", array_keys($recurring), $recurring));

        try {
            // Same reviews the admin page offers by default: market-baseline analyses, from when that began
            $saved = (new ReviewInsightsService())->generate(null, $analyses->firstMarketAnalysis(), true, $recurring);
        } catch (Throwable $e) {
            log_message('error', 'Automatic guideline update failed: {msg}', ['msg' => $e->getMessage()]);
            $audit->record('ai_insights', false, "Review trigger ({$focus}): guideline update failed: " . $e->getMessage());
            CLI::write('Guideline update failed: ' . $e->getMessage(), 'red');

            return array_sum($recurring);
        }

        if ($saved['unchanged'] ?? false) {
            $message = "Review trigger ({$focus}): guidelines checked against {$saved['review_count']} reviews, no update needed · {$saved['model']}, {$saved['tokens']} tokens"
                . ($saved['cost'] !== null ? ', $' . $saved['cost'] : '') . '.';
            $audit->record('ai_insights', true, $message);
            CLI::write($message, 'green');

            return array_sum($recurring); // no new version to count from: wait for more reviews before running again
        }

        $message = "Review trigger ({$focus}): guidelines updated from {$saved['review_count']} reviews (" . GuidelineUpdater::describe($saved['reportData']['changes'] ?? []) . '): ' . count($saved['list'])
            . " guidelines · {$saved['model']}, {$saved['tokens']} tokens" . ($saved['cost'] !== null ? ', $' . $saved['cost'] : '') . '.';
        $audit->record('ai_insights', true, $message);
        CLI::write($message, 'green');

        return null;
    }
}
