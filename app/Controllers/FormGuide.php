<?php

namespace App\Controllers;

/**
 * Form guide viewer (signed-in users only). Opened from a dashboard row with
 * ?source=&date=&category=&meeting=&race= — the page script reads those itself.
 */
class FormGuide extends BaseController
{
    public function index()
    {
        return view('formguide_viewer_index');
    }
}
