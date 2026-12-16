<?php

namespace App\Controllers;

use App\Libraries\AnalysisChatService;
use App\Libraries\AnalysisStats;
use App\Libraries\RaceOutcomeService;
use App\Models\AuditLogModel;
use App\Models\RaceAnalysisModel;
use InvalidArgumentException;
use Throwable;

/**
 * Analysis: how the user's saved AI analyses performed once the races had run.
 * An analysis is a hit when at least half of its picks finish within as many places as there are picks (HitRule).
 * GET analysis            the report (filters in the query string)
 * POST analysis/settle    check pending races for results, a few at a time (JSON)
 * POST analysis/chat      ask the AI about the report for the same filters (JSON: question, history, filters, race = optional saved analysis id)
 * GET analysis/chat/races  the user's saved analyses for the chat's race picker (?q= searches race and meeting)
 */
class Analysis extends BaseController
{
    public function index()
    {
        $userId  = (string) session()->get('user_id');
        $model   = new RaceAnalysisModel();
        $models  = $model->modelsFor($userId);
        $filters = $this->filters(fn (string $k) => $this->request->getGet($k), $models);

        return view('analysis_report_index', [
            'filters'  => $filters,
            'models'   => $models,
            'stats'    => (new AnalysisStats())->build($model->settledFor($userId, $filters)),
            'pending'  => $model->countPendingFor($userId),
            'chatOff'  => AnalysisChatService::unavailableReason(),
        ]);
    }

    public function settle()
    {
        if ($this->throttled('analysis-settle', 30)) {
            return $this->reply(429, ['error' => 'Checking too often. Wait a moment and try again.']);
        }

        $userId = (string) session()->get('user_id');
        session()->close(); // the feeds can be slow: do not hold the session lock

        return $this->reply(200, (new RaceOutcomeService())->settlePending($userId));
    }

    public function chat()
    {
        if ($this->throttled('analysis-chat', 10)) {
            return $this->reply(429, ['error' => 'Too many questions at once. Wait a moment and try again.']);
        }

        $userId = (string) session()->get('user_id');
        session()->close(); // the model can be slow: do not hold the session lock

        $body    = (array) ($this->request->getJSON(true) ?? []);
        $model   = new RaceAnalysisModel();
        $filters = $this->filters(static fn (string $k) => $body['filters'][$k] ?? '', $model->modelsFor($userId));
        $audit   = new AuditLogModel();

        $race = null;
        if (is_string($raceId = $body['race'] ?? null) && $raceId !== '') {
            $race = preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/i', $raceId) ? $model->chatRace($userId, strtoupper($raceId)) : null;
            if ($race === null) {
                return $this->reply(422, ['error' => 'That tagged race was not found among your saved analyses. Remove the tag and try again.']);
            }
        }

        try {
            $stats  = (new AnalysisStats())->build($model->settledFor($userId, $filters));
            $result = (new AnalysisChatService())->ask($stats, $filters, (array) ($body['history'] ?? []), (string) ($body['question'] ?? ''), $race);
        } catch (InvalidArgumentException $e) {
            return $this->reply(422, ['error' => $e->getMessage()]);
        } catch (Throwable $e) {
            log_message('error', 'Analysis chat failed: {msg}', ['msg' => $e->getMessage()]);
            $audit->record('ai_chat', false, 'Analysis chat failed: ' . mb_substr($e->getMessage(), 0, 300));

            return $this->reply(502, ['error' => 'The AI could not answer: ' . mb_substr($e->getMessage(), 0, 300)]);
        }

        $audit->record('ai_chat', true, "Analysis chat · {$result['model']}, {$result['tokens']} tokens"
            . ($result['cost'] !== null ? ', $' . $result['cost'] : '') . '.');

        return $this->reply(200, ['answer' => $result['answer'], 'model' => $result['model']]);
    }

    public function chatRaces()
    {
        $userId = (string) session()->get('user_id');
        session()->close();

        $search = mb_substr(trim((string) $this->request->getGet('q')), 0, 60);
        $rows   = (new RaceAnalysisModel())->chatRaces($userId, $search);

        return $this->reply(200, ['races' => array_map(static fn (array $r) => [
            'id'       => $r['id'],
            'label'    => AnalysisChatService::raceLabel($r),
            'type'     => AnalysisStats::DISCIPLINES[$r['discipline']] ?? '',
            'model'    => $r['model'],
            'status'   => $r['reviewed_at'] ? 'reviewed' : ($r['settled_at'] ? 'result in' : 'no result yet'),
        ], $rows)]);
    }

    /** The report filters, read with $get and checked; anything unknown is dropped. */
    private function filters(callable $get, array $models): array
    {
        $val  = static fn (string $k) => is_scalar($v = $get($k)) ? trim((string) $v) : '';
        $date = static fn (string $v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) ? $v : '';

        return [
            'from'       => $date($val('from')),
            'to'         => $date($val('to')),
            'source'     => $val('source') === 'ladbrokes' ? 'ladbrokes' : '',
            'discipline' => isset(AnalysisStats::DISCIPLINES[$val('discipline')]) ? $val('discipline') : '',
            'model'      => in_array($val('model'), $models, true) ? $val('model') : '',
        ];
    }

    private function reply(int $status, array $body)
    {
        return $this->response
            ->setStatusCode($status)
            ->setHeader('Cache-Control', 'no-store')
            ->setJSON($body + ['csrf_token' => csrf_hash()]);
    }
}
