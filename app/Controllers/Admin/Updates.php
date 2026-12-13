<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Libraries\SelfUpdateService;
use App\Libraries\UpdateSettingsService;
use App\Models\AuditLogModel;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Self-update from the Git remote. Every refusal is re-checked inside
 * SelfUpdateService::apply(); the page only informs.
 */
class Updates extends BaseController
{
    private const CONFIRM = 'UPDATE';

    private AuditLogModel $audit;

    public function __construct()
    {
        $this->audit = new AuditLogModel();
    }

    public function index()
    {
        $settings = service('updateSettings');

        return view('admin_updates_index', [
            'status'     => (new SelfUpdateService())->status(false), // no network call on page load
            'remote'     => config('Puntino')->updateRemote,
            'credential' => service('gitCredentials')->read(),
            'branches'   => $settings->branches(),
            'history'    => $this->audit->recent(AuditLogModel::UPDATE_ACTIONS, 100),
        ]);
    }

    public function check()
    {
        if ($this->throttled('updates-check', 10)) {
            return $this->back('error', 'Too many checks. Wait a minute and try again.');
        }

        $status = (new SelfUpdateService())->status(true);

        if ($status['error'] !== null) {
            return $this->back('error', 'Could not check for updates: ' . $status['error']);
        }

        return $status['available']
            ? $this->back('success', "{$status['behind']} new commit(s) available on {$status['expectedBranch']}. Latest: \"{$status['latestSubject']}\" ({$status['remoteCommit']}).")
            : $this->back('success', 'This install is up to date.');
    }

    public function apply()
    {
        if ($this->throttled('updates', 3)) {
            return $this->back('error', 'Too many update attempts. Wait a minute and try again.');
        }

        // Checked before the service runs: a wrong phrase cannot take the lock, back up or touch Git.
        if (! hash_equals(self::CONFIRM, (string) $this->request->getPost('confirm'))) {
            $this->audit->record('self_update', false, 'Refused: confirmation phrase did not match.');

            return $this->back('error', 'Type UPDATE exactly to confirm the update.');
        }

        try {
            $result = (new SelfUpdateService())->apply();
        } catch (Throwable $e) {
            log_message('error', 'Self-update crashed: {msg}', ['msg' => $e->getMessage()]);
            $result = ['success' => false, 'message' => 'The update failed unexpectedly. Details are in the application log.'];
        }

        $this->audit->record('self_update', $result['success'], $result['message'], $result['to'] ?? null);

        return $this->back($result['success'] ? 'success' : 'error', $result['message']);
    }

    public function saveCredential()
    {
        if ($this->throttled('updates-credential', 10)) {
            return $this->back('error', 'Too many attempts. Wait a minute and try again.');
        }

        $credentials = service('gitCredentials');
        $username    = trim((string) $this->request->getPost('username'));
        $token       = trim((string) $this->request->getPost('token'));

        if ($errors = $credentials->validate($username, $token)) {
            $this->audit->record('git_credential', false, 'Credential not saved: invalid username or token format.');

            return $this->back('error', implode(' ', $errors));
        }

        try {
            $credentials->save($username, $token);
        } catch (RuntimeException $e) {
            log_message('error', 'Git credential write failed: {msg}', ['msg' => $e->getMessage()]);

            return $this->back('error', 'The credential could not be saved. Check that writable/credentials is writable.');
        }

        $this->audit->record('git_credential', true, "GitHub credential saved for {$username}."); // never the token

        return $this->back('success', "Credential saved for {$username}. Click \"Check for updates\" to test it.");
    }

    public function forgetCredential()
    {
        if ($this->throttled('updates-credential', 10)) {
            return $this->back('error', 'Too many attempts. Wait a minute and try again.');
        }

        try {
            service('gitCredentials')->forget();
        } catch (RuntimeException $e) {
            return $this->back('error', $e->getMessage());
        }

        $this->audit->record('git_credential', true, 'GitHub credential removed.');

        return $this->back('success', 'GitHub credential removed.');
    }

    public function saveBranch()
    {
        $branch = trim((string) $this->request->getPost('branch'));

        try {
            service('updateSettings')->setBranch($branch);
        } catch (InvalidArgumentException $e) {
            $this->audit->record('update_branch', false, "Branch not saved: {$e->getMessage()}");

            return $this->back('error', $e->getMessage());
        } catch (RuntimeException $e) {
            return $this->back('error', 'The branch could not be saved. Check that writable/ is writable.');
        }

        $this->audit->record('update_branch', true, "Updates now follow {$branch}.", $branch);

        return $this->back('success', "Updates now follow {$branch}. The checkout must be on that branch for updates to run.");
    }

    public function loadBranches()
    {
        if ($this->throttled('updates-credential', 10)) {
            return $this->back('error', 'Too many attempts. Wait a minute and try again.');
        }

        try {
            $branches = (new SelfUpdateService())->remoteBranches();
        } catch (RuntimeException $e) {
            $this->audit->record('update_branch', false, 'Branch list not loaded: ' . $e->getMessage());

            return $this->back('error', 'Branches not loaded: ' . $e->getMessage());
        }

        $branches = array_values(array_filter($branches, [UpdateSettingsService::class, 'isValidBranch']));

        if ($branches === []) {
            return $this->back('error', 'The remote returned no branches. The saved list was kept.');
        }

        service('updateSettings')->setBranches($branches);

        return $this->back('success', count($branches) . ' branch(es) loaded from the remote.');
    }

    private function back(string $type, string $message)
    {
        return redirect()->to('admin/updates')->with($type, $message);
    }
}
