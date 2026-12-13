<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?>Dashboard<?= $this->endSection() ?>

<?= $this->section('content') ?>
<section class="panel racing" id="racing"
         data-feed-url="<?= esc(site_url('racing/feed'), 'attr') ?>"
         data-form-url="<?= esc(site_url('form-guide'), 'attr') ?>"
         data-ai-saved-ids-url="<?= esc(site_url('racing/ai-analysis/saved-ids'), 'attr') ?>">
    <div class="panel-head db-head">
        <div>
            <p class="eyebrow"><span>Today's racing</span> <span id="todayLabel" class="db-date"></span></p>
            <h1 class="h-page">Welcome back, <span class="gold"><?= esc($name) ?></span>.</h1>
        </div>
    </div>

    <div class="rc-controls db-controls">
        <div class="rc-source db-source">
            <label for="apiSelect">Source</label>
            <select id="apiSelect">
                <option value="ladbrokes" selected>Ladbrokes (AU + Global)</option>
                <option value="ras">Racing and Sports (AU)</option>
                <option value="pmu">PMU (France + Global)</option>
                <option value="betfair">Betfair Exchange (Global)</option>
            </select>
            <button type="button" id="fetchBtn" class="btn-gold btn-inline db-fetch">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 11a8 8 0 1 0-2.3 5.7M20 4v7h-7"/></svg>
                <span>Fetch<span class="db-fetch-long"> data</span></span>
            </button>
        </div>

        <input id="filter" type="search" class="rc-filter db-filter" placeholder="Filter by course or country…" aria-label="Filter by course or country" hidden>

        <div id="typeFilter" class="rc-types" role="group" aria-label="Race types" hidden>
            <label><input type="checkbox" value="T" checked> Thoroughbred <span class="n" data-n="T"></span></label>
            <label><input type="checkbox" value="G" checked> Greyhound <span class="n" data-n="G"></span></label>
            <label><input type="checkbox" value="H" checked> Harness <span class="n" data-n="H"></span></label>
        </div>

        <span id="status" class="rc-status">Ready</span>
    </div>

    <div id="viewTabs" class="rc-tabs" role="tablist" aria-label="Races" hidden>
        <button type="button" role="tab" data-view="upcoming" aria-selected="true">Upcoming <span class="n" data-count="upcoming"></span></button>
        <button type="button" role="tab" data-view="results" aria-selected="false">Results <span class="n" data-count="results"></span></button>
    </div>

    <div id="results" class="rc-results">
        <p class="rc-empty">Choose a source and press <strong>Fetch data</strong> to load today's meetings.</p>
    </div>

    <details class="rc-raw">
        <summary>Show raw JSON</summary>
        <pre id="raw">No data yet.</pre>
    </details>
</section>

<script src="<?= asset_url('public/js/racing_dashboard.js') ?>"></script>
<?= $this->endSection() ?>
