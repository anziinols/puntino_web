<?php

use App\Libraries\ExoticChances;
use App\Libraries\TicketStats;

/**
 * The dashboard: the next race of every meeting, each of which opens its form guide with the tickets, and under the Results tab the
 * saved races. Both lists are loaded by public/js/tickets.js.
 *
 * @var string  $name    the signed-in user
 * @var bool    $saving  false until the race_tickets table exists
 * @var bool    $watched the background check is running (php spark tickets:watch)
 * @var ?string $pushKey the server's key for notifications; '' = their tables do not exist yet, null = paused, or it cannot send any
 */
?>
<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?>Dashboard<?= $this->endSection() ?>

<?= $this->section('content') ?>
<section class="panel racing" id="tickets"
         data-feed-url="<?= esc(site_url('racing/feed'), 'attr') ?>"
         data-form-url="<?= esc(site_url('form-guide'), 'attr') ?>"
         data-race-url="<?= esc(site_url('tickets/race'), 'attr') ?>"
         data-saved-url="<?= esc(site_url('tickets/saved'), 'attr') ?>"
         data-settle-url="<?= $saving ? esc(site_url('tickets/settle'), 'attr') : '' ?>">
    <div class="panel-head db-head">
        <div>
            <p class="eyebrow">Racing <span class="db-date">· within 12 h of now</span></p>
            <h1 class="h-page">Welcome back, <span class="gold"><?= esc($name) ?></span>.</h1>
        </div>
        <a class="btn-ghost btn-inline" href="<?= site_url('analysis') ?>" data-analysis="<?= esc(site_url('analysis'), 'attr') ?>">Analysis</a>
    </div>

    <?php if (! $saving): ?>
        <div class="flash flash-error" role="alert">Tickets are not saved yet: an administrator has to run the new database migration first (System → Migrations).</div>
    <?php endif; ?>

    <?php if ($pushKey === ''): ?>
        <div class="flash flash-error" role="alert">Notifications are not available yet: an administrator has to run the new database migration first (System → Migrations).</div>
    <?php elseif ($pushKey !== null): ?>
        <div id="tkAlerts" class="tk-alerts" data-url="<?= esc(site_url('tickets/alerts'), 'attr') ?>" data-key="<?= esc($pushKey, 'attr') ?>"<?= $watched ? ' data-watched' : '' ?>>
            <div>
                <strong>Notifications on this device</strong>
                <p data-alerts-text role="status">Checking…</p>
            </div>
            <button type="button" class="btn-ghost" data-alerts-test hidden>Send a test</button>
            <button type="button" class="btn-gold btn-inline" data-alerts-toggle hidden>Turn on</button>
        </div>
    <?php endif; ?>

    <div class="rc-controls db-controls">
        <button type="button" id="tkRefresh" class="btn-gold btn-inline db-fetch">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 11a8 8 0 1 0-2.3 5.7M20 4v7h-7"/></svg>
            <span>Refresh<span class="db-fetch-long"> races</span></span>
        </button>

        <input id="tkFilter" type="search" class="rc-filter db-filter" placeholder="Filter by course or country…" aria-label="Filter by course or country">

        <div id="tkTypes" class="rc-types" role="group" aria-label="Race types">
            <?php foreach (TicketStats::DISCIPLINES as $key => $label): ?>
                <label><input type="checkbox" value="<?= $key ?>" checked> <?= $label ?> <span class="n" data-n="<?= $key ?>">…</span></label>
            <?php endforeach; ?>
        </div>

        <span id="tkStatus" class="rc-status">Loading…</span>
        <?= view('tickets_choices') ?>
    </div>

    <div id="tkViews" class="rc-tabs" role="tablist" aria-label="Races">
        <button type="button" role="tab" data-view="all" aria-selected="true">All <span class="n" data-count="all">…</span></button>
        <button type="button" role="tab" data-view="strong" aria-selected="false">Strong <span class="n" data-count="strong">…</span></button>
        <button type="button" role="tab" data-view="first3" aria-selected="false">First 3 <span class="n" data-count="first3">…</span></button>
        <button type="button" role="tab" data-view="bankers" aria-selected="false">Bankers <span class="n" data-count="bankers">…</span></button>
        <button type="button" role="tab" data-view="results" aria-selected="false">Results</button>
    </div>

    <div id="tkErrors" class="flash flash-error rc-error" role="alert" hidden></div>
    <div id="tkRaces">
        <h2 class="rc-title">Next races <span class="rc-count" id="tkShown"></span></h2>
        <div class="table-wrap rc-wrap" id="tkTable" hidden><table class="table rc-table">
            <thead><tr><th>Type</th><th>Country</th><th>Course</th><th class="num">Next race</th><th class="num">Starts in</th><th>Status</th><th><span class="sr-only">Form guide</span></th></tr></thead>
            <tbody id="tkRows"></tbody>
        </table></div>
        <p id="tkEmpty" class="rc-empty">Loading the next races…</p>
        <p class="an-sub rc-legend">Open a race for its form guide with the tickets.
            <b>Strong</b> = its quinella or trifecta is likely enough by your ticket choices, <b>First 3</b> = so is the chance that our 3 likeliest runners all finish in the first three,
            <b>Banker</b> = a runner with at least <?= round(100 * ExoticChances::BANKER) ?>% to finish in the first three. The odds are read again until the start: use the marks once the race says <b>Ready</b>.
            <?php if ($saving): ?><?= $watched ? 'Every race is saved with its tickets in the background, also when this page is closed.' : 'The background check is not running: races are saved with their tickets only while this page is open.' ?><?php endif; ?></p>
    </div>

    <div id="tkResults" hidden>
        <div class="rc-controls an-filters">
            <label class="an-field" id="tkSavedRaces"><span class="an-label">Races</span>
                <select name="races">
                    <option value="strong">Strong races</option>
                    <option value="all">All races</option>
                </select>
            </label>
            <label class="an-field"><span class="an-label">From</span>
                <input type="date" name="from" class="rc-input">
            </label>
            <label class="an-field"><span class="an-label">To</span>
                <input type="date" name="to" class="rc-input">
            </label>
        </div>
        <div id="tkSaved" class="tk-saved"></div>
    </div>
</section>

<script src="<?= asset_url('public/js/race_tickets.js') ?>"></script>
<script src="<?= asset_url('public/js/tickets.js') ?>"></script>
<script src="<?= asset_url('public/js/ticket_alerts.js') ?>"></script>
<?= $this->endSection() ?>
