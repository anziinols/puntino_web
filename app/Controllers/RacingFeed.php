<?php

namespace App\Controllers;

use App\Libraries\RacingFeeds;
use RuntimeException;

/**
 * JSON endpoint for the dashboard's race viewer (signed-in users only — see Routes.php).
 * GET racing/feed?source=ras|betfair|lad_meetings|pmu_meetings[&date=YYYY-MM-DD][&category=T|H|G]
 */
class RacingFeed extends BaseController
{
    public function index()
    {
        // Release the session lock: the page fires several feed requests in parallel
        session()->close();

        $feeds  = new RacingFeeds();
        $source = (string) $this->request->getGet('source');

        try {
            $data = match ($source) {
                'ras'          => $feeds->ras(),
                'betfair'      => $feeds->betfair(),
                'lad_meetings' => $feeds->ladbrokesMeetings($this->date(), strtoupper((string) ($this->request->getGet('category') ?: 'T'))),
                'pmu_meetings' => $feeds->pmuMeetings($this->date()),
                default        => throw new RuntimeException('Unknown source. Use ras, betfair, lad_meetings or pmu_meetings.', 400),
            };

            return $this->response->setHeader('Cache-Control', 'no-store')->setJSON($data);
        } catch (RuntimeException $e) {
            $code = $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 500;

            return $this->response->setStatusCode($code)->setJSON(['error' => $e->getMessage()]);
        }
    }

    private function date(): string
    {
        $date = (string) $this->request->getGet('date');

        if ($date === '') {
            return date('Y-m-d');
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new RuntimeException('Invalid date. Use YYYY-MM-DD.', 400);
        }

        return $date;
    }
}
