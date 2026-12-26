<?php

namespace App\Controllers;

use App\Libraries\AnalysisStats;
use App\Libraries\BackgroundSpark;
use App\Libraries\VariableService;
use App\Libraries\VariableStats;
use App\Models\AuditLogModel;
use App\Models\RaceAnalysisModel;
use App\Models\RaceFactModel;

/**
 * Variables (Racing menu): every sign the race analysis checks in the pre-jump data, and whether the market missed it.
 * GET  variables              the list with each variable's record against the odds (discipline in the query string)
 * POST variables/build        keep the facts of past races, in the background (no AI cost)
 * POST admin/variables        which variables the AI gets (admins)
 */
class Variables extends BaseController
{
    public function index()
    {
        $disc    = (string) $this->request->getGet('discipline');
        $disc    = isset(AnalysisStats::DISCIPLINES[$disc]) ? $disc : '';
        $use     = VariableService::aiUse((new RaceAnalysisModel())->settledFor((string) session()->get('user_id'), ['discipline' => $disc]));

        return view('variables_list_index', [
            'disc'     => $disc,
            'stats'    => VariableStats::all(),
            'settings' => (new VariableService())->settings(),
            'missing'  => count((new RaceFactModel())->missing()),
            'building' => (bool) cache('variables_build_lock'),
            'use'      => ['moves' => $use['moves'], 'stats' => (new AnalysisStats())->build($use['analyses'])],
            'isAdmin'  => session()->get('role') === 'admin',
        ]);
    }

    /** Starts spark variables:build, which reads past races from the feed again (about a second each). */
    public function build()
    {
        $back = redirect()->to(site_url('variables'));
        if (cache('variables_build_lock') || $this->throttled('variables-build', 3)) {
            return $back->with('error', 'The past races are already being read. Come back in a few minutes.');
        }

        try {
            cache()->save('variables_build_lock', time(), 1800);
            BackgroundSpark::start('variables:build');
        } catch (\Throwable $e) {
            cache()->delete('variables_build_lock');
            log_message('error', 'Variables build could not start: {msg}', ['msg' => $e->getMessage()]);

            return $back->with('error', 'The past races could not be read: the background task did not start.');
        }

        return $back->with('success', 'Reading the past races in the background, about one a second. Reload this page later to see them counted.');
    }

    /** Route is in the admin group. */
    public function save()
    {
        $on      = array_filter((array) $this->request->getPost('on'), 'is_string');
        $enabled = (bool) $this->request->getPost('enabled');
        $service = new VariableService();
        $service->save($enabled, $on);

        $off = $service->settings()['off'];
        (new AuditLogModel())->record('ai_variables', true, 'Variables for the race analysis ' . ($enabled ? 'on' : 'off') . ($off !== [] ? ', switched off: ' . implode(', ', $off) : ', all switched on') . '.');

        return redirect()->back()->with('success', 'Saved. New analyses use these variables.');
    }
}
