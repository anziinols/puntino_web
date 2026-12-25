<?php

namespace App\Controllers;

use App\Libraries\RaceAnalysisService;
use App\Libraries\RaceMergerService;
use App\Libraries\RaceReviewService;

/**
 * Form guide viewer (signed-in users only). Opened from a dashboard row with
 * ?source=&date=&category=&meeting=&race= — the page script reads those itself.
 */
class FormGuide extends BaseController
{
    public function index()
    {
        return view('formguide_viewer_index', [
            // Opened from a dashboard record: the source is fixed, so its inputs are hidden
            'fromRecord' => (string) $this->request->getGet('source') !== '',
            'aiReason'     => RaceAnalysisService::unavailableReason(), // null = ready
            'reviewReason' => RaceReviewService::unavailableReason(),   // null = ready
            'mergeReason'  => RaceMergerService::unavailableReason(),   // null = ready
        ]);
    }
}
