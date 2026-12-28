<?php

namespace App\Controllers;

use App\Libraries\RacingFeeds;
use RuntimeException;

/**
 * The race list of the Tickets page, as JSON (signed-in users only — see Routes.php). Ladbrokes is the only racing feed.
 *
 * GET racing/feed?hours=1-24[&category=T|H|G] the meetings racing within that many hours either side of now
 */
class RacingFeed extends BaseController
{
    public function index()
    {
        // Release the session lock: the page asks for the three race types at once
        session()->close();

        $hours    = (string) $this->request->getGet('hours');
        $category = strtoupper((string) ($this->request->getGet('category') ?: 'T'));

        try {
            if (! ctype_digit($hours) || (int) $hours < 1 || (int) $hours > 24) {
                throw new RuntimeException('Invalid hours. Use a whole number from 1 to 24.', 400);
            }

            return $this->response->setHeader('Cache-Control', 'no-store')->setJSON((new RacingFeeds())->ladbrokesMeetingsAround((int) $hours, $category));
        } catch (RuntimeException $e) {
            $code = $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 500;

            return $this->response->setStatusCode($code)->setJSON(['error' => $e->getMessage()]);
        }
    }
}
