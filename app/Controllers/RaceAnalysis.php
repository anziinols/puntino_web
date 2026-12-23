<?php

namespace App\Controllers;

use App\Libraries\HitRule;
use App\Libraries\OwnViewService;
use App\Libraries\RacingFeeds;
use App\Libraries\RaceAnalysisService;
use App\Libraries\RaceReviewService;
use App\Libraries\ReviewTriggerService;
use App\Models\AuditLogModel;
use App\Models\RaceAnalysisModel;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * POST racing/ai-analysis  (JSON: source, race, date, force)
 * AI analysis and tips for one form-guide race. Signed-in users; CSRF via X-CSRF-TOKEN header.
 */
class RaceAnalysis extends BaseController
{
    public function create()
    {
        if ($this->throttled('ai-analysis', 5)) {
            return $this->reply(429, ['error' => 'Too many analyses in a minute. Wait a moment and try again.']);
        }

        // The model can take a while: release the session lock so the rest of the page keeps working
        session()->close();

        $in     = $this->request->getJSON(true) ?? [];
        $source = (string) ($in['source'] ?? '');
        $race   = (string) ($in['race'] ?? '');
        $audit  = new AuditLogModel();

        try {
            $result = (new RaceAnalysisService())->analyse($source, $race, (string) ($in['date'] ?? ''), ! empty($in['force']));
        } catch (InvalidArgumentException $e) {
            return $this->reply(422, ['error' => $e->getMessage()]);
        } catch (Throwable $e) {
            $message = $e instanceof RuntimeException ? $e->getMessage() : 'The analysis failed. Details are in the application log.';
            log_message('error', 'AI race analysis failed: {msg}', ['msg' => $e->getMessage()]);
            $audit->record('ai_analysis', false, "Race analysis failed ({$source} {$race}): {$message}", $race);

            return $this->reply(502, ['error' => $message]);
        }

        if (! $result['cached']) {
            $audit->record('ai_analysis', true, "Race analysis: {$result['race']} · {$result['model']}, {$result['tokens']} tokens"
                . ($result['cost'] !== null ? ', $' . $result['cost'] : '') . '.', $race);
        }

        $saved = (new RaceAnalysisModel())->findFor((string) session()->get('user_id'), $source, $race);
        $result['saved'] = $saved !== null && strtotime($saved['generated_at']) === strtotime($result['generatedAt']);

        return $this->reply(200, $result);
    }

    /**
     * GET racing/ai-analysis/saved?source=&race=
     * The signed-in user's saved analysis for a race, whatever the race status, in the shape create()
     * returns, or null. Runners scratched since it was made are recorded in it first (analysis.scratchings); the
     * form guide asks again every minute to warn about new ones.
     */
    public function show()
    {
        $source = (string) $this->request->getGet('source');
        $race   = (string) $this->request->getGet('race');

        if (! $source === 'ladbrokes' || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $race)) {
            return $this->reply(422, ['error' => 'Unknown race.']);
        }

        $userId = (string) session()->get('user_id');
        session()->close(); // the feed may be slow: keep the rest of the page responsive

        $model    = new RaceAnalysisModel();
        $row      = $model->findFor($userId, $source, $race);
        $analysis = $row === null ? null : json_decode($row['analysis'], true);

        if ($row !== null) {
            try {
                $live     = (new RacingFeeds())->ladbrokesRace($race)['race'];
                $analysis = $live['runners'] !== [] ? $model->recordFieldChanges($row, $live) : $analysis;
            } catch (Throwable $e) { // the saved analysis is still shown, just not checked for scratchings
                log_message('warning', 'Scratchings not checked for {race}: {msg}', ['race' => $race, 'msg' => $e->getMessage()]);
            }
        }

        return $this->reply(200, ['saved' => $row === null ? null : [
            'analysis'    => $analysis,
            'model'       => $row['model'],
            'race'        => (string) $row['race_title'],
            'generatedAt' => date('c', strtotime($row['generated_at'])),
            'savedAt'     => date('c', strtotime($row['updated_at'] ?? $row['created_at'])),
            'cached'      => false,
            'saved'       => true,
            'review'      => $row['reviewed_at'] === null ? null : [
                // reviews written before the picks-in-the-top-N rule are shown re-scored by it
                'review'     => \App\Libraries\HitRule::rescore(json_decode((string) $row['review'], true) ?: [], json_decode($row['analysis'], true) ?: [],
                    json_decode((string) $row['outcome'], true) ?: null),
                'model'      => (string) $row['review_model'],
                'reviewedAt' => date('c', strtotime($row['reviewed_at'])),
            ],
        ]]);
    }

    /**
     * POST racing/ai-analysis/review  (JSON: source, race)
     * AI review of the user's saved analysis against the race result; saved on the analysis row.
     */
    public function review()
    {
        if ($this->throttled('ai-review', 5)) {
            return $this->reply(429, ['error' => 'Too many reviews in a minute. Wait a moment and try again.']);
        }

        $userId = (string) session()->get('user_id');
        session()->close(); // the model can take a while: keep the rest of the page responsive

        $in     = $this->request->getJSON(true) ?? [];
        $source = (string) ($in['source'] ?? '');
        $race   = (string) ($in['race'] ?? '');
        $audit  = new AuditLogModel();

        try {
            $result = (new RaceReviewService())->review($userId, $source, $race);
        } catch (InvalidArgumentException $e) {
            return $this->reply(422, ['error' => $e->getMessage()]);
        } catch (Throwable $e) {
            $message = $e instanceof RuntimeException ? $e->getMessage() : 'The review failed. Details are in the application log.';
            log_message('error', 'AI race review failed: {msg}', ['msg' => $e->getMessage()]);
            $audit->record('ai_review', false, "Analysis review failed ({$source} {$race}): {$message}", $race);

            return $this->reply(502, ['error' => $message]);
        }

        $audit->record('ai_review', true, "Analysis review: {$result['race']} · " . strtoupper($result['review']['verdict'])
            . " · {$result['model']}, {$result['tokens']} tokens" . ($result['cost'] !== null ? ', $' . $result['cost'] : '') . '.', $race);

        // Decision model: sort the recommendations; if the same kind keeps recurring, start the background learning run
        $trigger = (new ReviewTriggerService())->afterReview($result['id'], $result['review']);
        if ($trigger !== null) {
            $result['review']['themes'] = $trigger['themes'];
            if ($trigger['started']) {
                $audit->record('ai_insights', true, 'Review trigger: ' . $trigger['message'], $race);
            }
        }

        return $this->reply(200, ['review' => [
            'review'     => $result['review'],
            'model'      => $result['model'],
            'reviewedAt' => $result['reviewedAt'],
            'learning'   => $trigger['message'] ?? '',
        ]]);
    }

    /**
     * GET racing/ai-analysis/saved-ids?source=&date=
     * Ids of the races the signed-in user has saved an analysis for around that date, so the
     * dashboard can mark them, with the hit / miss score of those that have run.
     */
    public function savedIds()
    {
        $source = (string) $this->request->getGet('source');
        $date   = (string) $this->request->getGet('date');

        if (! $source === 'ladbrokes') {
            return $this->reply(422, ['error' => 'Unknown source.']);
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) {
            $date = date('Y-m-d');
        }

        $races = (new RaceAnalysisModel())->savedRaces((string) session()->get('user_id'), $source, $date);

        // The AI's own view (a test, picks made without the odds) of the same races: never in the way of the tips
        try {
            $own = (new OwnViewService())->scores(array_map('strval', array_keys($races)));
        } catch (Throwable $e) {
            log_message('error', 'Own view scores could not be read: {msg}', ['msg' => $e->getMessage()]);
            $own = [];
        }

        // Did the picks hit, which of them won (0 = none), and the exotic bets they would have won
        $score = static fn (array $s) => ['hit' => $s['hit'], 'pick' => $s['winnerPick'], 'detail' => HitRule::describe($s), 'bets' => HitRule::bets($s['exotics'])];

        return $this->reply(200, [
            'ids'      => array_map('strval', array_keys($races)),
            'reviewed' => array_map('strval', array_keys(array_filter($races, static fn ($r) => $r['reviewed']))), // races whose analysis has a post-race review
            'settled'  => array_map('strval', array_keys(array_filter($races, static fn ($r) => $r['settled']))),  // races whose result is stored
            // race id => score of the analysis / of the AI's own view (null = made, no result yet)
            'scores'   => (object) array_map(static fn ($r) => $score($r['score']), array_filter($races, static fn ($r) => $r['score'] !== null)),
            'own'      => (object) array_map(static fn ($s) => $s === null ? null : $score($s), $own),
        ]);
    }

    /**
     * POST racing/ai-analysis/save  (JSON: source, race, date)
     * Keeps the analysis currently shown for the race in race_analyses, replacing an earlier save.
     * The analysis is read from the server-side cache, never from the request body.
     */
    public function save()
    {
        $in     = $this->request->getJSON(true) ?? [];
        $source = (string) ($in['source'] ?? '');
        $race   = (string) ($in['race'] ?? '');
        $date   = (string) ($in['date'] ?? '');

        if (! $source === 'ladbrokes' || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $race)) {
            return $this->reply(422, ['error' => 'Unknown race.']);
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = date('Y-m-d'); // same default RaceAnalysisService::analyse() applies
        }

        $result = (new RaceAnalysisService())->cachedResult($source, $race, $date);
        if ($result === null) {
            return $this->reply(409, ['error' => 'This analysis is no longer available to save. Run it again, then save.']);
        }

        try {
            (new RaceAnalysisModel())->saveFor((string) session()->get('user_id'), $source, $race, $date, $result);
        } catch (Throwable $e) {
            log_message('error', 'Saving AI race analysis failed: {msg}', ['msg' => $e->getMessage()]);

            return $this->reply(500, ['error' => 'The analysis could not be saved. Details are in the application log.']);
        }

        return $this->reply(200, ['message' => 'Analysis saved.', 'saved' => true]);
    }

    private function reply(int $status, array $body)
    {
        return $this->response
            ->setStatusCode($status)
            ->setHeader('Cache-Control', 'no-store')
            ->setJSON($body + ['csrf_token' => csrf_hash()]);
    }
}
