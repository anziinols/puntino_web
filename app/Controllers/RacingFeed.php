<?php

namespace App\Controllers;

use App\Libraries\RacingFeeds;
use RuntimeException;

/**
 * The meetings and their races, as JSON (signed-in users only — see Routes.php). Ladbrokes is the only racing feed.
 *
 * GET racing/feed?hours=1-24[&category=T|H|G]       racing within that many hours either side of now (the dashboard)
 * GET racing/feed?date=YYYY-MM-DD[&category=T|H|G]  of that date (the form guide)
 */
class RacingFeed extends BaseController
{
    public function index()
    {
        // Release the session lock: the page asks for the three race types at once
        session()->close();

        $hours    = (string) $this->request->getGet('hours');
        $date     = (string) $this->request->getGet('date');
        $category = strtoupper((string) ($this->request->getGet('category') ?: 'T'));

        try {
            if ($date !== '' && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                throw new RuntimeException('Invalid date. Use YYYY-MM-DD.', 400);
            }
            if ($date === '' && (! ctype_digit($hours) || (int) $hours < 1 || (int) $hours > 24)) {
                throw new RuntimeException('Invalid hours. Use a whole number from 1 to 24.', 400);
            }
            $feeds = new RacingFeeds();

            return $this->response->setHeader('Cache-Control', 'no-store')
                ->setJSON($date !== '' ? $feeds->ladbrokesMeetings($date, $category) : $feeds->ladbrokesMeetingsAround((int) $hours, $category));
        } catch (RuntimeException $e) {
            $code = $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 500;

            return $this->response->setStatusCode($code)->setJSON(['error' => $e->getMessage()]);
        }
    }
}
