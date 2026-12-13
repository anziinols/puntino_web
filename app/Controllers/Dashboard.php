<?php

namespace App\Controllers;

class Dashboard extends BaseController
{
    public function index()
    {
        return view('dashboard_home_index', [
            'name' => session()->get('name'),
        ]);
    }
}
