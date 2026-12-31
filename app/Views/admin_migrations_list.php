<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?>Database migrations<?= $this->endSection() ?>

<?= $this->section('content') ?>
<section class="panel">
    <div class="panel-head">
        <div>
            <p class="eyebrow">System</p>
            <h1 class="h-page">Database migrations</h1>
        </div>
        <div class="head-actions">
            <form action="<?= site_url('admin/migrations/backup') ?>" method="post">
                <?= csrf_field() ?>
                <button type="submit" class="btn-ghost">Back up database</button>
            </form>
            <form action="<?= site_url('admin/migrations/migrate') ?>" method="post">
                <?= csrf_field() ?>
                <button type="submit" class="btn-gold btn-inline" <?= $status['pending'] ? '' : 'disabled' ?>>Migrate latest</button>
            </form>
        </div>
    </div>

    <div class="stats">
        <div class="stat"><span>Applied</span><strong><?= $status['applied'] ?></strong></div>
        <div class="stat"><span>Pending</span><strong class="<?= $status['pending'] ? 'gold' : '' ?>"><?= $status['pending'] ?></strong></div>
        <div class="stat"><span>Current version</span><strong class="mono"><?= esc($status['current_version']) ?></strong></div>
        <div class="stat"><span>Latest batch</span><strong><?= $status['latest_batch'] ?></strong></div>
    </div>

    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Actions</th>
                    <th>Status</th>
                    <th>File</th>
                    <th class="num">Batch</th>
                    <th>Applied at</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($migrations as $m): ?>
                <tr>
                    <td class="actions">
                        <a href="<?= site_url('admin/migrations/view/' . $m['file']) ?>" class="link">View</a>
                        <?php if ($m['status'] === 'pending'): ?>
                            <form action="<?= site_url('admin/migrations/migrate-single') ?>" method="post">
                                <?= csrf_field() ?>
                                <input type="hidden" name="file" value="<?= esc($m['file']) ?>">
                                <button type="submit" class="link">Run</button>
                            </form>
                        <?php else: ?>
                            <details class="confirm-pop">
                                <summary class="link link-danger">Roll back</summary>
                                <form action="<?= site_url('admin/migrations/rollback-single') ?>" method="post" class="sys-form">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="file" value="<?= esc($m['file']) ?>">
                                    <label>Type ROLLBACK
                                        <input type="text" name="confirm" class="sys-input" required pattern="ROLLBACK" autocomplete="off">
                                    </label>
                                    <button type="submit" class="btn-danger">Roll back</button>
                                </form>
                            </details>
                        <?php endif; ?>
                    </td>
                    <td><span class="badge badge-<?= $m['status'] ?>"><?= ucfirst($m['status']) ?></span></td>
                    <td class="mono"><?= esc($m['file']) ?></td>
                    <td class="num"><?= $m['batch'] ?? '—' ?></td>
                    <td class="muted-cell"><?= $m['applied_at'] ? esc(date('d M Y, H:i', strtotime($m['applied_at']))) : '—' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <div class="sys-card" id="backups">
        <h2>Backups</h2>
        <?php $keep = (int) config('Puntino')->backupRetention; ?>
        <p class="note">
            <?php if ($backups): ?>
                <?= count($backups) ?> backup<?= count($backups) === 1 ? '' : 's' ?>, <?= esc(\App\Libraries\DbBackupService::humanSize(array_sum(array_column($backups, 'size')))) ?> in all, newest first.
            <?php endif; ?>
            Made by "Back up database", and automatically before an import, rollback, refresh or system update.
            Stored in <span class="mono">writable/backups</span><?= $keep > 0 ? "; when a new one is made, only the newest {$keep} are kept. Download any you want to keep longer" : '' ?>. The history of the UK greyhounds is not in them: it is loaded again with <span class="mono">php spark dogs:load</span>.
        </p>
        <?php if ($backups === []): ?>
            <p class="muted-cell">No backups yet.</p>
        <?php else: ?>
            <form action="<?= site_url('admin/migrations/backups/delete') ?>" method="post" id="delete-backups"
                  onsubmit="const only = event.submitter?.name === 'only' ? event.submitter.value : '';
                            const n = this.querySelectorAll('[name=\'files[]\']:checked').length;
                            if (!only && !n) { alert('Tick the backups to delete first.'); return false; }
                            return confirm((only ? 'Delete ' + only : 'Delete ' + n + (n === 1 ? ' backup' : ' backups')) + '? This cannot be undone.');">
                <?= csrf_field() ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr>
                                <th><input type="checkbox" aria-label="Select all backups"
                                           onchange="this.form.querySelectorAll('[name=\'files[]\']').forEach(c => { c.checked = this.checked; });"></th>
                                <th>Actions</th>
                                <th>File</th>
                                <th>Created</th>
                                <th class="num">Size</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($backups as $b): ?>
                            <tr>
                                <td><input type="checkbox" name="files[]" value="<?= esc($b['file'], 'attr') ?>" aria-label="Select <?= esc($b['file'], 'attr') ?>"></td>
                                <td class="actions">
                                    <a href="<?= site_url('admin/migrations/backups/' . $b['file']) ?>" class="link" download>Download</a>
                                    <button type="submit" name="only" value="<?= esc($b['file'], 'attr') ?>" class="link link-danger">Delete</button>
                                </td>
                                <td class="mono"><?= esc($b['file']) ?></td>
                                <td class="muted-cell"><?= esc(date('d M Y, H:i', $b['time'])) ?></td>
                                <td class="num"><?= esc($b['size_human']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <button type="submit" class="btn-danger mt">Delete selected</button>
            </form>
        <?php endif; ?>
    </div>

    <div class="sys-card" id="import">
        <h2>Import data</h2>
        <p class="note">
            Copies data from another Puntino site into this one, for example from online to this computer or the other way round.
            There, press "Back up database" and download the file; then choose it here.
            Only what is missing here is added. What is already here is skipped and stays as it is, and nothing is deleted.
            Accounts are added with their passwords. Migration records and the devices that get notifications are left out: they belong to one site.
            A backup is taken automatically first.
        </p>
        <?php if ($status['pending']): ?>
            <p class="warn">There are pending migrations. Run them before you import, so that no table or column is missing here.</p>
        <?php endif; ?>
        <form action="<?= site_url('admin/migrations/import') ?>" method="post" enctype="multipart/form-data" class="sys-form"
              onsubmit="if (this.sql.files[0].size > <?= $maxUpload ?>) { alert('This file is larger than this server accepts.'); return false; }
                        return confirm('Import ' + this.sql.files[0].name + ' into this database?');">
            <?= csrf_field() ?>
            <label>SQL file, up to <?= esc(\App\Libraries\DbBackupService::humanSize($maxUpload)) ?>
                <input type="file" name="sql" accept=".sql" class="sys-input" required>
            </label>
            <button type="submit" class="btn-gold btn-inline">Import</button>
        </form>
    </div>

    <div class="sys-grid">
        <div class="sys-card sys-danger">
            <h2>Roll back</h2>
            <p class="note">A backup is taken automatically first. Rolling back the users table removes every account; running <span class="mono">php spark migrate</span> again re-creates the default admin account.</p>
            <form action="<?= site_url('admin/migrations/rollback') ?>" method="post" class="sys-form">
                <?= csrf_field() ?>
                <label>Keep batches up to
                    <input type="number" name="batch" min="0" value="<?= max(0, $status['latest_batch'] - 1) ?>" class="sys-input input-sm" required>
                </label>
                <label>Type ROLLBACK
                    <input type="text" name="confirm" class="sys-input" required pattern="ROLLBACK" autocomplete="off">
                </label>
                <button type="submit" class="btn-danger">Roll back</button>
            </form>

            <h2 class="mt">Refresh</h2>
            <p class="note">Rolls back every migration, then runs them all again. All data is lost.</p>
            <form action="<?= site_url('admin/migrations/refresh') ?>" method="post" class="sys-form">
                <?= csrf_field() ?>
                <label>Type REFRESH
                    <input type="text" name="confirm" class="sys-input" required pattern="REFRESH" autocomplete="off">
                </label>
                <button type="submit" class="btn-danger">Refresh</button>
            </form>
        </div>
    </div>

    <?= view('admin_audit_history', ['history' => $history, 'title' => 'Recent migration activity', 'empty' => 'No migration actions yet.']) ?>
</section>
<?= $this->endSection() ?>
