<?php

namespace App\Controllers;

use App\Libraries\AnalysisStats;
use App\Libraries\BenterModel;
use App\Libraries\RacingFeeds;
use App\Libraries\ResearchPullService;
use App\Models\BenterModelModel;
use App\Models\ResearchRaceModel;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Benter model (Racing menu): trains Bill Benter's two-stage win model on past races and predicts races not run yet.
 * One model per race type, shared by every user. The feed is only contacted when the user asks: opening the page shows
 * the race list as it was last pulled.
 *
 * GET  benter         ?type=T|G|H, and ?race=<race id> for one race's predictions
 * POST benter/races   pull the race type's next races from the feed
 * POST benter/update  in the background: pull up to `limit` past races not saved yet, then train (JSON)
 * GET  benter/status  the update's progress (JSON)
 */
class BenterPredictions extends BaseController
{
    private const HOURS_AHEAD = 6;
    private const MAX_UPCOMING = 20;

    public function index()
    {
        $type  = $this->type((string) $this->request->getGet('type'));
        $id    = (string) $this->request->getGet('race');
        $feeds = new RacingFeeds();
        $race  = $error = null;
        $next  = cache($this->listKey($type));

        session()->close(); // the feed can be slow: do not hold the session lock
        try {
            if ($id !== '') {
                $race = $feeds->ladbrokesRace($id, false, true)['race'];
                $type = isset(AnalysisStats::DISCIPLINES[$race['discipline']]) ? $race['discipline'] : $type;
                $next = cache($this->listKey($type));
            }
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
        }

        $model = (new BenterModelModel())->current($type);

        return view('benter_model_index', [
            'type'        => $type,
            'model'       => $model,
            'races'       => (new ResearchRaceModel())->countTraining($type),
            'upcoming'    => array_filter($next['races'] ?? [], static fn ($r) => $r['start'] > time()),
            'pulledAt'    => $next['at'] ?? null,
            'race'        => $race,
            'raceId'      => $id,
            'predictions' => $race !== null && $model !== null ? BenterModel::predict($model, ResearchRaceModel::starters($race)) : [],
            'feedError'   => $error,
            'progress'    => ResearchPullService::progress(),
        ]);
    }

    public function races()
    {
        $type = $this->type((string) $this->request->getPost('type'));
        $back = redirect()->to(site_url('benter') . '?type=' . $type);
        if ($this->throttled('benter-races', 10)) {
            return $back->with('error', 'Pulling races too often. Wait a moment and try again.');
        }

        try {
            $races = $this->upcoming(new RacingFeeds(), $type);
        } catch (RuntimeException $e) {
            return $back->with('error', $e->getMessage());
        }
        cache()->save($this->listKey($type), ['at' => time(), 'races' => $races], self::HOURS_AHEAD * 3600);

        return $back;
    }

    public function update()
    {
        if ($this->throttled('benter-update', 5)) {
            return $this->reply(429, ['error' => 'Updating too often. Wait a moment and try again.']);
        }

        try {
            $limit = (string) $this->request->getPost('limit');
            ResearchPullService::start($this->type((string) $this->request->getPost('type')), ctype_digit($limit) ? (int) $limit : -1, (string) session()->get('user_id'));
        } catch (InvalidArgumentException $e) {
            return $this->reply(422, ['error' => $e->getMessage()]);
        } catch (Throwable $e) {
            log_message('error', 'Benter model update could not start: {msg}', ['msg' => $e->getMessage()]);

            return $this->reply(500, ['error' => 'The update could not be started. The details are in the log.']);
        }

        return $this->reply(200, ['progress' => ResearchPullService::progress()]);
    }

    public function status()
    {
        return $this->reply(200, ['progress' => ResearchPullService::progress()]);
    }

    private function reply(int $status, array $body)
    {
        return $this->response
            ->setStatusCode($status)
            ->setHeader('Cache-Control', 'no-store')
            ->setJSON($body + ['csrf_token' => csrf_hash()]);
    }

    /** The next open races of a type, soonest first. */
    private function upcoming(RacingFeeds $feeds, string $type): array
    {
        $out = [];
        foreach ($feeds->ladbrokesMeetingsAround(self::HOURS_AHEAD, $type)['meetings'] as $m) {
            foreach ($m['races'] as $r) {
                $start = strtotime((string) $r['start']);
                if ($r['status'] === 'Open' && $start > time() && $start <= time() + self::HOURS_AHEAD * 3600) {
                    $out[] = ['id' => $r['id'], 'meeting' => $m['name'], 'country' => $m['country'], 'number' => $r['number'], 'name' => $r['name'], 'start' => $start];
                }
            }
        }
        usort($out, static fn ($a, $b) => $a['start'] <=> $b['start']);

        return array_slice($out, 0, self::MAX_UPCOMING);
    }

    /** Cache key of a race type's last pulled race list (shared by every user). */
    private function listKey(string $type): string
    {
        return 'benter_races_' . $type;
    }

    private function type(string $type): string
    {
        return isset(AnalysisStats::DISCIPLINES[$type]) ? $type : 'T';
    }
}
