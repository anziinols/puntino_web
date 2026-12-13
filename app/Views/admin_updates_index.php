<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?>Updates<?= $this->endSection() ?>

<?php
$expected  = $status['expectedBranch'];
$gitBroken = $status['error'] !== null;
$options   = $branches;

if ($expected !== '' && ! in_array($expected, $options, true)) {
    $options[] = $expected; // keep the saved choice selectable even if the remote list lacks it
}
?>

<?= $this->section('content') ?>
<section class="panel">
    <div class="panel-head">
        <div>
            <p class="eyebrow">System</p>
            <h1 class="h-page">Updates</h1>
        </div>
    </div>
    <p class="lead-sm">
        Pulls the latest committed code from <span class="mono"><?= esc($remote . '/' . $expected) ?></span>.
        Only fast-forward updates are applied; a database backup is taken first and pending migrations run afterwards.
    </p>

    <?php if ($gitBroken): ?>
        <div class="flash flash-error" role="alert"><?= esc($status['error']) ?></div>
    <?php endif; ?>

    <div class="sys-grid">
        <div class="sys-card">
            <h2>This install</h2>
            <dl class="kv">
                <dt>Commit</dt><dd class="mono"><?= esc($status['commit'] ?: '—') ?></dd>
                <dt>Branch</dt>
                <dd>
                    <?php if ($gitBroken): ?>—
                    <?php elseif ($status['detached']): ?>Detached HEAD
                    <?php else: ?><span class="mono"><?= esc($status['branch']) ?></span>
                    <?php endif; ?>
                </dd>
                <dt>Remote</dt><dd class="mono"><?= esc($status['remoteUrl'] ?: '—') ?></dd>
                <dt>Local edits</dt>
                <dd><?= $gitBroken ? '—' : ($status['dirty'] ? '<span class="badge badge-error">Tracked files changed</span>' : 'None') ?></dd>
            </dl>
            <form action="<?= site_url('admin/updates/check') ?>" method="post">
                <?= csrf_field() ?>
                <button type="submit" class="btn-ghost">Check for updates</button>
            </form>
        </div>

        <div class="sys-card sys-danger">
            <h2>Apply update</h2>
            <?php if (! $gitBroken && $status['detached']): ?>
                <div class="warn">This install is not on a branch (detached HEAD). Check out <span class="mono"><?= esc($expected) ?></span> first; updates are refused until then.</div>
            <?php elseif (! $gitBroken && ! $status['branchMatches']): ?>
                <div class="warn">The checkout is on <span class="mono"><?= esc($status['branch']) ?></span>, not <span class="mono"><?= esc($expected) ?></span>. Updates are refused.</div>
            <?php elseif (! $gitBroken && $status['dirty']): ?>
                <div class="warn">Tracked files have local edits on this server. Commit or discard them first; updates are refused until then.</div>
            <?php endif; ?>
            <p class="note">Backs up the database, keeps this server's <span class="mono">.env</span>, runs <span class="mono">git pull --ff-only</span>, then pending migrations. Composer packages are not installed.</p>
            <form action="<?= site_url('admin/updates/apply') ?>" method="post" class="sys-form">
                <?= csrf_field() ?>
                <label>Type UPDATE to confirm
                    <input type="text" name="confirm" class="sys-input" required pattern="UPDATE" autocomplete="off">
                </label>
                <button type="submit" class="btn-danger">Update now</button>
            </form>
        </div>
    </div>

    <div class="sys-grid">
        <div class="sys-card">
            <h2>GitHub credential</h2>
            <?php if ($credential): ?>
                <p class="note">Saved for <strong><?= esc($credential['username']) ?></strong> on <?= esc(date('d M Y, H:i', $credential['savedAt'])) ?>. The token is never shown again.</p>
            <?php else: ?>
                <p class="note">No credential is saved here. Leave this empty for a public repository, or when the server signs in with an SSH deploy key or a system credential helper.</p>
            <?php endif; ?>
            <form action="<?= site_url('admin/updates/credential') ?>" method="post" class="sys-form">
                <?= csrf_field() ?>
                <label>Username
                    <input type="text" name="username" class="sys-input" autocomplete="off" spellcheck="false" required value="<?= esc($credential['username'] ?? '') ?>">
                </label>
                <label class="grow">Token (read-only)
                    <input type="password" name="token" class="sys-input" autocomplete="new-password" spellcheck="false" placeholder="github_pat_…" required>
                </label>
                <button type="submit" class="btn-gold btn-inline"><?= $credential ? 'Replace' : 'Save' ?></button>
            </form>
            <?php if ($credential): ?>
                <form action="<?= site_url('admin/updates/credential/delete') ?>" method="post" class="btn-row" onsubmit="return confirm('Remove the saved GitHub credential?');">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn-danger">Remove credential</button>
                </form>
            <?php endif; ?>
        </div>

        <div class="sys-card">
            <h2>Repository branch</h2>
            <p class="note">
                Following <span class="mono"><?= esc($expected) ?></span>
                <?php if (! $gitBroken): ?>
                    <span class="badge badge-<?= $status['branchMatches'] ? 'success' : 'error' ?>"><?= $status['branchMatches'] ? 'checked out' : 'not checked out' ?></span>
                <?php endif; ?>
            </p>
            <form action="<?= site_url('admin/updates/branch') ?>" method="post" class="sys-form">
                <?= csrf_field() ?>
                <label class="grow">Branch
                    <?php if ($branches): ?>
                        <select name="branch" class="sys-input">
                            <?php foreach ($options as $b): ?>
                                <option value="<?= esc($b) ?>" <?= $b === $expected ? 'selected' : '' ?>><?= esc($b) ?><?= in_array($b, $branches, true) ? '' : ' (not on the remote)' ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php else: ?>
                        <input type="text" name="branch" class="sys-input mono" value="<?= esc($expected) ?>" required spellcheck="false">
                    <?php endif; ?>
                </label>
                <button type="submit" class="btn-gold btn-inline">Save branch</button>
            </form>
            <form action="<?= site_url('admin/updates/branches') ?>" method="post" class="btn-row">
                <?= csrf_field() ?>
                <button type="submit" class="btn-ghost">Load branches from the remote</button>
            </form>
        </div>
    </div>

    <?= view('admin_audit_history', ['history' => $history, 'title' => 'Recent update activity', 'empty' => 'No updates have been attempted from this page yet.']) ?>
</section>
<?= $this->endSection() ?>
