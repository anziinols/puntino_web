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
            <?php elseif ($key === \App\Libraries\ChecklistService::BUILDER): ?>
                <p class="note">
                    "Generate checklist" analyses all the race and guideline data. The system measures which signals won more or less often than the market
                    expected over every resulted race, and how each guideline did; the model gets those figures, notes from the post-race reviews, the current
                    checklist with its results, your prompt and your additional context. It returns a complete checklist to check below: nothing changes until you save it.
                    Each save is a new version. The checklist is scored on <a class="link" href="<?= site_url('checklist') ?>">Racing → Checklist</a> by
                    <a class="link" href="<?= site_url('admin/ai/features/' . \App\Libraries\ChecklistService::SCORING) ?>">Checklist scoring</a>.
                </p>
            <?php elseif ($key === \App\Libraries\ChecklistService::SCORING): ?>
                <p class="note">
                    "Score checklist" on <a class="link" href="<?= site_url('checklist') ?>">Racing → Checklist</a> sends your prompt, the race data and the checklist items
                    that apply to the race. The model only picks a point level and a short reason per runner and item; the system checks the conditions,
                    asks a second time for items that depend on another item's score, and adds up the totals. Results never reach the race analysis or tips.
                </p>
            <?php elseif ($key === \App\Libraries\OwnViewService::FEATURE): ?>
                <p class="note">
                    After each AI analysis of a race that has not started, the form guide asks for this view in a second request, so it adds about the cost of
                    another analysis; switch it off here to stop that. It sends your prompt and the race data with all odds, price moves, tipster tips and the
                    race preview removed. Its picks are ranked from its own win chances. The results are compared on
                    <a class="link" href="<?= site_url('own-view') ?>">Racing → Own view</a> and never reach the race analysis or tips.
                    For a fair comparison, use the same model as Race analysis &amp; tips.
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

    <?php if ($key === \App\Libraries\ChecklistService::BUILDER): ?>
        <?= $this->include('admin_ai_checklist_card') ?>
    <?php endif; ?>

    <?= $this->include('admin_ai_settings_cards') ?>
</section>
<?= $this->endSection() ?>
