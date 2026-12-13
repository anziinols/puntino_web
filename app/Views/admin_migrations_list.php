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

    <div class="sys-grid">
        <div class="sys-card sys-danger">
            <h2>Roll back</h2>
            <p class="note">A backup is taken automatically first. Rolling back the users table removes every account; restore with <span class="mono">php spark migrate</span> and <span class="mono">php spark db:seed UserSeeder</span>.</p>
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

        <div class="sys-card">
            <h2>Backups</h2>
            <p class="note">Stored in <span class="mono">writable/backups</span>; the newest <?= config('Puntino')->backupRetention ?: 'all' ?> are kept.</p>
            <?php if ($backups === []): ?>
                <p class="muted-cell">No backups yet.</p>
            <?php else: ?>
                <ul class="file-list">
                    <?php foreach ($backups as $b): ?>
                        <li>
                            <a href="<?= site_url('admin/migrations/backups/' . $b['file']) ?>" class="link mono"><?= esc($b['file']) ?></a>
                            <span class="muted-cell"><?= esc($b['size_human']) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </div>

    <?= view('admin_audit_history', ['history' => $history, 'title' => 'Recent migration activity', 'empty' => 'No migration actions yet.']) ?>
</section>
<?= $this->endSection() ?>
