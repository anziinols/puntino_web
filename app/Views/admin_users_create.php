<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?>Add user<?= $this->endSection() ?>

<?= $this->section('content') ?>
<?php $errors = session()->getFlashdata('errors') ?? []; ?>
<section class="panel panel-narrow">
    <a href="<?= site_url('admin/users') ?>" class="btn-back">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 5l-7 7 7 7"/></svg>
        <span>Back to users</span>
    </a>
    <h1 class="h-page">Add user</h1>

    <form action="<?= site_url('admin/users') ?>" method="post" class="form-card" novalidate>
        <?= csrf_field() ?>

        <div class="field">
            <label for="name">Full name</label>
            <input type="text" id="name" name="name" value="<?= esc(old('name')) ?>" required>
            <?php if (isset($errors['name'])): ?><p class="field-error"><?= esc($errors['name']) ?></p><?php endif; ?>
        </div>

        <div class="field">
            <label for="username">Username</label>
            <input type="text" id="username" name="username" value="<?= esc(old('username')) ?>" autocomplete="off" required>
            <?php if (isset($errors['username'])): ?><p class="field-error"><?= esc($errors['username']) ?></p><?php endif; ?>
        </div>

        <div class="field-row">
            <div class="field">
                <label for="role">Role</label>
                <select id="role" name="role">
                    <?php foreach ($roles as $value => $label): ?>
                        <option value="<?= esc($value) ?>" <?= old('role', 'user') === $value ? 'selected' : '' ?>><?= esc($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errors['role'])): ?><p class="field-error"><?= esc($errors['role']) ?></p><?php endif; ?>
            </div>

            <div class="field field-check">
                <label><input type="checkbox" name="is_active" value="1" <?= old('is_active', '1') ? 'checked' : '' ?>> Active</label>
            </div>
        </div>

        <div class="field-row">
            <div class="field">
                <label for="password">Password</label>
                <input type="password" id="password" name="password" autocomplete="new-password" required>
                <?php if (isset($errors['password'])): ?><p class="field-error"><?= esc($errors['password']) ?></p><?php endif; ?>
            </div>
            <div class="field">
                <label for="password_confirm">Confirm password</label>
                <input type="password" id="password_confirm" name="password_confirm" autocomplete="new-password" required>
                <?php if (isset($errors['password_confirm'])): ?><p class="field-error"><?= esc($errors['password_confirm']) ?></p><?php endif; ?>
            </div>
        </div>

        <div class="form-actions">
            <a href="<?= site_url('admin/users') ?>" class="link">Cancel</a>
            <button type="submit" class="btn-gold btn-inline">Create user</button>
        </div>
    </form>
</section>
<?= $this->endSection() ?>
