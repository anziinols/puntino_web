<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?>Race analysis<?= $this->endSection() ?>

<?= $this->section('content') ?>
<section class="landing">
    <div class="landing-copy">
        <p class="eyebrow">Race analysis</p>
        <h1>Read the field.<br><span class="gold">Back the form.</span></h1>
        <p class="lead">
            Puntino works out each race's chances from the latest odds, builds the quinella and
            trifecta tickets most likely to hit, and compares them with the results.
        </p>

        <ul class="features">
            <li><strong>Form guides</strong> Every runner with its form, odds and result.</li>
            <li><strong>Tickets</strong> Quinellas, trifectas and bankers with their chances.</li>
            <li><strong>Predicted vs. actual</strong> See which tickets landed.</li>
        </ul>
    </div>

    <div class="login-card">
        <img src="<?= base_url('public/images/puntino_logo.jpg') ?>" alt="Puntino" class="login-logo" width="72" height="72">
        <h2>Sign in</h2>
        <p class="muted">Members only.</p>

        <?php if (session()->getFlashdata('error')): ?>
            <div class="alert" role="alert"><?= esc(session()->getFlashdata('error')) ?></div>
        <?php endif; ?>

        <form action="<?= site_url('login') ?>" method="post" novalidate>
            <?= csrf_field() ?>

            <label for="username">Username</label>
            <input type="text" id="username" name="username" value="<?= esc(old('username')) ?>"
                   autocomplete="username" autofocus required>

            <label for="password">Password</label>
            <input type="password" id="password" name="password" autocomplete="current-password" required>

            <button type="submit" class="btn-gold">Sign in</button>
        </form>

        <?php /* Shown by public/js/app.js only when the browser can install the app */ ?>
        <div class="install-app">
            <button type="button" class="btn-ghost" data-install hidden>Install the Puntino app</button>
            <p class="install-hint" data-ios-install hidden>On iPhone or iPad: tap <strong>Share</strong>, then <strong>Add to Home Screen</strong>.</p>
        </div>
    </div>
</section>
<?= $this->endSection() ?>
