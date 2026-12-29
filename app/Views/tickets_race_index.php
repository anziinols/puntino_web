<?php

use App\Libraries\ExoticChances;
use App\Libraries\TicketStats;

/**
 * The dashboard. The races and their tickets, and the saved races of the Results tab, are loaded by public/js/tickets.js.
 *
 * @var string  $name    the signed-in user
 * @var bool    $saving  false until the race_tickets table exists
 * @var bool    $watched the background check is running (php spark tickets:watch)
 * @var ?string $pushKey the server's key for notifications; '' = their tables do not exist yet, null = paused, or it cannot send any
 */

// Hits in past races; no rate for a ticket that hardly ever gets that far
$past = static fn (array $p) => ($p[1] < TicketStats::MIN_RACES ? 'Too rare' : round(100 * $p[0] / $p[1]) . '%') . ' <small class="muted-cell">' . number_format($p[0]) . ' of ' . number_format($p[1]) . '</small>';
?>
<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?>Dashboard<?= $this->endSection() ?>

<?= $this->section('content') ?>
<section class="panel racing" id="tickets"
         data-feed-url="<?= esc(site_url('racing/feed'), 'attr') ?>"
         data-race-url="<?= esc(site_url('tickets/race'), 'attr') ?>"
         data-saved-url="<?= esc(site_url('tickets/saved'), 'attr') ?>"
         data-settle-url="<?= $saving ? esc(site_url('tickets/settle'), 'attr') : '' ?>">
    <div class="panel-head db-head">
        <div>
            <p class="eyebrow">Welcome back, <?= esc($name) ?></p>
            <h1 class="h-page">Quinella and trifecta tickets</h1>
        </div>
        <a class="btn-ghost btn-inline" href="<?= site_url('analysis') ?>" data-analysis="<?= esc(site_url('analysis'), 'attr') ?>">Analysis</a>
    </div>

    <p class="an-rule">The races of the next hour, worked out from the win odds alone: no AI is used.
        A ticket is <strong>strong</strong> when its own chance reaches the bar you choose. One that <strong>grows with the race</strong> is the smallest that gets there: <?= implode(' or ', ExoticChances::PAIRS) ?> pairs for the quinella, up to <?= implode(', ', array_slice(ExoticChances::TRIFECTA_BETS, 0, -1)) ?> or <?= max(ExoticChances::TRIFECTA_BETS) ?> bets for the trifecta. If none does, you see the biggest.
        A higher bar means fewer races and more hits (table at the end of the page). With <strong>All races</strong> there is no bar: every race is shown, tickets grow up to <?= ExoticChances::BAR ?>% and none is called strong.</p>
    <p class="an-rule">The <strong>first 3</strong> are our three likeliest runners. They are a hit when all 3 of them finish in the first three, in any order, and strong when the chance of that reaches a bar of its own.
        A <strong>banker</strong> is a runner with a chance of at least <?= round(100 * ExoticChances::BANKER) ?>% of finishing in the first three.
        Gold runner numbers mark strong bets and bankers. Use them once the race says <strong>Ready</strong>: odds from the last two minutes are as good as the final ones, earlier odds are not.
        They hit more often than the rest, but no profit is proven.</p>

    <p class="an-rule"><strong>On trial</strong>, from the race card on top of the odds: the <strong>fit</strong> says how well starts, placings, prize money, breaks, running style and draw back our first 3. Trust them more with a good fit and less with a poor one.
        The <strong>roughies</strong> are the two other runners with the best chance of finishing in the first three, by the odds and such signs together (the list of runners goes by the odds alone). At the same odds, trust the one with good signs more and the one with poor signs less.
        Neither changes a pick or a ticket.</p>

    <p class="an-rule">The first 3 and the roughies are <strong>our five</strong>. In nearly 1 race in 4 third place goes to another runner.
        Each race card gives the chance of that, by the odds alone, and the two runners most likely to take it. This tells well in which races it happens, but hardly who it will be.
        When the chance is high, the biggest trifecta covers third place best.</p>

    <?php if ($saving): ?>
        <p class="an-rule"><?php if ($watched): ?><strong>Tickets and bankers are saved in the background</strong>, also when this page is closed: every race, strong or not, from the odds of its last two minutes.<?php else: ?><strong>Tickets and bankers are saved while this page is open</strong>, also when it is minimised on a computer: each race of the types ticked below, strong or not, from the odds of its last two minutes. A phone stops a minimised page after a while; the background check, which works with no page open, is not running.<?php endif; ?>
            Once a race has run, its result is under the Results tab and its hits are counted under <a class="link" href="<?= site_url('analysis') ?>" data-analysis="<?= esc(site_url('analysis'), 'attr') ?>">Analysis</a>.</p>
    <?php else: ?>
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
        <?php /* The tickets by their keys in TicketStats::TICKETS; data-sizes = the sizes tickets.js chooses from */ ?>
        <div class="rc-source">
            <label for="tkQuinella">Quinella</label>
            <select id="tkQuinella">
                <option value="qgrow" data-sizes="<?= implode(',', ExoticChances::PAIRS) ?>" selected>Grows with the race</option>
                <?php foreach (ExoticChances::PAIRS as $n): ?>
                    <option value="q<?= $n ?>" data-sizes="<?= $n ?>"><?= $n ?> pairs</option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="rc-source">
            <label for="tkTrifecta">Trifecta</label>
            <select id="tkTrifecta">
                <option value="tgrow" data-sizes="<?= implode(',', ExoticChances::TRIFECTA_BETS) ?>" selected>Grows with the race</option>
                <option value="all" data-sizes="<?= implode(',', ExoticChances::TRIFECTA_BETS) ?>">All sizes</option>
                <?php foreach (ExoticChances::TRIFECTA_BETS as $n): ?>
                    <option value="t<?= $n ?>" data-sizes="<?= $n ?>">up to <?= $n ?> bets</option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="rc-source">
            <label for="tkBar">Strong from</label>
            <select id="tkBar">
                <option value="all">All races</option>
                <?php foreach (ExoticChances::BARS as $bar): ?>
                    <option value="<?= $bar ?>" <?= $bar === ExoticChances::BAR ? 'selected' : '' ?>><?= $bar ?>%</option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="rc-source" id="tkFirst3Bar">
            <label for="tkFirst3">First 3 from</label>
            <select id="tkFirst3">
                <?php foreach (ExoticChances::TOP3_BARS as $bar): ?>
                    <option value="<?= $bar ?>" <?= $bar === ExoticChances::TOP3_BAR ? 'selected' : '' ?>><?= $bar ?>%</option>
                <?php endforeach; ?>
            </select>
        </div>

        <div id="tkTypes" class="rc-types" role="group" aria-label="Race types">
            <?php foreach (TicketStats::DISCIPLINES as $key => $label): ?>
                <label><input type="checkbox" value="<?= $key ?>" checked> <?= $label ?> <span class="n" data-n="<?= $key ?>">…</span></label>
            <?php endforeach; ?>
        </div>

        <span id="tkStatus" class="rc-status">Loading…</span>
    </div>

    <div id="tkViews" class="rc-tabs" role="tablist" aria-label="Races">
        <button type="button" role="tab" data-view="strong" aria-selected="true">Strong <span class="n" data-count="strong">…</span></button>
        <button type="button" role="tab" data-view="first3" aria-selected="false">First 3 <span class="n" data-count="first3">…</span></button>
        <button type="button" role="tab" data-view="bankers" aria-selected="false">Bankers <span class="n" data-count="bankers">…</span></button>
        <button type="button" role="tab" data-view="all" aria-selected="false">All <span class="n" data-count="all">…</span></button>
        <button type="button" role="tab" data-view="results" aria-selected="false">Results</button>
    </div>

    <div id="tkErrors" class="flash flash-error rc-error" role="alert" hidden></div>
    <div id="tkRaces" class="tk-list"><p class="rc-empty">Loading the next races…</p></div>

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

    <details class="rc-raw">
        <summary>How often the tickets, the first 3 and the roughies hit in past races</summary>
        <div class="table-wrap tk-past"><table class="table">
            <thead><tr><th>Hits</th><?php foreach (ExoticChances::BARS as $bar): ?><th class="num">From <?= $bar ?>%</th><?php endforeach; ?><th class="num">All races</th></tr></thead>
            <tbody>
            <?php foreach (TicketStats::TICKETS as $ticket): ?>
                <tr>
                    <td><?= $ticket['name'] ?></td>
                    <?php foreach ([...ExoticChances::BARS, 'all'] as $bar): ?>
                        <td class="num"><?= $past($ticket['past'][$bar]) ?></td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <p class="an-sub"><?= number_format($ticket['past']['all'][1]) ?> finished races of 11 to 28 December 2026 with <?= ExoticChances::MIN_RUNNERS ?> or more runners, at their final odds.
            The best pair is counted in the races whose three pairs together were strong. In all races, tickets that grow do so up to <?= ExoticChances::BAR ?>%.</p>
        <p class="an-sub"><b>First 3</b> in the same races, all 3 of them in the first three: <?= implode(', ', array_map(static fn ($bar) => $past(TicketStats::TOP3_PAST[$bar]) . " from {$bar}%", ExoticChances::TOP3_BARS)) ?>, <?= $past(TicketStats::TOP3_PAST['all']) ?> in all races.
            About 2 races in 9 had a banker. A place bet pays only the first two when a race has 5 to 7 runners: there 76% of the bankers made that.</p>
        <p class="an-sub"><b>Fit</b> of the first 3 in the same races:
            <?= implode(', ', array_map(static fn ($f) => $past($f['past']) . ' with a ' . strtolower($f['name']) . ' (the odds said ' . round(100 * $f['past'][2]) . '%)', TicketStats::FITS)) ?>.</p>
        <p class="an-sub"><b>Roughies</b> in the same races: one or both finished in the first three in <?= $past(TicketStats::ROUGHIES_PAST['in']) ?>. The first 3 and the roughies together held the whole first three in <?= $past(TicketStats::ROUGHIES_PAST['held']) ?>, the first 3 alone in <?= $past(TicketStats::TOP3_PAST['all']) ?>.
            Each roughie counted once: <?= implode(', ', array_map(static fn ($s) => $past($s['past']) . ' with ' . strtolower($s['name']) . ' (the odds said ' . round(100 * $s['past'][2]) . '%)', TicketStats::SIGNS)) ?>.</p>
        <p class="an-sub"><b>Third place outside our five</b> in the same races: <?= $past(TicketStats::THIRD_PAST['all']) ?>. By the chance the card gave it:
            <?= implode(', ', array_map(static fn ($chance, $p) => $past($p) . " with {$chance}", array_keys(TicketStats::THIRD_PAST['by']), TicketStats::THIRD_PAST['by'])) ?>.
            Where it happened, one of the two runners named was third in <?= $past(TicketStats::THIRD_PAST['named']) ?>.</p>
    </details>
</section>

<script src="<?= asset_url('public/js/tickets.js') ?>"></script>
<script src="<?= asset_url('public/js/ticket_alerts.js') ?>"></script>
<?= $this->endSection() ?>
