<?php

namespace App\Controllers;

use App\Libraries\ChecklistService;
use App\Libraries\RacingFeeds;
use App\Models\AuditLogModel;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Racing → Checklist: the conditional checklist experiment, on a page of its own so it can be assessed apart from
 * the form guide and the AI analysis. GET checklist?type=&race=&run= lists the coming races and shows one race's
 * scoring (run = one of its saved runs, default the newest); POST checklist/score scores a race against the current
 * checklist and saves it as a new run.
 */
class Checklist extends BaseController
{
    /** Races listed: started up to this many hours ago, or starting within the next $hoursAhead. */
    private const HOURS_BACK  = 3;
    private const HOURS_AHEAD = 12;

    public function index()
    {
        $type    = $this->type((string) $this->request->getGet('type'));
        $raceId  = (string) $this->request->getGet('race');
        $service = new ChecklistService();
        $feeds   = new RacingFeeds();
        $error   = null;
        $races   = [];
        $race    = null;
        $saved   = null;

        try {
            $service->collectResults(5);
        } catch (Throwable $e) {
            log_message('error', 'Checklist results check failed: {msg}', ['msg' => $e->getMessage()]);
        }

        try {
            $races = $this->races($feeds, $type);
        } catch (Throwable $e) {
            $error = 'The race list could not be loaded: ' . $e->getMessage();
        }

        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $raceId)) {
            try {
                $race = $feeds->ladbrokesRace($raceId)['race'] ?? null;
            } catch (Throwable $e) {
                $error = 'The race could not be loaded: ' . $e->getMessage();
            }
            try {
                $saved = $service->saved($raceId, (string) $this->request->getGet('run'));
            } catch (Throwable $e) {
                log_message('error', 'Checklist scoring could not be read: {msg}', ['msg' => $e->getMessage()]);
            }
        }

        try {
            $measure = $service->measure();
        } catch (Throwable $e) {
            $measure = null;
        }

        return view('checklist_race_index', [
            'type'      => $type,
            'races'     => $races,
            'raceId'    => $raceId,
            'race'      => $race,
            'saved'     => $saved,
            'reason'    => $service->unavailableReason(),
            'measure'   => $measure,
            'feedError' => $error,
            'isAdmin'   => session()->get('role') === 'admin',
        ]);
    }

    /** POST checklist/score (race, type) — scores the race, then shows it. */
    public function score()
    {
        $type   = $this->type((string) $this->request->getPost('type'));
        $raceId = (string) $this->request->getPost('race');
        $back   = 'checklist?' . http_build_query(['type' => $type, 'race' => $raceId]);

        if ($this->throttled('ai-checklist', 5)) {
            return redirect()->to($back)->with('error', 'Too many scorings in a minute. Wait a moment and try again.');
        }

        $audit = new AuditLogModel();
        try {
            $saved = (new ChecklistService())->score($raceId, (string) session()->get('user_id'));
        } catch (InvalidArgumentException $e) {
            return redirect()->to($back)->with('error', $e->getMessage());
        } catch (Throwable $e) {
            $message = $e instanceof RuntimeException ? $e->getMessage() : 'The scoring failed. Details are in the application log.';
            log_message('error', 'Checklist scoring failed: {msg}', ['msg' => $e->getMessage()]);
            $audit->record('ai_checklist', false, "Checklist scoring failed ({$raceId}): {$message}", $raceId);

            return redirect()->to($back)->with('error', $message);
        }

        $audit->record('ai_checklist', true, "Checklist scoring saved as run {$saved['run']}: " . count($saved['items']) . " items · {$saved['model']}, {$saved['tokens']} tokens"
            . ($saved['cost'] !== null ? ', $' . $saved['cost'] : '') . '.', $raceId);

        return redirect()->to($back)->with('success', 'Runners scored against ' . count($saved['items']) . ' checklist items. Saved as run ' . $saved['run'] . '.');
    }

    private function type(string $type): string
    {
        return in_array($type, RacingFeeds::CATEGORIES, true) ? $type : 'T';
    }

    /** Races of this type from a few hours ago to the next half day, soonest first. */
    private function races(RacingFeeds $feeds, string $type): array
    {
        $from = time() - self::HOURS_BACK * 3600;
        $to   = time() + self::HOURS_AHEAD * 3600;
        $out  = [];
        foreach ($feeds->ladbrokesMeetingsAround(self::HOURS_AHEAD, $type)['meetings'] as $m) {
            foreach ($m['races'] as $r) {
                $t = $r['start'] ? strtotime((string) $r['start']) : false;
                if ($t !== false && $t >= $from && $t <= $to && $r['id'] !== '') {
                    $out[] = $r + ['meeting' => $m['name'], 'country' => $m['country'], 'time' => $t];
                }
            }
        }
        usort($out, static fn ($a, $b) => $a['time'] <=> $b['time']);

        return $out;
    }
}
