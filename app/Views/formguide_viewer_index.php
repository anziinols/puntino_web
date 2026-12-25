<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?>Form guide<?= $this->endSection() ?>

<?= $this->section('content') ?>
<section class="panel racing fg" id="formGuide"
         data-feed-url="<?= esc(site_url('racing/feed'), 'attr') ?>"
         data-ai-url="<?= esc(site_url('racing/ai-analysis'), 'attr') ?>"
         data-ai-save-url="<?= esc(site_url('racing/ai-analysis/save'), 'attr') ?>"
         data-ai-saved-url="<?= esc(site_url('racing/ai-analysis/saved'), 'attr') ?>"
         data-ai-reason="<?= esc($aiReason ?? '', 'attr') ?>"
         data-ai-merge-url="<?= esc(site_url('racing/ai-analysis/merge'), 'attr') ?>"
         data-ai-merge-reason="<?= esc($mergeReason ?? '', 'attr') ?>"
         data-ai-review-url="<?= esc(site_url('racing/ai-analysis/review'), 'attr') ?>"
         data-ai-review-reason="<?= esc($reviewReason ?? '', 'attr') ?>">

    <a href="<?= site_url('dashboard') ?>" class="btn-back">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 5l-7 7 7 7"/></svg>
        <span>Back to today's racing</span>
    </a>
    <div class="panel-head fg-head">
        <div>
            <p class="eyebrow">Form guide</p>
            <h1 class="h-page">Read the form</h1>
        </div>
    </div>

    <div class="rc-controls fg-controls">
        <?php /* Opened from a dashboard record the date and type are fixed: keep the inputs for the script but hide them */ ?>
        <div class="fg-source-inputs"<?= $fromRecord ? ' hidden' : '' ?>>
            <input id="date" type="date" class="rc-input" title="Race date">
            <select id="category" title="Race type">
                <option value="T">Thoroughbred</option>
                <option value="H">Harness</option>
                <option value="G">Greyhound</option>
            </select>
        </div>
        <?php if ($fromRecord): ?>
            <span id="sourceSummary" class="fg-source-summary"></span>
        <?php endif; ?>
        <select id="meeting" class="fg-meeting" disabled><option>Loading meetings…</option></select>
        <button type="button" id="reloadBtn" class="btn-ghost" title="Reload meetings">↻ Refresh</button>
        <span id="status" class="rc-status">Loading…</span>
    </div>

    <p id="sourceNote" class="fg-note"></p>
    <div id="content"><p class="rc-empty">Select a meeting to view its form guide.</p></div>

    <?php /* Floating buttons, shown by form_guide.js when they have somewhere to go */ ?>
    <div class="fg-jump">
        <button type="button" id="toReview" class="fg-jump-btn fg-jump-review" title="Go to the analysis review" hidden>
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M6 13l6 6 6-6"/></svg><span>Review</span>
        </button>
        <button type="button" id="toTop" class="fg-jump-btn" title="Back to the top" aria-label="Back to the top" hidden>
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 19V5M6 11l6-6 6 6"/></svg>
        </button>
    </div>
</section>

<script src="<?= asset_url('public/js/form_guide.js') ?>"></script>
<?= $this->endSection() ?>
