<?php

namespace App\Controllers;

/**
 * Form guide viewer (signed-in users only). Opened from a race on the dashboard with
 * ?source=&date=&category=&meeting=&race= — the page script reads those itself.
 */
class FormGuide extends BaseController
{
    public function index()
    {
        return view('formguide_viewer_index', [
            // Opened from a race on the dashboard: the source is fixed, so its inputs are hidden
            'fromRecord' => (string) $this->request->getGet('source') !== '',
        ]);
    }
}
