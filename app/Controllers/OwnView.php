<?php

namespace App\Controllers;

use App\Libraries\AnalysisStats;
use App\Libraries\OwnViewService;
use App\Models\AuditLogModel;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * "AI's own view" test (OwnViewService): picks the AI makes without seeing the odds.
 * GET own-view?type=        the comparison with the current tips and the market
 * GET racing/own-view?race= the race's saved view (JSON), for the form guide
 * POST racing/own-view      (JSON: race) the race's view, made now when there is none yet
 */
class OwnView extends BaseController
{
    public function index()
    {
        $type    = (string) $this->request->getGet('type');
        $type    = isset(AnalysisStats::DISCIPLINES[$type]) ? $type : '';
        $service = new OwnViewService();
        $report  = $error = null;

        try {
            $service->collectResults();
            $report = $service->report((string) session()->get('user_id'), $type);
        } catch (Throwable $e) {
            log_message('error', 'Own view page failed: {msg}', ['msg' => $e->getMessage()]);
            $error = 'The own views could not be read. If this feature was just installed, an admin needs to run the database migrations.';
        }

        return view('own_view_index', [
            'type'    => $type,
            'report'  => $report,
            'error'   => $error,
            'reason'  => $service->unavailableReason(),
            'isAdmin' => session()->get('role') === 'admin',
        ]);
    }

    public function show()
    {
        $race = (string) $this->request->getGet('race');
        if (! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $race)) {
            return $this->reply(422, ['error' => 'Unknown race.']);
        }
        session()->close();

        $service = new OwnViewService();
        try {
            return $this->reply(200, ['view' => $service->saved($race), 'available' => $service->unavailableReason() === null]);
        } catch (Throwable $e) {
            log_message('error', 'Own view could not be read: {msg}', ['msg' => $e->getMessage()]);

            return $this->reply(200, ['view' => null, 'available' => false]);
        }
    }

    public function create()
    {
        if ($this->throttled('own-view', 5)) {
            return $this->reply(429, ['error' => 'Too many requests in a minute. Wait a moment and try again.']);
        }

        $userId = (string) session()->get('user_id');
        session()->close(); // the model can take a while: keep the rest of the page responsive

        $race  = ($this->request->getJSON(true) ?? [])['race'] ?? '';
        $race  = is_string($race) ? $race : '';
        $audit = new AuditLogModel();

        try {
            $result = (new OwnViewService())->make($race, $userId);
        } catch (InvalidArgumentException $e) {
            return $this->reply(422, ['error' => $e->getMessage()]);
        } catch (Throwable $e) {
            $message = $e instanceof RuntimeException && ! $e instanceof \CodeIgniter\Database\Exceptions\DatabaseException
                ? $e->getMessage() : 'The own view failed. Details are in the application log.';
            log_message('error', 'AI own view failed: {msg}', ['msg' => $e->getMessage()]);
            $audit->record('ai_own_view', false, "AI own view failed: {$message}", $race);

            return $this->reply(502, ['error' => $message]);
        }

        if ($result['new']) {
            $audit->record('ai_own_view', true, "AI own view (no odds) made · {$result['view']['model']}, {$result['tokens']} tokens"
                . ($result['cost'] !== null ? ', $' . $result['cost'] : '') . '.', $race);
        }

        return $this->reply(200, ['view' => $result['view'], 'available' => true]);
    }

    private function reply(int $status, array $body)
    {
        return $this->response
            ->setStatusCode($status)
            ->setHeader('Cache-Control', 'no-store')
            ->setJSON($body + ['csrf_token' => csrf_hash()]);
    }
}
