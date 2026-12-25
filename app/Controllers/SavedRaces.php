<?php

namespace App\Controllers;

use App\Libraries\AnalysisStats;
use App\Libraries\ChatTools;
use App\Models\AuditLogModel;
use App\Models\RaceAnalysisModel;

/**
 * Saved races (System menu): every saved AI analysis of the user, whatever its status (waiting for a result,
 * resulted, reviewed, abandoned), with permanent deletion. Each user only sees and deletes their own.
 * GET saved-races           the list (filters and page in the query string)
 * POST saved-races/delete   hard delete (JSON: ids, or all: true with filters = every race matching them)
 */
class SavedRaces extends BaseController
{
    public const PER_PAGE = 50;

    /** Most races "delete all matching" removes in one go. */
    public const MAX_MATCHING = 2000;

    public function index()
    {
        $userId  = (string) session()->get('user_id');
        $model   = new RaceAnalysisModel();
        $models  = $model->modelsFor($userId);
        $filters = self::filters(fn (string $k) => $this->request->getGet($k), $models);
        $total   = $model->savedCount($userId, $filters);
        $pages   = max(1, (int) ceil($total / self::PER_PAGE));
        $page    = min($pages, max(1, (int) $this->request->getGet('page')));

        return view('saved_races_index', [
            'filters' => $filters,
            'models'  => $models,
            'total'   => $total,
            'page'    => $page,
            'pages'   => $pages,
            'rows'    => array_map(static fn (array $r) => ChatTools::summary($r) + [
                'generated_at' => $r['generated_at'],
                'discipline'   => $r['discipline'],
                'race_date'    => $r['race_date'],
                'variant'      => $r['variant'],
                'name'         => trim(($r['meeting'] ? $r['meeting'] . ' · ' : '') . $r['race_title']),
            ], $model->savedList($userId, $filters, self::PER_PAGE, ($page - 1) * self::PER_PAGE)),
        ]);
    }

    public function delete()
    {
        $body   = (array) ($this->request->getJSON(true) ?? []);
        $userId = (string) session()->get('user_id');
        $model  = new RaceAnalysisModel();

        if (! empty($body['all'])) {
            $filters = self::filters(static fn (string $k) => $body['filters'][$k] ?? '', $model->modelsFor($userId));
            $ids     = $model->matchingIds($userId, $filters, self::MAX_MATCHING);
        } else {
            $ids = Analysis::ids($body['ids'] ?? null);
            if (count($ids) > Analysis::MAX_DELETE) {
                return $this->reply(422, ['error' => 'Delete at most ' . Analysis::MAX_DELETE . ' races at a time.']);
            }
        }

        if ($ids === []) {
            return $this->reply(422, ['error' => 'No races to delete.']);
        }

        $deleted = $model->deleteForUser($userId, $ids);

        if ($deleted !== []) {
            $names = array_map(static fn ($r) => $r['race_date'] . ' ' . $r['race_title'], array_slice($deleted, 0, 5));
            (new AuditLogModel())->record('analysis_delete', true, 'Deleted ' . count($deleted) . ' saved race analys' . (count($deleted) === 1 ? 'is' : 'es')
                . ' (permanently' . (! empty($body['all']) ? ', all matching the Saved races filters' : '') . '): '
                . implode('; ', $names) . (count($deleted) > 5 ? '; …' : '') . '.');
        }

        return $this->reply(200, ['deleted' => count($deleted)]);
    }

    /** The list filters, read with $get and checked; anything unknown is dropped. */
    public static function filters(callable $get, array $models): array
    {
        $val  = static fn (string $k) => is_scalar($v = $get($k)) ? trim((string) $v) : '';
        $date = static fn (string $v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) ? $v : '';

        return [
            'search'     => mb_substr($val('search'), 0, 60),
            'status'     => isset(RaceAnalysisModel::SAVED_STATUSES[$val('status')]) ? $val('status') : '',
            'variant'    => isset(RaceAnalysisModel::VARIANTS[$val('variant')]) ? $val('variant') : '',
            'discipline' => isset(AnalysisStats::DISCIPLINES[$val('discipline')]) ? $val('discipline') : '',
            'model'      => in_array($val('model'), $models, true) ? $val('model') : '',
            'from'       => $date($val('from')),
            'to'         => $date($val('to')),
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
