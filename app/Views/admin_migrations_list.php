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
            Made by "Back up database", and automatically before a rollback, refresh or system update.
            Stored in <span class="mono">writable/backups</span><?= $keep > 0 ? "; when a new one is made, only the newest {$keep} are kept. Download any you want to keep longer" : '' ?>.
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
