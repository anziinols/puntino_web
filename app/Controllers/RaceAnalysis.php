<?php

namespace App\Controllers;

use App\Libraries\RaceAnalysisService;
use App\Models\AuditLogModel;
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

        return $this->reply(200, $result);
    }

    private function reply(int $status, array $body)
    {
        return $this->response
            ->setStatusCode($status)
            ->setHeader('Cache-Control', 'no-store')
            ->setJSON($body + ['csrf_token' => csrf_hash()]);
    }
}
