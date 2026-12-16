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
        $userId = (string) session()->get('user_id');
        $model  = new RaceAnalysisModel();
        $models = $model->modelsFor($userId);
        $get    = fn (string $k) => trim((string) $this->request->getGet($k));
        $date   = static fn (string $v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) ? $v : '';

        $filters = [
            'from'       => $date($get('from')),
            'to'         => $date($get('to')),
            'source'     => $get('source') === 'ladbrokes' ? 'ladbrokes' : '',
            'discipline' => isset(AnalysisStats::DISCIPLINES[$get('discipline')]) ? $get('discipline') : '',
            'model'      => in_array($get('model'), $models, true) ? $get('model') : '',
        ];

        $stats = (new AnalysisStats())->build($model->settledFor($userId, $filters));

        return view('analysis_report_index', [
            'filters' => $filters,
            'models'  => $models,
            'stats'   => $stats,
            'pending' => $model->countPendingFor($userId),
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

    private function reply(int $status, array $body)
    {
        return $this->response
            ->setStatusCode($status)
            ->setHeader('Cache-Control', 'no-store')
            ->setJSON($body + ['csrf_token' => csrf_hash()]);
    }
}
