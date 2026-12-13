<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?>My profile<?= $this->endSection() ?>

<?= $this->section('content') ?>
<?php
$profileErrors  = session()->getFlashdata('profile_errors') ?? [];
$passwordErrors = session()->getFlashdata('password_errors') ?? [];
?>
<section class="panel panel-narrow">
    <p class="eyebrow">Account</p>
    <h1 class="h-page">My profile</h1>

    <div class="profile-summary">
        <span class="avatar avatar-lg"><?= esc(mb_strtoupper(mb_substr($user['name'] ?: $user['username'], 0, 1))) ?></span>
        <div>
            <strong><?= esc($user['name'] ?: $user['username']) ?></strong>
            <span class="badge badge-<?= esc($user['role'], 'attr') ?>"><?= esc($roles[$user['role']] ?? $user['role']) ?></span>
            <p class="muted-cell">
                Member since <?= esc(date('d M Y', strtotime($user['created_at']))) ?>
                <?php if ($user['last_login_at']): ?> · Last sign-in <?= esc(date('d M Y, H:i', strtotime($user['last_login_at']))) ?><?php endif; ?>
            </p>
        </div>
    </div>

    <!-- Details -->
    <form action="<?= site_url('profile') ?>" method="post" class="form-card form-stack" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="_method" value="PUT">
        <h2 class="form-title">Details</h2>

        <div class="field">
            <label for="name">Full name</label>
            <input type="text" id="name" name="name" value="<?= esc(old('name', $user['name'])) ?>" required>
            <?php if (isset($profileErrors['name'])): ?><p class="field-error"><?= esc($profileErrors['name']) ?></p><?php endif; ?>
        </div>

        <div class="field">
            <label for="username">Username</label>
            <input type="text" id="username" name="username" value="<?= esc(old('username', $user['username'])) ?>" autocomplete="username" required>
            <?php if (isset($profileErrors['username'])): ?><p class="field-error"><?= esc($profileErrors['username']) ?></p><?php endif; ?>
        </div>

        <div class="form-actions">
            <button type="submit" class="btn-gold btn-inline">Save details</button>
        </div>
    </form>

    <!-- Change password -->
    <form action="<?= site_url('profile/password') ?>" method="post" class="form-card" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="_method" value="PUT">
        <h2 class="form-title">Change password</h2>

        <div class="field">
            <label for="current_password">Current password</label>
            <input type="password" id="current_password" name="current_password" autocomplete="current-password" required>
            <?php if (isset($passwordErrors['current_password'])): ?><p class="field-error"><?= esc($passwordErrors['current_password']) ?></p><?php endif; ?>
        </div>

        <div class="field-row">
            <div class="field">
                <label for="new_password">New password</label>
                <input type="password" id="new_password" name="new_password" autocomplete="new-password" required>
                <?php if (isset($passwordErrors['new_password'])): ?><p class="field-error"><?= esc($passwordErrors['new_password']) ?></p><?php endif; ?>
            </div>
            <div class="field">
                <label for="new_password_confirm">Confirm new password</label>
                <input type="password" id="new_password_confirm" name="new_password_confirm" autocomplete="new-password" required>
                <?php if (isset($passwordErrors['new_password_confirm'])): ?><p class="field-error"><?= esc($passwordErrors['new_password_confirm']) ?></p><?php endif; ?>
            </div>
        </div>
        <p class="hint">At least 6 characters.</p>

        <div class="form-actions">
            <button type="submit" class="btn-gold btn-inline">Change password</button>
        </div>
    </form>
</section>
<?= $this->endSection() ?>
