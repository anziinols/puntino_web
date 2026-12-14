<?php

namespace App\Controllers;

use App\Libraries\MarketOdds;
use App\Libraries\RacingFeeds;
use RuntimeException;

/**
 * JSON endpoints for the dashboard race viewer and the form guide (signed-in users only — see Routes.php).
 *
 * GET racing/feed?source=ras|betfair|lad_meetings|pmu_meetings|lad_race|pmu_race|lad_odds|pmu_odds
 *                 [&date=YYYY-MM-DD][&category=T|H|G][&id=<race id>]
 * GET racing/formguide-pdf?path=/form-guide/GenerateRaceField/...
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
                'ras'          => $feeds->ras(),
                'betfair'      => $feeds->betfair(),
                'lad_meetings' => $feeds->ladbrokesMeetings($this->date(), strtoupper((string) ($this->request->getGet('category') ?: 'T'))),
                'pmu_meetings' => $feeds->pmuMeetings($this->date()),
                'lad_race'     => $feeds->ladbrokesRace($id),
                'pmu_race'     => $feeds->pmuRace($this->date(), $id),
                'lad_odds'     => $this->odds($feeds->ladbrokesRace($id)),
                'pmu_odds'     => $this->odds($feeds->pmuRace($this->date(), $id)),
                default        => throw new RuntimeException('Unknown source. Use ras, betfair, lad_meetings, pmu_meetings, lad_race, pmu_race, lad_odds or pmu_odds.', 400),
            };

            return $this->response->setHeader('Cache-Control', 'no-store')->setJSON($data);
        } catch (RuntimeException $e) {
            return $this->jsonError($e);
        }
    }

    public function formguidePdf()
    {
        session()->close();

        try {
            $path = (string) $this->request->getGet('path');
            $pdf  = (new RacingFeeds())->rasFormGuidePdf($path);

            return $this->response
                ->setContentType('application/pdf')
                ->setHeader('Content-Disposition', 'inline; filename="' . basename($path) . '-field.pdf"')
                ->setBody($pdf);
        } catch (RuntimeException $e) {
            return $this->jsonError($e);
        }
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
