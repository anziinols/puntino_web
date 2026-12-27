<?php

use App\Libraries\ExoticChances;

/** The races and their tickets are loaded by public/js/tickets.js. */

$types = ['T' => 'Thoroughbred', 'G' => 'Greyhound', 'H' => 'Harness'];
$mark  = static fn (float $chance) => round(100 * $chance) . '%';

// These same tickets on past races, at the final odds: ticket, hits in strong races, strong races, hits in all races
// (dev_guide/quinella-trifecta-review.md)
$races = 1514;
$past  = [
    ['Quinella: best pair', 120, 293, 308],
    ['Quinella: best 3 pairs', 195, 293, 698],
    ['Trifecta: up to 6 bets', 143, 390, 287],
    ['Trifecta: up to 12 bets', 201, 390, 453],
    ['Trifecta: up to 24 bets', 265, 390, 667],
];
$rate = static fn (int $hits, int $of) => round(100 * $hits / $of) . '% <small class="muted-cell">' . number_format($hits) . ' of ' . number_format($of) . '</small>';
?>
<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?>Tickets<?= $this->endSection() ?>

<?= $this->section('content') ?>
<section class="panel racing" id="tickets"
         data-feed-url="<?= esc(site_url('racing/feed'), 'attr') ?>"
         data-race-url="<?= esc(site_url('tickets/race'), 'attr') ?>"
         data-form-url="<?= esc(site_url('form-guide'), 'attr') ?>">
    <div class="panel-head db-head">
        <div>
            <p class="eyebrow">Racing · next hour</p>
            <h1 class="h-page">Quinella and trifecta tickets</h1>
        </div>
    </div>

    <p class="an-rule">Worked out from the win odds alone: no AI is used, and your tips and analyses are not changed.
        A race is <strong>strong</strong> when its best pair has at least a <?= $mark(ExoticChances::STRONG_QUINELLA) ?> chance of the quinella,
        or its best three at least <?= $mark(ExoticChances::STRONG_TRIFECTA) ?> of the trifecta in any order.
        Bet on a strong race once it says <strong>Ready</strong>: odds from the last two minutes are as good as the final ones, earlier odds are not.
        Gold runner numbers mark the bet that is strong. Strong races hit more often, but no profit is proven: see the past results at the bottom.</p>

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
            <?php foreach ($types as $key => $label): ?>
                <label><input type="checkbox" value="<?= $key ?>" checked> <?= $label ?> <span class="n" data-n="<?= $key ?>">…</span></label>
            <?php endforeach; ?>
        </div>

        <span id="tkStatus" class="rc-status">Loading…</span>
    </div>

    <div id="tkViews" class="rc-tabs" role="tablist" aria-label="Races">
        <button type="button" role="tab" data-view="strong" aria-selected="true">Strong races <span class="n" data-count="strong">…</span></button>
        <button type="button" role="tab" data-view="all" aria-selected="false">All races <span class="n" data-count="all">…</span></button>
    </div>

    <div id="tkErrors" class="flash flash-error rc-error" role="alert" hidden></div>
    <div id="tkRaces" class="tk-list"><p class="rc-empty">Loading the next races…</p></div>

    <details class="rc-raw">
        <summary>How often these tickets hit in past races, and what they paid</summary>
        <div class="table-wrap tk-past"><table class="table">
            <thead><tr><th>Hits</th><th class="num">Strong races</th><th class="num">All races</th></tr></thead>
            <tbody>
            <?php foreach ($past as [$ticket, $strongHits, $strongRaces, $hits]): ?>
                <tr>
                    <td><?= $ticket ?></td>
                    <td class="num"><?= $rate($strongHits, $strongRaces) ?></td>
                    <td class="num"><?= $rate($hits, $races) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <p class="an-sub"><?= number_format($races) ?> finished races of 16 to 27 December 2026 with <?= ExoticChances::MIN_RUNNERS ?> or more runners, at their final odds.
            <b>More hits is not more profit:</b> where the tote dividends are known (1,186 races) these tickets paid back 91 to 95 cents for each $1 bet.
            In strong races it was between 82 cents and $1.11, on too few races to call that a profit.</p>
    </details>
</section>

<script src="<?= asset_url('public/js/tickets.js') ?>"></script>
<?= $this->endSection() ?>
