<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?>Users<?= $this->endSection() ?>

<?= $this->section('content') ?>
<section class="panel">
    <div class="panel-head">
        <div>
            <p class="eyebrow">Admin</p>
            <h1 class="h-page">Users</h1>
        </div>
        <a href="<?= site_url('admin/users/new') ?>" class="btn-gold btn-inline">Add user</a>
    </div>

    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Actions</th>
                    <th>Name</th>
                    <th>Username</th>
                    <th>Role</th>
                    <th>Status</th>
                    <th>Last sign-in</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($users as $user): ?>
                <tr>
                    <td class="actions">
                        <a href="<?= site_url('admin/users/' . $user['id'] . '/edit') ?>" class="link">Edit</a>
                        <?php if ((int) $user['id'] !== $currentUserId): ?>
                            <form action="<?= site_url('admin/users/' . $user['id']) ?>" method="post"
                                  onsubmit="return confirm('Delete user <?= esc($user['username'], 'js') ?>?');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="_method" value="DELETE">
                                <button type="submit" class="link link-danger">Delete</button>
                            </form>
                        <?php endif; ?>
                    </td>
                    <td><?= esc($user['name']) ?><?= (int) $user['id'] === $currentUserId ? ' <span class="you">you</span>' : '' ?></td>
                    <td><?= esc($user['username']) ?></td>
                    <td><span class="badge badge-<?= esc($user['role'], 'attr') ?>"><?= esc($roles[$user['role']] ?? $user['role']) ?></span></td>
                    <td><span class="status <?= $user['is_active'] ? 'is-on' : 'is-off' ?>"><?= $user['is_active'] ? 'Active' : 'Inactive' ?></span></td>
                    <td class="muted-cell"><?= $user['last_login_at'] ? esc(date('d M Y, H:i', strtotime($user['last_login_at']))) : 'Never' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?= $this->endSection() ?>
