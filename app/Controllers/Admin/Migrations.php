<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Libraries\DbBackupService;
use App\Libraries\MigrationRunner;
use App\Models\AuditLogModel;
use CodeIgniter\Exceptions\PageNotFoundException;
use Throwable;

/**
 * Database migration console: status, run/roll back, view source, backups.
 * Destructive actions need a typed confirmation and take a backup first.
 */
class Migrations extends BaseController
{
    private MigrationRunner $runner;
    private AuditLogModel $audit;

    public function __construct()
    {
        $this->runner = new MigrationRunner();
        $this->audit  = new AuditLogModel();
    }

    public function index()
    {
        return view('admin_migrations_list', [
            'migrations' => $this->runner->all(),
            'status'     => $this->runner->status(),
            'backups'    => (new DbBackupService())->list(),
            'history'    => $this->audit->recent(AuditLogModel::MIGRATION_ACTIONS, 50),
        ]);
    }

    public function show(string $file)
    {
        $migration = $this->runner->find($file) ?? throw PageNotFoundException::forPageNotFound();

        return view('admin_migrations_view', [
            'migration' => $migration,
            'source'    => $this->runner->source($file),
        ]);
    }

    public function migrate()
    {
        return $this->finish('migrate', $this->runner->migrate());
    }

    public function migrateSingle()
    {
        $file = (string) $this->request->getPost('file');

        return $this->finish('migrate', $this->runner->migrateSingle($file), $file);
    }

    public function rollback()
    {
        $batch = $this->request->getPost('batch');

        if (! ctype_digit((string) $batch)) {
            return $this->back('error', 'Enter a batch number of 0 or more.');
        }

        return $this->destructive('ROLLBACK', 'rollback', fn () => $this->runner->rollback((int) $batch), 'batch > ' . $batch);
    }

    public function rollbackSingle()
    {
        $file = (string) $this->request->getPost('file');

        return $this->destructive('ROLLBACK', 'rollback', fn () => $this->runner->rollbackSingle($file), $file);
    }

    public function refresh()
    {
        return $this->destructive('REFRESH', 'refresh', fn () => $this->runner->refresh());
    }

    public function backup()
    {
        try {
            $b = (new DbBackupService())->backup();
        } catch (Throwable $e) {
            log_message('error', 'Backup failed: {msg}', ['msg' => $e->getMessage()]);
            $this->audit->record('backup', false, 'Backup failed.');

            return $this->back('error', 'The backup could not be created. Details are in the application log.');
        }

        $this->audit->record('backup', true, "Backup {$b['file']} ({$b['size_human']}, {$b['method']}).", $b['file']);

        return $this->back('success', "Backup created: {$b['file']} ({$b['size_human']}).");
    }

    public function download(string $file)
    {
        $path = (new DbBackupService())->resolveFile($file) ?? throw PageNotFoundException::forPageNotFound();

        return $this->response->download($path, null)->setFileName($file);
    }

    /** Typed confirmation, then an automatic backup, then the action. */
    private function destructive(string $phrase, string $action, callable $run, ?string $subject = null)
    {
        if (! hash_equals($phrase, (string) $this->request->getPost('confirm'))) {
            return $this->back('error', "Type {$phrase} exactly to confirm.");
        }

        try {
            $backup = (new DbBackupService())->backup();
        } catch (Throwable $e) {
            log_message('error', 'Pre-rollback backup failed: {msg}', ['msg' => $e->getMessage()]);
            $this->audit->record($action, false, 'Cancelled: the backup could not be created.', $subject);

            return $this->back('error', 'Nothing was changed: the database backup could not be created.');
        }

        $result = $run();
        $result['message'] .= " Backup taken first: {$backup['file']}.";

        return $this->finish($action, $result, $subject);
    }

    private function finish(string $action, array $result, ?string $subject = null)
    {
        $this->audit->record($action, $result['success'], $result['message'], $subject ?? implode(', ', $result['done']));

        return $this->back($result['success'] ? 'success' : 'error', $result['message']);
    }

    private function back(string $type, string $message)
    {
        return redirect()->to('admin/migrations')->with($type, $message);
    }
}
