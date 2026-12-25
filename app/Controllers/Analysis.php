<?php

namespace App\Controllers;

use App\Libraries\AnalysisStats;
use App\Libraries\BackgroundSpark;
use App\Libraries\PatternStats;
use App\Libraries\RaceOutcomeService;
use App\Models\AuditLogModel;
use App\Models\RaceAnalysisModel;

/**
 * Analysis: how the user's saved AI analyses performed once the races had run.
 * An analysis is a hit when the winner is its pick 1 or pick 2 (HitRule).
 * GET analysis            the report (filters in the query string)
 * POST analysis/settle    check pending races for results, a few at a time (JSON; optional races: only these race ids)
 * POST analysis/patterns  measure the past races for the pattern count, in the background (no AI cost)
 * POST analysis/delete    permanently delete the user's own saved analyses (JSON: ids)
 */
class Analysis extends BaseController
{
    public function index()
    {
        $userId  = (string) session()->get('user_id');
        $model   = new RaceAnalysisModel();
        $models  = $model->modelsFor($userId);
        $filters = $this->filters(fn (string $k) => $this->request->getGet($k), $models);

        $rows    = $model->settledFor($userId, $filters);
        $stats   = (new AnalysisStats())->build($rows);
        $compare = (new AnalysisStats())->compare($rows, $stats['recent']); // of all three, also when the page shows one

        if ($filters['variant'] !== '') {
            $stats = (new AnalysisStats())->build(array_values(array_filter($rows, static fn ($r) => $r['variant'] === $filters['variant'])));
        }

        return view('analysis_report_index', [
            'filters'  => $filters,
            'models'   => $models,
            'stats'    => $stats,
            'compare'  => $compare,
            'patterns' => PatternStats::build($rows),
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

        // With race ids (the dashboard's Results tab): only those races
        $races = ($this->request->getJSON(true) ?? [])['races'] ?? null;
        if (is_array($races)) {
            $races = array_slice(array_values(array_filter($races, static fn ($id) => is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id))), 0, self::MAX_SETTLE);

            return $this->reply(200, (new RaceOutcomeService())->settleRaces($userId, $races));
        }

        return $this->reply(200, (new RaceOutcomeService())->settlePending($userId));
    }

    /** Starts spark patterns:build, which reads the past races from the feed again (a few seconds each). */
    public function patterns()
    {
        if (cache('patterns_build_lock') || $this->throttled('analysis-patterns', 3)) {
            return redirect()->to(site_url('analysis') . '#patterns')->with('error', 'The past races are already being measured. Come back in a few minutes.');
        }

        try {
            cache()->save('patterns_build_lock', time(), 1200);
            BackgroundSpark::start('patterns:build');
        } catch (\Throwable $e) {
            cache()->delete('patterns_build_lock');
            log_message('error', 'Pattern build could not start: {msg}', ['msg' => $e->getMessage()]);

            return redirect()->to(site_url('analysis') . '#patterns')->with('error', 'The past races could not be measured: the background task did not start.');
        }

        return redirect()->to(site_url('analysis') . '#patterns')->with('success', 'Measuring the past races in the background. Reload this page in a few minutes to see the result.');
    }

    public function delete()
    {
        $ids = self::ids(($this->request->getJSON(true) ?? [])['ids'] ?? null);

        if ($ids === []) {
            return $this->reply(422, ['error' => 'Choose at least one race to delete.']);
        }
        if (count($ids) > self::MAX_DELETE) {
            return $this->reply(422, ['error' => 'Delete at most ' . self::MAX_DELETE . ' races at a time.']);
        }

        $userId  = (string) session()->get('user_id');
        $deleted = (new RaceAnalysisModel())->deleteForUser($userId, $ids);

        if ($deleted !== []) {
            $names = array_map(static fn ($r) => $r['race_date'] . ' ' . $r['race_title'], array_slice($deleted, 0, 5));
            (new AuditLogModel())->record('analysis_delete', true, 'Deleted ' . count($deleted) . ' saved race analys' . (count($deleted) === 1 ? 'is' : 'es')
                . ' (permanently): ' . implode('; ', $names) . (count($deleted) > 5 ? '; …' : '') . '.');
        }

        return $this->reply(200, ['deleted' => count($deleted)]);
    }

    /** Most races settled in one request when they are named (each may need the feed). */
    public const MAX_SETTLE = 6;

    /** Most races deleted in one request. */
    public const MAX_DELETE = 500;

    /** The saved analysis ids posted for deletion: ULIDs only, upper-cased, without duplicates. */
    public static function ids(mixed $ids): array
    {
        $out = [];
        foreach (is_array($ids) ? $ids : [] as $id) {
            if (is_string($id) && preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/i', $id)) {
                $out[strtoupper($id)] = true;
            }
        }

        return array_keys($out);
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
            'variant'    => isset(RaceAnalysisModel::VARIANTS[$val('variant')]) ? $val('variant') : '',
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
