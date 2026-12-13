<?php

namespace App\Controllers;

class Home extends BaseController
{
    /**
     * Public landing page with the sign-in form.
     */
    public function index()
    {
        if (session()->get('user_id')) {
            return redirect()->to(site_url('dashboard'));
        }

        return view('home_landing_index');
    }
}
