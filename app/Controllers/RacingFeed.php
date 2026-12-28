<?php

namespace App\Controllers;

use App\Libraries\RacingFeeds;
use RuntimeException;

/**
 * JSON endpoints for the Tickets page and the form guide (signed-in users only — see Routes.php).
 *
 * GET racing/feed?source=lad_meetings|lad_race [&date=YYYY-MM-DD][&hours=1-24][&category=T|H|G][&id=<race id>]
 * lad_meetings with hours: meetings racing within that many hours either side of now, instead of one date.
 * Ladbrokes is the only racing feed.
 */
class RacingFeed extends BaseController
{
    public function index()
    {
        // Release the session lock: the pages fire several feed requests in parallel
        session()->close();

        $feeds  = new RacingFeeds();
        $source = (string) $this->request->getGet('source');
        $id     = (string) $this->request->getGet('id');

        try {
            $data = match ($source) {
                'lad_meetings' => $this->meetings($feeds, strtoupper((string) ($this->request->getGet('category') ?: 'T'))),
                'lad_race'     => $feeds->ladbrokesRace($id),
                default        => throw new RuntimeException('Unknown source. Use lad_meetings or lad_race.', 400),
            };

            return $this->response->setHeader('Cache-Control', 'no-store')->setJSON($data);
        } catch (RuntimeException $e) {
            return $this->jsonError($e);
        }
    }

    private function jsonError(RuntimeException $e)
    {
        $code = $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 500;

        return $this->response->setStatusCode($code)->setJSON(['error' => $e->getMessage()]);
    }

    private function meetings(RacingFeeds $feeds, string $category): array
    {
        $hours = (string) $this->request->getGet('hours');

        if ($hours === '') {
            return $feeds->ladbrokesMeetings($this->date(), $category);
        }
        if (! ctype_digit($hours) || (int) $hours < 1 || (int) $hours > 24) {
            throw new RuntimeException('Invalid hours. Use a whole number from 1 to 24.', 400);
        }

        return $feeds->ladbrokesMeetingsAround((int) $hours, $category);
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
