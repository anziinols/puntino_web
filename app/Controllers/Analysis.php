<?php

namespace App\Controllers;

use App\Libraries\AnalysisStats;
use App\Libraries\RaceOutcomeService;
use App\Models\RaceAnalysisModel;

/**
 * Analysis: how the user's saved AI analyses performed once the races had run.
 * An analysis is a hit when at least half of its picks finish within as many places as there are picks (HitRule).
 * GET analysis            the report (filters in the query string)
 * POST analysis/settle    check pending races for results, a few at a time (JSON)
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
