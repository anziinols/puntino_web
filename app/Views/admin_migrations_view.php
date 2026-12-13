<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?><?= esc($migration['class']) ?><?= $this->endSection() ?>

<?= $this->section('content') ?>
<section class="panel">
    <a href="<?= site_url('admin/migrations') ?>" class="btn-back">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 5l-7 7 7 7"/></svg>
        <span>Back to migrations</span>
    </a>
    <h1 class="h-page"><?= esc($migration['class']) ?></h1>

    <div class="sys-grid">
        <div class="sys-card">
            <dl class="kv">
                <dt>File</dt><dd class="mono"><?= esc($migration['file']) ?></dd>
                <dt>Version</dt><dd class="mono"><?= esc($migration['version']) ?></dd>
                <dt>Status</dt><dd><span class="badge badge-<?= $migration['status'] ?>"><?= ucfirst($migration['status']) ?></span></dd>
                <dt>Batch</dt><dd><?= $migration['batch'] ?? '—' ?></dd>
                <dt>Applied at</dt><dd><?= esc($migration['applied_at'] ?? '—') ?></dd>
            </dl>
        </div>

        <div class="sys-card <?= $migration['status'] === 'applied' ? 'sys-danger' : '' ?>">
            <?php if ($migration['status'] === 'applied'): ?>
                <h2>Roll back this migration</h2>
                <p class="note">Runs its <span class="mono">down()</span> method. A backup is taken first.</p>
                <form action="<?= site_url('admin/migrations/rollback-single') ?>" method="post" class="sys-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="file" value="<?= esc($migration['file']) ?>">
                    <label>Type ROLLBACK
                        <input type="text" name="confirm" class="sys-input" required pattern="ROLLBACK" autocomplete="off">
                    </label>
                    <button type="submit" class="btn-danger">Roll back</button>
                </form>
            <?php else: ?>
                <h2>Pending</h2>
                <p class="note">This migration has not run yet.</p>
                <form action="<?= site_url('admin/migrations/migrate-single') ?>" method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="file" value="<?= esc($migration['file']) ?>">
                    <button type="submit" class="btn-gold btn-inline">Run this migration</button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <div class="code-view"><?= $source /* highlight_file() output: trusted, admin-only PHP source */ ?></div>
</section>
<?= $this->endSection() ?>
