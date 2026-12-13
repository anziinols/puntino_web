<?php helper('main_menu'); ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="<?= csrf_header() ?>" content="<?= csrf_hash() ?>">
    <title><?= $this->renderSection('title') ?> · Puntino</title>
    <link rel="icon" type="image/jpeg" href="<?= base_url('public/images/puntino_logo.jpg') ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@500;600;700;800&family=Manrope:wght@400;500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= base_url('public/css/puntino.css') ?>">
</head>
<body>
    <header class="topbar">
        <a href="<?= site_url('/') ?>" class="brand">
            <img src="<?= base_url('public/images/puntino_logo.jpg') ?>" alt="" width="36" height="36">
            <span>PUNTINO</span>
        </a>

        <?php if (session()->get('user_id')): ?>
            <?= renderMainMenu() ?>
            <form action="<?= site_url('logout') ?>" method="post" class="topbar-user">
                <?= csrf_field() ?>
                <a href="<?= site_url('profile') ?>" class="user-link<?= uri_string() === 'profile' ? ' active' : '' ?>" title="My profile">
                    <span class="avatar"><?= esc(mb_strtoupper(mb_substr((string) session()->get('name'), 0, 1))) ?></span>
                    <?= esc(session()->get('name')) ?>
                </a>
                <button type="submit" class="btn-ghost">Sign out</button>
            </form>
        <?php endif; ?>
    </header>

    <main class="page">
        <?php if (session()->get('user_id')): // landing page shows its own errors inside the sign-in card ?>
            <?php foreach (['success', 'error'] as $type): ?>
                <?php if ($msg = session()->getFlashdata($type)): ?>
                    <div class="flash flash-<?= $type ?>" role="status"><?= esc($msg) ?></div>
                <?php endif; ?>
            <?php endforeach; ?>
        <?php endif; ?>
        <?= $this->renderSection('content') ?>
    </main>

    <div class="checker" aria-hidden="true"></div>
    <footer class="footer">&copy; <?= date('Y') ?> Puntino</footer>
</body>
</html>
