<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?>Edit user<?= $this->endSection() ?>

<?= $this->section('content') ?>
<?php $errors = session()->getFlashdata('errors') ?? []; ?>
<section class="panel panel-narrow">
    <a href="<?= site_url('admin/users') ?>" class="btn-back">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 5l-7 7 7 7"/></svg>
        <span>Back to users</span>
    </a>
    <h1 class="h-page">Edit user</h1>

    <form action="<?= site_url('admin/users/' . $user['id']) ?>" method="post" class="form-card" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="_method" value="PUT">

        <div class="field">
            <label for="name">Full name</label>
            <input type="text" id="name" name="name" value="<?= esc(old('name', $user['name'])) ?>" required>
            <?php if (isset($errors['name'])): ?><p class="field-error"><?= esc($errors['name']) ?></p><?php endif; ?>
        </div>

        <div class="field">
            <label for="username">Username</label>
            <input type="text" id="username" name="username" value="<?= esc(old('username', $user['username'])) ?>" autocomplete="off" required>
            <?php if (isset($errors['username'])): ?><p class="field-error"><?= esc($errors['username']) ?></p><?php endif; ?>
        </div>

        <div class="field-row">
            <div class="field">
                <label for="role">Role</label>
                <select id="role" name="role" <?= $isSelf ? 'disabled' : '' ?>>
                    <?php foreach ($roles as $value => $label): ?>
                        <option value="<?= esc($value) ?>" <?= old('role', $user['role']) === $value ? 'selected' : '' ?>><?= esc($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if ($isSelf): ?>
                    <input type="hidden" name="role" value="<?= esc($user['role']) ?>">
                <?php endif; ?>
                <?php if (isset($errors['role'])): ?><p class="field-error"><?= esc($errors['role']) ?></p><?php endif; ?>
            </div>

            <div class="field field-check">
                <label><input type="checkbox" name="is_active" value="1" <?= old('is_active', $user['is_active']) ? 'checked' : '' ?> <?= $isSelf ? 'disabled' : '' ?>> Active</label>
            </div>
        </div>
        <?php if ($isSelf): ?>
            <p class="hint">You can't change your own role or status.</p>
        <?php endif; ?>

        <div class="field-row">
            <div class="field">
                <label for="password">New password</label>
                <input type="password" id="password" name="password" autocomplete="new-password" placeholder="Leave blank to keep">
                <?php if (isset($errors['password'])): ?><p class="field-error"><?= esc($errors['password']) ?></p><?php endif; ?>
            </div>
            <div class="field">
                <label for="password_confirm">Confirm new password</label>
                <input type="password" id="password_confirm" name="password_confirm" autocomplete="new-password">
                <?php if (isset($errors['password_confirm'])): ?><p class="field-error"><?= esc($errors['password_confirm']) ?></p><?php endif; ?>
            </div>
        </div>

        <div class="form-actions">
            <a href="<?= site_url('admin/users') ?>" class="link">Cancel</a>
            <button type="submit" class="btn-gold btn-inline">Save changes</button>
        </div>
    </form>
</section>
<?= $this->endSection() ?>
