<?php

use App\Libraries\AnalysisStats;
use App\Libraries\ExoticChances;
use App\Libraries\TicketStats;

/** The races and their tickets are loaded by public/js/tickets.js. @var bool $saving false until the race_tickets table exists */

$mark = static fn (float $chance) => round(100 * $chance) . '%';
$past = static fn (array $p) => round(100 * $p[0] / $p[1]) . '% <small class="muted-cell">' . number_format($p[0]) . ' of ' . number_format($p[1]) . '</small>';
?>
<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?>Tickets<?= $this->endSection() ?>

<?= $this->section('content') ?>
<section class="panel racing" id="tickets"
         data-feed-url="<?= esc(site_url('racing/feed'), 'attr') ?>"
         data-race-url="<?= esc(site_url('tickets/race'), 'attr') ?>"
         data-ai-ids-url="<?= esc(site_url('racing/ai-analysis/saved-ids'), 'attr') ?>"
         data-settle-url="<?= $saving ? esc(site_url('tickets/settle'), 'attr') : '' ?>"
         data-form-url="<?= esc(site_url('form-guide'), 'attr') ?>">
    <div class="panel-head db-head">
        <div>
            <p class="eyebrow">Racing · next hour</p>
            <h1 class="h-page">Quinella and trifecta tickets</h1>
        </div>
        <a class="btn-ghost btn-inline" href="<?= site_url('tickets/results') ?>">Results of saved tickets</a>
    </div>

    <p class="an-rule">Worked out from the win odds alone: no AI is used, and your tips and analyses are not changed.
        A race is <strong>strong</strong> when its best pair has at least a <?= $mark(ExoticChances::STRONG_QUINELLA) ?> chance of the quinella,
        or its best three at least <?= $mark(ExoticChances::STRONG_TRIFECTA) ?> of the trifecta in any order.
        A <strong>banker</strong> is a runner with a chance of at least <?= $mark(ExoticChances::BANKER) ?> of finishing in the first three.
        Gold runner numbers mark strong bets and bankers. Use them once the race says <strong>Ready</strong>: odds from the last two minutes are as good as the final ones, earlier odds are not.
        They hit more often than the rest, but no profit is proven.
        <strong>AI saved</strong> marks a race you have a saved AI analysis for in the form guide.</p>

    <?php if ($saving): ?>
        <p class="an-rule"><strong>Tickets and bankers are saved while this page is open</strong>, also in a background tab: each race of the types ticked below, strong or not, from the odds of its last two minutes.
            Once a race has run, its hits are counted under <a class="link" href="<?= site_url('tickets/results') ?>">Results of saved tickets</a>.</p>
    <?php else: ?>
        <div class="flash flash-error" role="alert">Tickets are not saved yet: an administrator has to run the new database migration first (System → Migrations).</div>
    <?php endif; ?>

    <div class="rc-controls db-controls">
        <div class="rc-source">
            <label for="tkBets">Trifecta bets</label>
            <select id="tkBets">
                <?php foreach (ExoticChances::TRIFECTA_BETS as $n): ?>
                    <option value="<?= $n ?>" <?= $n === max(ExoticChances::TRIFECTA_BETS) ? 'selected' : '' ?>>up to <?= $n ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div id="tkTypes" class="rc-types" role="group" aria-label="Race types">
            <?php foreach (AnalysisStats::DISCIPLINES as $key => $label): ?>
                <label><input type="checkbox" value="<?= $key ?>" checked> <?= $label ?> <span class="n" data-n="<?= $key ?>">…</span></label>
            <?php endforeach; ?>
        </div>

        <span id="tkStatus" class="rc-status">Loading…</span>
    </div>

    <div id="tkViews" class="rc-tabs" role="tablist" aria-label="Races">
        <button type="button" role="tab" data-view="strong" aria-selected="true">Strong <span class="n" data-count="strong">…</span></button>
        <button type="button" role="tab" data-view="bankers" aria-selected="false">Bankers <span class="n" data-count="bankers">…</span></button>
        <button type="button" role="tab" data-view="all" aria-selected="false">All <span class="n" data-count="all">…</span></button>
    </div>

    <div id="tkErrors" class="flash flash-error rc-error" role="alert" hidden></div>
    <div id="tkRaces" class="tk-list"><p class="rc-empty">Loading the next races…</p></div>

    <details class="rc-raw">
        <summary>How often tickets and bankers hit in past races, and what they paid</summary>
        <div class="table-wrap tk-past"><table class="table">
            <thead><tr><th>Hits</th><th class="num">Strong races</th><th class="num">All races</th></tr></thead>
            <tbody>
            <?php foreach (TicketStats::TICKETS as $ticket): ?>
                <tr>
                    <td><?= $ticket['name'] ?></td>
                    <td class="num"><?= $past($ticket['past']['strong']) ?></td>
                    <td class="num"><?= $past($ticket['past']['all']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <p class="an-sub"><?= number_format($ticket['past']['all'][1]) ?> finished races of 16 to 27 December 2026 with <?= ExoticChances::MIN_RUNNERS ?> or more runners, at their final odds.
            <b>More hits is not more profit:</b> where the tote dividends are known (1,186 races) these tickets paid back 91 to 95 cents for each $1 bet.
            In strong races it was between 82 cents and $1.11, on too few races to call that a profit.</p>
        <p class="an-sub"><b>Bankers</b> finished in the first three <?= $past(TicketStats::BANKERS_PAST) ?> of the time, in 8,157 finished races of 11 to 27 December 2026. About 2 races in 9 had one.
            Backed to win they paid back 88 cents for each $1. A place bet pays only the first two when a race has 5 to 7 runners: there 76% of them made that.</p>
    </details>
</section>

<script src="<?= asset_url('public/js/tickets.js') ?>"></script>
<?= $this->endSection() ?>
