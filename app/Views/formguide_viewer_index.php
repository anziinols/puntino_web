<?php

/**
 * The form guide of a race with its tickets. Opened from the dashboard or its Results tab with ?date=&category=&meeting=&race=;
 * everything on it is loaded by public/js/form_guide.js, which reads those. The AI chat is part of it, saved with the race.
 */
?>
<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?>Form guide<?= $this->endSection() ?>

<?= $this->section('content') ?>
<section class="panel racing fg" id="formGuide"
         data-feed-url="<?= esc(site_url('racing/feed'), 'attr') ?>"
         data-race-url="<?= esc(site_url('tickets/race'), 'attr') ?>">

    <a href="<?= site_url('dashboard') ?>" class="btn-back">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 5l-7 7 7 7"/></svg>
        <span>Back to the races</span>
    </a>
    <div class="panel-head fg-head">
        <div>
            <p class="eyebrow">Form guide <span id="fgDay" class="db-date"></span></p>
            <h1 class="h-page" id="fgMeeting">Loading…</h1>
        </div>
    </div>

    <div class="rc-controls fg-controls">
        <select id="fgMeetings" class="fg-meeting" aria-label="Another meeting of the day" disabled><option>Loading meetings…</option></select>
        <button type="button" id="fgRefresh" class="btn-ghost">↻ Refresh</button>
        <button type="button" id="fgCopy" class="btn-ghost" title="Copy everything about this race as text" disabled>Copy all</button>
        <span id="fgStatus" class="rc-status">Loading…</span>
        <?= view('tickets_choices') ?>
    </div>

    <div id="fgRaces" class="fg-races"></div>

    <?php /* Each part is drawn again only when something in it changed */ ?>
    <div id="fgRace"><p class="rc-empty">Loading the form guide…</p></div>
    <div id="fgResult"></div>
    <div id="fgTickets"></div>
    <div id="fgAi"></div>
    <div id="fgRunners"></div>

    <?php /* The panel of templates/chat_widget.php, put here by chat.js while it is not opened beside the page */ ?>
    <section id="chatDock" class="chat-dock" data-chat-ignore>
        <p class="rc-empty">The chat about this race is open beside the page. Close it there to have it here again.</p>
    </section>

    <?= view('tickets_reading_guide') ?>

    <?php /* Floating button, shown by form_guide.js once the top is out of view */ ?>
    <div class="fg-jump">
        <button type="button" id="toTop" class="fg-jump-btn" title="Back to the top" aria-label="Back to the top" hidden>
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 19V5M6 11l6-6 6 6"/></svg>
        </button>
    </div>
</section>

<script src="<?= asset_url('public/js/race_tickets.js') ?>"></script>
<script src="<?= asset_url('public/js/form_guide.js') ?>"></script>
<?= $this->endSection() ?>
