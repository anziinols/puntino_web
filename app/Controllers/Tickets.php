<?php

namespace App\Controllers;

use App\Libraries\ExoticChances;
use App\Libraries\RacingFeeds;
use RuntimeException;

/**
 * Racing → Tickets: how likely a quinella and a trifecta are in each coming race, worked out from the current odds
 * (ExoticChances), and the tickets most likely to hit. On a page of its own: it calls no AI, saves nothing, and neither
 * uses nor changes the tips, the analyses and their hit rule.
 * GET tickets            the page; its script lists the races (racing/feed) and asks for the tickets of each
 * GET tickets/race?id=   one race's chances and tickets now (JSON)
 */
class Tickets extends BaseController
{
    public function index()
    {
        // Each race read leaves a file that is good for one minute and then stays on disk: clear them when the page opens
        cache()->deleteMatching('racing_feed_*');

        return view('tickets_race_index');
    }

    public function race()
    {
        session()->close(); // the page asks for several races at once: do not hold the session lock
        $this->response->setHeader('Cache-Control', 'no-store');

        try {
            $feed = (new RacingFeeds())->ladbrokesRace((string) $this->request->getGet('id'));
        } catch (RuntimeException $e) {
            $code = $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 500;

            return $this->response->setStatusCode($code)->setJSON(['error' => $e->getMessage()]);
        }

        $race = $feed['race'];

        return $this->response->setJSON([
            'status'  => $race['status'],
            'start'   => $race['start'],
            'as_of'   => $feed['as_of'],
            'field'   => count(array_filter($race['runners'], static fn ($r) => empty($r['scratched']))),
            'tickets' => ExoticChances::forRace($race),
            'reason'  => ExoticChances::unavailableReason($race), // why there is no ticket
        ]);
    }
}
