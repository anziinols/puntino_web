<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?><?= esc($feature['label']) ?> · AI<?= $this->endSection() ?>

<?= $this->section('content') ?>
<section class="panel">
    <a href="<?= site_url('admin/ai') ?>" class="btn-back">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 5l-7 7 7 7"/></svg>
        <span>Back to AI management</span>
    </a>
    <div class="panel-head">
        <div>
            <p class="eyebrow">AI feature</p>
            <h1 class="h-page"><?= esc($feature['label']) ?></h1>
        </div>
    </div>
    <p class="lead-sm"><?= esc($feature['description']) ?></p>

    <div class="sys-grid">
        <div class="sys-card">
            <dl class="kv">
                <dt>Used in</dt><dd><?= esc($feature['where'] ?? '—') ?></dd>
                <dt>Model</dt>
                <dd>
                    <span class="mono"><?= esc($model ?? 'not set') ?></span>
                    · <a href="<?= site_url('admin/ai') ?>#model-<?= esc($key, 'attr') ?>" class="link">change</a>
                </dd>
                <dt>Prompt</dt><dd><?= $settings['customPrompt'] ? 'Custom' : 'Default' ?><?= $settings['updatedAt'] ? ' · saved ' . esc(date('d M Y, H:i', strtotime($settings['updatedAt']))) : '' ?></dd>
                <dt>Context files</dt><dd><?= count($files) ?> of <?= $config->contextMaxFiles ?></dd>
            </dl>
        </div>
        <div class="sys-card">
            <h2>How it works</h2>
            <?php if (($feature['type'] ?? '') === 'decision'): ?>
                <p class="note">
                    This feature uses a <strong>decision model</strong> (such as TypeSafe Jev) through OpenRouter's Decisions API.
                    After each post-race review, your prompt plus one recommendation becomes a question for each of the review's recommendations;
                    the review (summary, what went wrong, recommendations) is sent as the state. The model returns a probability for each
                    mistake category (plus "other"), never text, so you don't need to describe the output. A recommendation is counted in
                    its category when the model is at least <?= (int) round($config->reviewTriggerMinConfidence * 100) ?>% sure.
                    When one category reaches <?= (int) $config->reviewTriggerMin ?> reviews since the current guidelines, a background run
                    (<code>php spark reviews:auto</code>) reviews the other resulted races and updates the guidelines to address it.
                    Counts and status are on <a href="<?= site_url('admin/guidelines') ?>">Guidelines</a>.
                </p>
            <?php elseif ($key === \App\Libraries\ReviewAnalysisService::FEATURE): ?>
                <p class="note">
                    "Analyse reviews" on <a class="link" href="<?= site_url('admin/guidelines') ?>">Racing → Guidelines</a> sends your prompt, the post-race reviews you choose,
                    the performance stats the system measures and the current guidelines (for information). It returns an assessment and suggested updates and fixes,
                    shown on that page. Nothing is changed by it: updating the guidelines is a separate feature with its own button.
                </p>
            <?php else: ?>
                <p class="note">
                    Each request sends your prompt as the model's instructions, then the race data from the page,
                    then every context file below. Puntino adds a fixed reply format after your prompt so the tips can be displayed;
                    you don't need to describe the output.
                </p>
            <?php endif; ?>
        </div>
    </div>

    <?= $this->include('admin_ai_settings_cards') ?>
</section>
<?= $this->endSection() ?>
