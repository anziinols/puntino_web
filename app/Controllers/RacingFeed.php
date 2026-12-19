<?php

namespace App\Controllers;

use App\Libraries\MarketOdds;
use App\Libraries\RacingFeeds;
use App\Models\RaceProfileModel;
use RuntimeException;

/**
 * JSON endpoints for the dashboard race viewer and the form guide (signed-in users only — see Routes.php).
 *
 * GET racing/feed?source=lad_meetings|lad_race|lad_odds [&date=YYYY-MM-DD][&hours=1-24][&category=T|H|G][&id=<race id>]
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
                'lad_race'     => $this->withProfileMatch($feeds->ladbrokesRace($id), $id),
                'lad_odds'     => $this->odds($feeds->ladbrokesRace($id)),
                default        => throw new RuntimeException('Unknown source. Use lad_meetings, lad_race or lad_odds.', 400),
            };

            return $this->response->setHeader('Cache-Control', 'no-store')->setJSON($data);
        } catch (RuntimeException $e) {
            return $this->jsonError($e);
        }
    }

    /**
     * Adds each runner's profile match score (how its type and traits match the winners of past races like this one)
     * as profile_match, or null when there are too few past races. The race itself is left out of the past races.
     */
    private function withProfileMatch(array $data, string $id): array
    {
        try {
            $data['profile_match'] = is_array($data['race'] ?? null) ? (new RaceProfileModel())->profileScores($data['race'], $id) : null;
        } catch (\Throwable $e) {
            log_message('error', 'Profile match scores failed: {msg}', ['msg' => $e->getMessage()]);
            $data['profile_match'] = null;
        }

        return $data;
    }

    /**
     * Whether a race has usable odds, by the same rule the race analysis uses (MarketOdds: at least 75% of the
     * runners left priced). Small, so the dashboard can check many races.
     */
    private function odds(array $data): array
    {
        $runners = array_filter($data['race']['runners'] ?? [], static fn ($r) => empty($r['scratched']));
        $priced  = count(array_filter($runners, static fn ($r) => MarketOdds::odds($r['odds'] ?? null) !== null));

        return [
            'has_odds' => MarketOdds::chances($data['race']['runners'] ?? []) !== null,
            'priced'   => $priced,
            'field'    => count($runners),
        ];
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
