<?php

namespace App\Controllers;

use App\Libraries\HitRule;
use App\Libraries\RacingFeeds;
use App\Libraries\RaceAnalysisService;
use App\Libraries\RaceMergerService;
use App\Libraries\RaceReviewService;
use App\Libraries\ReviewTriggerService;
use App\Models\AuditLogModel;
use App\Models\RaceAnalysisModel;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * POST racing/ai-analysis  (JSON: source, race, date, force, without_odds)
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
            $result = (new RaceAnalysisService())->analyse($source, $race, (string) ($in['date'] ?? ''), ! empty($in['force']), ! empty($in['without_odds']));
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
                . ($result['cost'] !== null ? ', $' . $result['cost'] : '')
                . (! empty($result['analysis']['odds_withheld']) ? ', odds left out by choice' : '') . '.', $race);
        }

        $saved = (new RaceAnalysisModel())->findFor((string) session()->get('user_id'), $source, $race, RaceAnalysisModel::variantOf($result['analysis']));
        $result['saved'] = $saved !== null && strtotime($saved['generated_at']) === strtotime($result['generatedAt']);

        return $this->reply(200, $result);
    }

    /**
     * GET racing/ai-analysis/saved?source=&race=
     * The signed-in user's saved analyses of a race by variant (odds, no_odds, merger), whatever the race status, each in
     * the shape create() returns, or null when there are none. Runners scratched since it was made are recorded in it first (analysis.scratchings); the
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

        $model = new RaceAnalysisModel();
        $rows  = $model->allFor($userId, $source, $race);
        $live  = null;

        if ($rows !== []) {
            try {
                $live = (new RacingFeeds())->ladbrokesRace($race)['race'];
            } catch (Throwable $e) { // the saved analyses are still shown, just not checked for scratchings
                log_message('warning', 'Scratchings not checked for {race}: {msg}', ['race' => $race, 'msg' => $e->getMessage()]);
            }
        }

        $saved = array_map(static fn (array $row) => [
            'analysis'    => empty($live['runners']) ? json_decode($row['analysis'], true) : $model->recordFieldChanges($row, $live),
            'model'       => $row['model'],
            'race'        => (string) $row['race_title'],
            'generatedAt' => date('c', strtotime($row['generated_at'])),
            'savedAt'     => date('c', strtotime($row['updated_at'] ?? $row['created_at'])),
            'cached'      => false,
            'saved'       => true,
            'review'      => $row['reviewed_at'] === null ? null : [
                // reviews written before the picks-in-the-top-N rule are shown re-scored by it
                'review'     => HitRule::rescore(json_decode((string) $row['review'], true) ?: [], json_decode($row['analysis'], true) ?: [],
                    json_decode((string) $row['outcome'], true) ?: null),
                'model'      => (string) $row['review_model'],
                'reviewedAt' => date('c', strtotime($row['reviewed_at'])),
            ],
        ], $rows);

        return $this->reply(200, ['saved' => $saved === [] ? null : $saved]);
    }

    /**
     * POST racing/ai-analysis/merge  (JSON: source, race)
     * Merges the user's two saved analyses of a race, with and without odds, into a third (RaceMergerService), and saves it.
     */
    public function merge()
    {
        if ($this->throttled('ai-analysis', 5)) {
            return $this->reply(429, ['error' => 'Too many analyses in a minute. Wait a moment and try again.']);
        }

        $userId = (string) session()->get('user_id');
        session()->close(); // the model can take a while: keep the rest of the page responsive

        $in     = $this->request->getJSON(true) ?? [];
        $source = (string) ($in['source'] ?? '');
        $race   = (string) ($in['race'] ?? '');
        $audit  = new AuditLogModel();

        if ($source !== 'ladbrokes' || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $race)) {
            return $this->reply(422, ['error' => 'Unknown race.']);
        }

        try {
            $result = (new RaceMergerService())->merge($userId, $source, $race);
        } catch (InvalidArgumentException $e) {
            return $this->reply(422, ['error' => $e->getMessage()]);
        } catch (Throwable $e) {
            $message = $e instanceof RuntimeException ? $e->getMessage() : 'The merger failed. Details are in the application log.';
            log_message('error', 'AI race merger failed: {msg}', ['msg' => $e->getMessage()]);
            $audit->record('ai_analysis', false, "Merger failed ({$source} {$race}): {$message}", $race);

            return $this->reply(502, ['error' => $message]);
        }

        $audit->record('ai_analysis', true, "Merger of both analyses: {$result['race']} · {$result['model']}, {$result['tokens']} tokens"
            . ($result['cost'] !== null ? ', $' . $result['cost'] : '') . '.', $race);

        return $this->reply(200, ['saved' => true]);
    }

    /**
     * POST racing/ai-analysis/review  (JSON: source, race, variant)
     * AI review of one of the user's saved analyses against the race result; saved on the analysis row.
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
        $variant = isset(RaceAnalysisModel::VARIANTS[$in['variant'] ?? '']) ? $in['variant'] : 'odds';
        $audit   = new AuditLogModel();

        try {
            $result = (new RaceReviewService())->review($userId, $source, $race, $variant);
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
        // Not for a merger: the guidelines are learnt from the analyses it was made of (RaceAnalysisModel::reviewed)
        $trigger = $variant === 'merger' ? null : (new ReviewTriggerService())->afterReview($result['id'], $result['review']);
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

        return $this->reply(200, [
            'ids'      => array_map('strval', array_keys($races)),
            'reviewed' => array_map('strval', array_keys(array_filter($races, static fn ($r) => $r['reviewed']))), // races whose analysis has a post-race review
            'settled'  => array_map('strval', array_keys(array_filter($races, static fn ($r) => $r['settled']))),  // races whose result is stored
            'no_odds'  => array_map('strval', array_keys(array_filter($races, static fn ($r) => $r['noOdds']))),   // races analysed only without odds
            // race id => did the analysis hit (the one with odds when there are more), which of its picks won (0 = none), and the exotic bets the picks would have won
            'scores'   => (object) array_map(
                static fn ($r) => ['hit' => $r['score']['hit'], 'pick' => $r['score']['winnerPick'], 'missed' => $r['score']['missed'],
                    'label' => HitRule::label($r['score']['hit'], $r['score']['missed']),
                    'detail' => HitRule::describe($r['score']) . '. ' . HitRule::describeMissed($r['score']['missed']),
                    'bets' => HitRule::bets($r['score']['exotics'])],
                array_filter($races, static fn ($r) => $r['score'] !== null),
            ),
            // The same for each analysis of a race that has more than one: race id => [kind, hit, label]
            'compare'  => (object) array_map(
                static fn ($r) => array_map(static fn ($k, $s) => ['kind' => RaceAnalysisModel::VARIANTS[$k], 'hit' => $s['hit'], 'label' => HitRule::label($s['hit'], $s['missed'])],
                    array_keys(array_filter($r['scores'])), array_filter($r['scores'])),
                array_filter($races, static fn ($r) => count(array_filter($r['scores'])) > 1),
            ),
        ]);
    }

    /**
     * POST racing/ai-analysis/save  (JSON: source, race, date, without_odds)
     * Keeps the analysis currently shown for the race in race_analyses, replacing an earlier save of the same variant.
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

        $result = (new RaceAnalysisService())->cachedResult($source, $race, $date, ! empty($in['without_odds']));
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
