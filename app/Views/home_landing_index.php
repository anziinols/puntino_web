<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?>Race analysis<?= $this->endSection() ?>

<?= $this->section('content') ?>
<section class="landing">
    <div class="landing-copy">
        <p class="eyebrow">Race analysis</p>
        <h1>Read the field.<br><span class="gold">Back the form.</span></h1>
        <p class="lead">
            Puntino keeps every race you've studied, compares our predictions with the results,
            and uses what it learns to improve the method.
        </p>

        <ul class="features">
            <li><strong>Past races</strong> Previous results, always at hand.</li>
            <li><strong>Analysis on record</strong> Every study is kept, nothing lost.</li>
            <li><strong>Predicted vs. actual</strong> See where the picks landed.</li>
            <li><strong>Always refining</strong> The protocol improves race by race.</li>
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
