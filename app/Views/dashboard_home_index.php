<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?>Dashboard<?= $this->endSection() ?>

<?= $this->section('content') ?>
<section class="dashboard">
    <p class="eyebrow">Dashboard</p>
    <h1>Welcome back, <span class="gold"><?= esc($name) ?></span>.</h1>
    <p class="lead">You're signed in. Race data and analysis tools will appear here.</p>
</section>
<?= $this->endSection() ?>
