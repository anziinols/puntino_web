<?php
helper('main_menu');
$signedIn = (bool) session()->get('user_id');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="<?= csrf_header() ?>" content="<?= csrf_hash() ?>">
    <title><?= $this->renderSection('title') ?> · Puntino</title>
    <link rel="icon" type="image/jpeg" href="<?= base_url('public/images/puntino_logo.jpg') ?>">
    <?php /* Installable app (PWA). The manifest and service worker sit at the app root, not under public/,
             so the worker's scope covers every page; public/sw.js caches nothing. */ ?>
    <link rel="manifest" href="<?= base_url('manifest.json') ?>">
    <meta name="theme-color" content="#063D22">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="Puntino">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <link rel="apple-touch-icon" href="<?= base_url('public/images/icons/apple-touch-icon.png') ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@500;600;700;800&family=Manrope:wght@400;500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= asset_url('public/css/puntino.css') ?>">
    <?php /* In <head>, outside the <body> it swaps, so it is loaded once per real page load.
             Not deferred: page scripts in the body call window.Puntino while they load. */ ?>
    <script src="<?= asset_url('public/js/app.js') ?>"></script>
    <script src="<?= asset_url('public/js/notifications.js') ?>"></script>
</head>
<body class="<?= $signedIn ? 'has-sidebar' : '' ?>">
<?php if ($signedIn): ?>
    <aside class="sidebar" id="sidebar">
        <a href="<?= site_url('dashboard') ?>" class="brand">
            <img src="<?= base_url('public/images/puntino_logo.jpg') ?>" alt="" width="36" height="36">
            <span>PUNTINO</span>
        </a>

        <?= renderMainMenu() ?>

        <form action="<?= site_url('logout') ?>" method="post" class="sidebar-user">
            <?= csrf_field() ?>
            <a href="<?= site_url('profile') ?>" class="user-link<?= uri_string() === 'profile' ? ' active' : '' ?>" title="My profile">
                <span class="avatar"><?= esc(mb_strtoupper(mb_substr((string) session()->get('name'), 0, 1))) ?></span>
                <span class="user-name"><?= esc(session()->get('name')) ?></span>
            </a>
            <button type="submit" class="btn-ghost">Sign out</button>
        </form>
    </aside>

    <!-- Placed after the sidebar so CSS sibling selectors can react to it -->
    <header class="appbar">
        <button type="button" class="sidebar-toggle" aria-controls="sidebar" aria-expanded="false" aria-label="Open menu">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
        </button>
        <a href="<?= site_url('dashboard') ?>" class="brand">
            <img src="<?= base_url('public/images/puntino_logo.jpg') ?>" alt="" width="30" height="30">
            <span>PUNTINO</span>
        </a>
        <div class="bell" id="bell" data-url="<?= esc(site_url('notifications'), 'attr') ?>">
            <button type="button" class="bell-btn" aria-label="Notifications" aria-expanded="false" aria-controls="bellPanel">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 16V11a6 6 0 0 1 12 0v5l2 2H4z"/><path d="M10 21h4"/></svg>
                <span class="bell-count" hidden></span>
            </button>
            <div class="bell-panel" id="bellPanel" hidden>
                <div class="bell-head"><h2>Notifications</h2><button type="button" class="bell-read" data-read-all hidden>Mark all read</button></div>
                <ul class="bell-list"><li class="bell-empty">Loading…</li></ul>
            </div>
        </div>
    </header>
    <script>Puntino.bell.mount();</script>
    <div class="sidebar-backdrop" aria-hidden="true"></div>
<?php else: ?>
    <header class="topbar">
        <a href="<?= site_url('/') ?>" class="brand">
            <img src="<?= base_url('public/images/puntino_logo.jpg') ?>" alt="" width="36" height="36">
            <span>PUNTINO</span>
        </a>
    </header>
<?php endif; ?>

    <div class="shell">
        <main class="page">
            <?php if ($signedIn): // landing page shows its own errors inside the sign-in card ?>
                <?php foreach (['success', 'error'] as $type): ?>
                    <?php if ($msg = session()->getFlashdata($type)): ?>
                        <div class="flash flash-<?= $type ?>" role="<?= $type === 'error' ? 'alert' : 'status' ?>"><?= esc($msg) ?></div>
                    <?php endif; ?>
                <?php endforeach; ?>
            <?php endif; ?>
            <?= $this->renderSection('content') ?>
        </main>

        <div class="checker" aria-hidden="true"></div>
        <footer class="footer">&copy; <?= date('Y') ?> Puntino</footer>
    </div>

<?php if ($signedIn): ?>
    <?= $this->include('templates/chat_widget') ?>
    <script>
        // Mobile: slide the sidebar in and out.
        (() => {
            const toggle = document.querySelector('.sidebar-toggle');
            const setOpen = (open) => {
                document.body.classList.toggle('sidebar-open', open);
                toggle.setAttribute('aria-expanded', String(open));
                toggle.setAttribute('aria-label', open ? 'Close menu' : 'Open menu');
            };
            toggle.addEventListener('click', () => setOpen(!document.body.classList.contains('sidebar-open')));
            document.querySelector('.sidebar-backdrop').addEventListener('click', () => setOpen(false));
            document.addEventListener('keydown', (e) => { if (e.key === 'Escape') setOpen(false); });
        })();
    </script>
<?php endif; ?>
</body>
</html>
