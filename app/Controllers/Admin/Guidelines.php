<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Libraries\AiFeatureService;
use App\Libraries\GuidelineUpdater;
use App\Libraries\ReviewAnalysisService;
use App\Libraries\ReviewInsightsService;
use App\Libraries\ReviewTriggerService;
use App\Models\AiGuidelineModel;
use App\Models\AuditLogModel;
use App\Models\RaceAnalysisModel;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Racing → Guidelines (admins): the guidelines learnt from post-race reviews, their updates, record and settings
 * (ReviewInsightsService), and the separate review analysis that suggests system fixes (ReviewAnalysisService). The
 * guidelines' prompt, switch and context files are saved through the AI feature routes
 * (Ai::saveFeature() and the files routes), which come back here.
 */
class Guidelines extends BaseController
{
    private AuditLogModel $audit;

    public function __construct()
    {
        $this->audit = new AuditLogModel();
    }

    public function index()
    {
        $key      = ReviewInsightsService::FEATURE;
        $features = new AiFeatureService();
        $insights = new ReviewInsightsService();
        $analyses = new RaceAnalysisModel();

        return view('admin_guidelines_index', [
            'key'         => $key,
            'settings'    => $features->settings($key),
            'files'       => $features->files($key),
            'model'       => service('aiSettings')->modelFor($key),
            'config'      => config('Ai'),
            'guidelines'  => $insights->current(),
            'history'     => (new AiGuidelineModel())->history(10),
            // The newest review analysis (its own AI feature) and its model
            'report'      => (new ReviewAnalysisService())->current(),
            'reportModel' => service('aiSettings')->modelFor(ReviewAnalysisService::FEATURE),
            'reviewCount' => $analyses->countReviewed(),
            // Accuracy per guideline version, track records and error tag counts, over every review
            'live'        => $insights->liveReport(),
            // The review trigger (decision model): recurring recommendation categories since the current guidelines
            'trigger'     => (new ReviewTriggerService())->status(),
            // AI draft of the guidelines or prompt, made from the additional context: ['target', 'text', 'summary']
            'draft'       => session()->getFlashdata('ai_draft'),
            // The "from" time offered first: when analyses started using the market baseline
            'defaultFrom' => $analyses->firstMarketAnalysis(),
        ]);
    }

    /**
     * The "from" time of the reviews to analyse, as UTC Y-m-d H:i:s, or null for all reviews.
     * The page sends the admin's local date and time converted to UTC ISO (from_utc) by the browser.
     */
    private function reviewsFrom(): ?string
    {
        $raw = trim((string) $this->request->getPost('from_utc'));
        if ($raw === '') {
            return null;
        }

        $ts = strtotime($raw);
        if ($ts === false || $ts > time()) {
            throw new InvalidArgumentException('Choose a start date and time in the past.');
        }

        return gmdate('Y-m-d H:i:s', $ts);
    }

    /** POST admin/guidelines/generate — the AI reads the chosen reviews and proposes changes to the guidelines. */
    public function generate()
    {
        if ($this->throttled('ai-insights', 3)) {
            return $this->back('error', 'Too many attempts. Wait a minute and try again.');
        }

        try {
            $saved = (new ReviewInsightsService())->generate((string) session()->get('user_id'), $this->reviewsFrom(),
                (bool) $this->request->getPost('market_only'));
        } catch (InvalidArgumentException $e) {
            return $this->back('error', $e->getMessage());
        } catch (Throwable $e) {
            $message = $e instanceof RuntimeException ? $e->getMessage() : 'The guidelines could not be updated. Details are in the application log.';
            log_message('error', 'AI review insights failed: {msg}', ['msg' => $e->getMessage()]);
            $this->audit->record('ai_insights', false, 'Guideline update failed: ' . $message);

            return $this->back('error', $message);
        }

        if ($saved['unchanged'] ?? false) {
            $this->audit->record('ai_insights', true, "Guidelines checked against {$saved['review_count']} reviews: no update needed"
                . " · {$saved['model']}, {$saved['tokens']} tokens" . ($saved['cost'] !== null ? ', $' . $saved['cost'] : '') . '.');

            return $this->back('success', "No update needed: the {$saved['review_count']} reviews gave no reason to change the guidelines. All "
                . count($saved['list']) . ' stay as they are.');
        }

        $range = $saved['reportData']['range'] ?? [];
        $this->audit->record('ai_insights', true, 'Guidelines updated from ' . $saved['review_count'] . ' reviews'
            . (! empty($range['from']) ? " written since {$range['from']} UTC" : '') . (! empty($range['market_only']) ? ' (market-baseline analyses only)' : '')
            . ' (' . GuidelineUpdater::describe($saved['reportData']['changes'] ?? []) . '): ' . count($saved['list'])
            . " guidelines · {$saved['model']}, {$saved['tokens']} tokens" . ($saved['cost'] !== null ? ', $' . $saved['cost'] : '') . '.');

        return $this->back('success', 'Guidelines updated from ' . $saved['review_count'] . ' reviews: '
            . GuidelineUpdater::describe($saved['reportData']['changes'] ?? []) . '. ' . count($saved['list']) . ' in use.');
    }

    /**
     * The review analysis, step by step (JSON, public/js/guidelines.js), so every review can be read however many there are:
     * POST admin/guidelines/analyse         which reviews: {run, reviews, batches}
     * POST admin/guidelines/analyse/batch   the AI reads part "index" of the run
     * POST admin/guidelines/analyse/finish  the report over all parts: {redirect}. Changes no guidelines.
     */
    public function analyse()
    {
        if ($this->throttled('ai-insights', 3)) {
            return $this->json(429, ['error' => 'Too many attempts. Wait a minute and try again.']);
        }

        return $this->step(fn (ReviewAnalysisService $service, string $user) => $service->start($user, $this->reviewsFrom(), (bool) $this->request->getPost('market_only')));
    }

    public function analyseBatch()
    {
        if ($this->throttled('ai-insights-batch', 60)) {
            return $this->json(429, ['error' => 'Too many attempts. Wait a minute and try again.']);
        }

        $run   = (string) $this->request->getPost('run');
        $index = (int) $this->request->getPost('index');

        return $this->step(static function (ReviewAnalysisService $service, string $user) use ($run, $index) {
            session()->close(); // parts are read side by side: do not hold the session lock
            $service->batch($user, $run, $index);

            return ['done' => $index];
        });
    }

    public function analyseFinish()
    {
        if ($this->throttled('ai-insights-batch', 60)) {
            return $this->json(429, ['error' => 'Too many attempts. Wait a minute and try again.']);
        }

        return $this->step(function (ReviewAnalysisService $service, string $user) {
            $saved = $service->finish($user, (string) $this->request->getPost('run'));
            $n     = count($saved['reportData']['improvements'] ?? []);
            $this->audit->record('ai_insights', true, "Review analysis made from {$saved['review_count']} reviews: {$n} suggested improvements"
                . " · {$saved['model']}, {$saved['tokens']} tokens" . ($saved['cost'] !== null ? ', $' . $saved['cost'] : '') . '.');
            session()->setFlashdata('success', "Analysed {$saved['review_count']} reviews: "
                . ($n === 0 ? 'no system improvements suggested.' : "{$n} suggested system improvement" . ($n === 1 ? '' : 's') . '.') . ' The guidelines were not changed.');

            return ['redirect' => site_url('admin/guidelines')];
        });
    }

    /** Runs one step of the review analysis and answers with its result or the reason it failed. */
    private function step(callable $do)
    {
        try {
            return $this->json(200, $do(new ReviewAnalysisService(), (string) session()->get('user_id')));
        } catch (InvalidArgumentException $e) {
            return $this->json(422, ['error' => $e->getMessage()]);
        } catch (Throwable $e) {
            $message = $e instanceof RuntimeException && ! $e instanceof \CodeIgniter\Database\Exceptions\DatabaseException
                ? $e->getMessage() : 'The reviews could not be analysed. Details are in the application log.';
            log_message('error', 'AI review analysis failed: {msg}', ['msg' => $e->getMessage()]);
            $this->audit->record('ai_insights', false, 'Review analysis failed: ' . $message);

            return $this->json(502, ['error' => $message]);
        }
    }

    private function json(int $status, array $body)
    {
        return $this->response->setStatusCode($status)->setHeader('Cache-Control', 'no-store')->setJSON($body);
    }

    /** POST admin/guidelines — saves a hand-edited guideline list as a new version. */
    public function save()
    {
        $text = (string) $this->request->getPost('guidelines');

        if (mb_strlen($text) > 20000) {
            return $this->back('error', 'The guidelines are too long (20,000 characters at most).');
        }

        try {
            $saved = (new ReviewInsightsService())->saveManual($text, (string) session()->get('user_id'),
                $this->request->getPost('from_draft') ? 'Updated from the additional context (AI draft, checked by hand).' : null);
        } catch (Throwable $e) {
            log_message('error', 'Saving AI guidelines failed: {msg}', ['msg' => $e->getMessage()]);

            return $this->back('error', 'The guidelines could not be saved. Details are in the application log.');
        }

        $this->audit->record('ai_insights', true, 'Guidelines edited by hand: ' . count($saved['list']) . ' guidelines.');

        return $this->back('success', 'Guidelines saved.');
    }

    /**
     * POST admin/guidelines/context — saves the additional context. With next_step "guidelines" or "prompt" the AI
     * then drafts that update; the draft fills the edit box on the page and is only used once the admin saves it.
     */
    public function saveContext()
    {
        $key    = ReviewInsightsService::FEATURE;
        $target = (string) $this->request->getPost('next_step');

        try {
            (new AiFeatureService())->saveContext($key, (string) $this->request->getPost('context'));
        } catch (InvalidArgumentException $e) {
            return $this->back('error', $e->getMessage())->withInput();
        } catch (RuntimeException $e) {
            return $this->back('error', 'The context could not be saved. Check that writable/ is writable.')->withInput();
        }

        $this->audit->record('ai_feature', true, 'Guidelines: additional context saved.', $key);

        if (! in_array($target, ['guidelines', 'prompt'], true)) {
            return $this->back('success', 'Additional context saved.');
        }

        if ($this->throttled('ai-insights', 3)) {
            return $this->back('error', 'Context saved, but no draft was made: too many attempts. Wait a minute and try again.');
        }

        try {
            $service = new ReviewInsightsService();
            $draft   = $target === 'prompt' ? $service->draftPrompt() : $service->draftGuidelines();
        } catch (InvalidArgumentException $e) {
            return $this->back('error', $e->getMessage());
        } catch (Throwable $e) {
            $message = $e instanceof RuntimeException ? $e->getMessage() : 'Details are in the application log.';
            log_message('error', 'AI {target} draft failed: {msg}', ['target' => $target, 'msg' => $e->getMessage()]);
            $this->audit->record('ai_insights', false, "Drafting the {$target} from the additional context failed: {$message}");

            return $this->back('error', 'Context saved, but no draft was made. ' . $message);
        }

        $this->audit->record('ai_insights', true, "AI draft of the {$target} made from the additional context (not saved yet).");

        return $this->back('success', "Draft {$target} ready. Check it below and save it to use it.")
            ->with('ai_draft', ['target' => $target] + $draft);
    }

    private function back(string $type, string $message)
    {
        return redirect()->to('admin/guidelines')->with($type, $message);
    }
}
