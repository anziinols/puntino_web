<?php

use App\Libraries\AnalysisStats;
use App\Libraries\TicketStats;

/** @var array $filters @var bool $saving @var int $pending @var array $stats @var int $total @var array $rows @var list<string> $aiSaved ids of the races with a saved AI analysis @var int $page @var int $pages */

$strong  = $filters['races'] === 'strong';
$bets    = ['Quinella' => $filters['quinella'], 'Trifecta' => $filters['trifecta']]; // the chosen ticket of each
$chosen  = $bets + ['Bankers' => 'bankers'];                                         // what the tables below split up
$totals  = $stats['tickets'];
$counted = $total - $stats['waiting'] - $stats['left'];
$pageUrl = static fn (int $p) => site_url('tickets/results') . '?' . http_build_query(array_filter($filters + ['page' => $p > 1 ? $p : null]));

// Display helpers (formatting only)
$pct   = static fn (float $v) => round($v) . '%';
$money = static fn (float $v, int $dp = 2) => ($v < 0 ? '−$' : '$') . number_format(abs($v), $dp);
$count = static fn (int $n, string $what) => number_format($n) . ' ' . $what . ($n === 1 ? '' : 's');
$rate  = static fn (array $t) => 100 * $t['hits'] / $t['races'];
$said  = static fn (array $t) => 100 * $t['expected'] / $t['races'];

// How often a ticket hit: a gold bar, with a line where its own chances said it would end
$bar = static fn (array $t) => '<span class="an-bar tk-bar"><span class="an-bar-track"><span class="an-bar-fill" style="width:' . number_format($rate($t), 1, '.', '') . '%"></span>'
    . '<span class="tk-said" style="left:' . number_format($said($t), 1, '.', '') . '%"></span></span><span class="an-bar-val">' . $pct($rate($t)) . '</span></span>';

// The same with its numbers under it
$cell = static fn (?array $t) => $t === null ? '<span class="muted-cell">—</span>'
    : $bar($t) . '<small class="muted-cell tk-of">' . $t['hits'] . '&nbsp;of&nbsp;' . $t['races'] . ', said&nbsp;' . $pct($said($t)) . '</small>';

// Each ticket and the bankers: name, and in the past test the hits, the races and what $1 paid back
$list = array_map(static fn ($t) => [$t['name'], ...$t['past'][$filters['races']]], TicketStats::TICKETS)
    + ['bankers' => ['Bankers: in the first three', ...TicketStats::BANKERS_PAST, null]];

$verdicts = [
    'few'    => ['rc-b-closed', 'Too few yet'],
    'same'   => ['badge-user', 'No clear difference'],
    'better' => ['badge-success', 'Better than expected'],
    'worse'  => ['badge-error', 'Worse than expected'],
];
$changes = [
    'few'    => 'too few to tell yet. It takes ' . TicketStats::MIN_RACES . ' in each half.',
    'same'   => 'no clear change. Luck alone can explain the difference.',
    'better' => 'better than before, by more than luck explains.',
    'worse'  => 'worse than before, by more than luck explains.',
];
$splits = ['type' => ['By race type', 'Type'], 'size' => ['By number of runners', 'Runners'], 'chance' => ['By the chance given', 'Chance given']];
$noResult = ['abandoned' => 'Abandoned', 'unavailable' => 'No result'];
?>
<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?>Ticket results<?= $this->endSection() ?>

<?= $this->section('content') ?>
<?php /* analysis.js: submits the filters when one changes, and looks for new results (settle) */ ?>
<section class="panel analysis racing" id="analysis" data-settle-url="<?= esc(site_url('tickets/settle'), 'attr') ?>" data-pending="<?= (int) $pending ?>">
    <div class="panel-head db-head">
        <div>
            <p class="eyebrow">Racing · Tickets</p>
            <h1 class="h-page">Ticket results</h1>
        </div>
        <a class="btn-ghost btn-inline" href="<?= site_url('tickets') ?>">Coming races</a>
    </div>

    <p class="an-rule">The <a class="link" href="<?= site_url('tickets') ?>">Tickets page</a> saves each race's tickets and bankers from the odds of its last two minutes, and they are never changed after the race.
        A ticket is a <strong>hit</strong> when the winning quinella or trifecta was on it, a banker when it finished in the first three.
        <strong>Said</strong> = how often they should hit by the chances they were given. Compare the two: a week of easy races has more hits without the tickets being any better.</p>

    <?php if (! $saving): ?>
        <div class="flash flash-error" role="alert">Tickets are not saved yet: an administrator has to run the new database migration first (System → Migrations).</div>
    <?php endif; ?>

    <form method="get" action="<?= site_url('tickets/results') ?>" class="rc-controls an-filters tk-filters" id="anFilters" data-no-ajax>
        <label class="an-field"><span class="an-label">Races</span>
            <select name="races">
                <option value="strong">Strong or banker</option>
                <option value="all" <?= $strong ? '' : 'selected' ?>>All races</option>
            </select>
        </label>
        <label class="an-field"><span class="an-label">Type</span>
            <select name="discipline">
                <option value="">All types</option>
                <?php foreach (AnalysisStats::DISCIPLINES as $k => $label): ?>
                    <option value="<?= $k ?>" <?= $filters['discipline'] === $k ? 'selected' : '' ?>><?= esc($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php foreach ($bets as $label => $key): $bet = strtolower($label); ?>
            <label class="an-field"><span class="an-label"><?= $label ?></span>
                <select name="<?= $bet ?>">
                    <?php foreach (TicketStats::TICKETS as $k => $t): if ($t['bet'] !== $bet) { continue; } ?>
                        <option value="<?= $k ?>" <?= $k === $key ? 'selected' : '' ?>><?= ucfirst(substr($t['name'], strlen($label) + 2)) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php endforeach; ?>
        <label class="an-field"><span class="an-label">From</span>
            <input type="date" name="from" class="rc-input" value="<?= esc($filters['from'], 'attr') ?>">
        </label>
        <label class="an-field"><span class="an-label">To</span>
            <input type="date" name="to" class="rc-input" value="<?= esc($filters['to'], 'attr') ?>">
        </label>
        <noscript><button type="submit" class="btn-gold btn-inline">Apply</button></noscript>
        <a href="<?= site_url('tickets/results') ?>" class="an-reset">Reset</a>
    </form>

    <div id="settleBox" class="an-settle" role="status" <?= $pending ? '' : 'hidden' ?>>
        <span class="ai-spinner" aria-hidden="true"></span>
        <span id="settleText">Checking <?= $count($pending, 'saved race') ?> for results…</span>
    </div>

    <?php if ($total === 0): ?>
        <div class="an-empty">
            <p><strong>No saved tickets here yet.</strong></p>
            <p>Keep the <a class="link" href="<?= site_url('tickets') ?>">Tickets page</a> open, in a background tab if you like. Each race's tickets and bankers are saved two minutes before its start and counted here once it has run.</p>
            <?php if ($strong || $filters['discipline'] . $filters['from'] . $filters['to'] !== ''): ?>
                <p class="muted-cell">Races that do not match the choices above are left out. <a class="link" href="<?= site_url('tickets/results?races=all') ?>">Show every saved race</a></p>
            <?php endif; ?>
        </div>
    <?php else: ?>

    <?php /* ---------- Headline ---------- */ ?>
    <div class="an-tiles tk-tiles">
        <?php foreach ($chosen as $label => $key): $t = $totals[$key]; ?>
            <div class="an-tile an-tile-rate">
                <span class="an-tile-label"><?= $label ?> hit rate</span>
                <span class="an-tile-value"><?= $t['races'] ? $pct($rate($t)) : '—' ?></span>
                <span class="an-tile-note"><?= $t['races'] ? $t['hits'] . ' of ' . $count($t['races'], $key === 'bankers' ? 'banker' : 'race') . ' · said ' . $pct($said($t)) : 'none has finished yet' ?></span>
            </div>
        <?php endforeach; ?>
        <?php foreach ($bets as $label => $key): $t = $totals[$key]; ?>
            <div class="an-tile">
                <span class="an-tile-label"><?= $label ?> paid back</span>
                <span class="an-tile-value"><?= $t['staked'] ? $money($t['back'] / $t['staked']) : '—' ?></span>
                <span class="an-tile-note"><?= $t['staked'] ? 'for each $1 bet · ' . $count($t['paidRaces'], 'race') . ' with known dividends' : 'no dividends known yet' ?></span>
            </div>
        <?php endforeach; ?>
        <div class="an-tile">
            <span class="an-tile-label"><?= $strong ? 'Strong or banker races' : 'Races saved' ?></span>
            <span class="an-tile-value"><?= number_format($total) ?></span>
            <span class="an-tile-note"><?= number_format($counted) ?> counted · <?= number_format($stats['waiting']) ?> waiting for a result<?= $stats['left'] ? ' · ' . number_format($stats['left']) . ' not counted' : '' ?></span>
        </div>
    </div>

    <?php if ($counted > 0): ?>
    <section class="an-card">
        <h2 class="an-h">How tickets and bankers did</h2>
        <p class="an-sub">Gold bar: how often it hit. White line: how often it said it would.
            Verdict: better or worse only when the gap is too big for luck.
            Past test: the same on races of 16 to 27 December 2026 (bankers: from 11 December), all types, at their final odds.
            Paid back: what each $1 bet returned at the average tote dividend. Under $1.00 is a loss, however often it hits.</p>
        <div class="table-wrap"><table class="table an-group an-stack tk-each">
            <thead><tr><th>Bet</th><th>Hit rate</th><th>Verdict</th><th class="num">Past test</th><th class="num">Paid back</th><th class="num">Past test</th></tr></thead>
            <tbody>
            <?php foreach ($list as $key => [$name, $pastHits, $pastRaces, $pastPaid]): $t = $totals[$key]; if (! $t['races']) { continue; } ?>
                <?php [$cls, $verdict] = $verdicts[TicketStats::verdict($t)]; ?>
                <tr>
                    <th scope="row" class="an-name"><?= $name ?></th>
                    <td data-label="Hit rate"><?= $cell($t) ?></td>
                    <td data-label="Verdict"><span class="badge <?= $cls ?>"><?= $verdict ?></span></td>
                    <td class="num muted-cell" data-label="Past test"><?= $pct(100 * $pastHits / $pastRaces) ?></td>
                    <td class="num" data-label="Paid back"><?= $t['staked'] ? $money($t['back'] / $t['staked']) : '—' ?>
                        <?php if ($t['staked']): ?><small class="muted-cell tk-of"><?= $money($t['back'] - $t['staked'], 0) ?> on&nbsp;<?= $money($t['staked'], 0) ?></small><?php endif; ?></td>
                    <td class="num muted-cell" data-label="Past test paid"><?= $pastPaid === null ? '—' : $money($pastPaid) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    </section>

    <section class="an-card">
        <h2 class="an-h">Are they getting better?</h2>
        <p class="an-sub">The first half of these races against the second half. Tickets and bankers follow fixed rules, so expect no real change until the rules are changed.</p>
        <?php foreach ($chosen as $label => $key): [$earlier, $later] = $stats['halves'][strtolower($label)]; $change = TicketStats::change($earlier, $later); ?>
            <p class="an-sub tk-change"><strong><?= $label ?>:</strong> <?= $changes[$change] ?>
                <?php if ($change !== 'few'): ?>
                    First half <?= $pct($rate($earlier)) ?> (said <?= $pct($said($earlier)) ?>), second half <?= $pct($rate($later)) ?> (said <?= $pct($said($later)) ?>).
                <?php endif; ?></p>
        <?php endforeach; ?>
        <div class="table-wrap"><table class="table an-group tk-split">
            <thead><tr><th>Races of</th><?php foreach ($chosen as $label => $key): ?><th><?= $label ?></th><?php endforeach; ?></tr></thead>
            <tbody>
            <?php foreach ($stats['groups']['period'] as $g): ?>
                <tr><th scope="row"><?= $g['label'] ?></th><?php foreach ($chosen as $label => $key): ?><td><?= $cell($g[strtolower($label)] ?? null) ?></td><?php endforeach; ?></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    </section>

    <?php foreach ($splits as $by => [$title, $head]): ?>
        <section class="an-card">
            <h2 class="an-h"><?= $title ?></h2>
            <div class="table-wrap"><table class="table an-group tk-split">
                <thead><tr><th><?= $head ?></th><?php foreach ($chosen as $label => $key): ?><th><?= $label ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                <?php foreach ($stats['groups'][$by] as $g): ?>
                    <tr><th scope="row"><?= $g['label'] ?></th><?php foreach ($chosen as $label => $key): ?><td><?= $cell($g[strtolower($label)] ?? null) ?></td><?php endforeach; ?></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        </section>
    <?php endforeach; ?>
    <?php endif; ?>

    <section class="an-card">
        <h2 class="an-h">Race by race <span class="rc-count"><?= $count($total, 'race') ?></span></h2>
        <p class="an-sub">Under each result: the bets that were on the ticket. A trifecta reads first / second / third. A banker is given by its runner number, with its chance of finishing in the first three.</p>
        <div class="table-wrap"><table class="table an-group an-stack tk-races">
            <thead><tr><th>Race</th><th>First three</th><th>Quinella</th><th>Trifecta</th><th>Bankers</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): ?>
                <?php
                $saved  = json_decode($r['tickets'], true);
                $score  = TicketStats::score($r);
                $result = json_decode((string) $r['result'], true);
                $link   = site_url('form-guide') . '?' . http_build_query(['source' => 'ladbrokes', 'date' => $r['race_date'], 'category' => $r['discipline'], 'race' => $r['race_id']]);
                ?>
                <tr>
                    <th scope="row"><a class="link" href="<?= esc($link, 'attr') ?>"><?= esc("{$r['meeting']} {$r['race_title']}") ?></a>
                        <small class="muted-cell tk-of"><?= date('j M Y', strtotime($r['race_date'])) ?> · <span class="rc-type rc-type-<?= esc($r['discipline'], 'attr') ?>"><?= esc(AnalysisStats::DISCIPLINES[$r['discipline']] ?? '') ?></span> · <?= $count((int) $r['field'], 'runner') ?></small>
                        <?php if (in_array($r['race_id'], $aiSaved, true)): ?><span class="rc-ai rc-ai-on" title="You have a saved AI analysis for this race"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9z"/></svg>AI saved</span><?php endif; ?></th>
                    <td data-label="First three"><?php if ($result): ?>
                            <?= esc(implode(', ', array_keys(array_filter($result['places'], static fn ($p) => $p <= 3)))) ?>
                            <?php if ($score === null): ?><small class="muted-cell tk-of">Not counted (scratched late: <?= esc(implode(', ', $result['scratched'])) ?>)</small><?php endif; ?>
                        <?php else: ?><span class="muted-cell"><?= $noResult[$r['status']] ?? 'Waiting…' ?></span><?php endif; ?></td>
                    <?php foreach ($bets as $label => $key): $bet = strtolower($label); $ticket = TicketStats::ticket($saved, $key); $s = $score[$key] ?? null; ?>
                        <td data-label="<?= $label ?>"><?php if ($strong && ! $r["{$bet}_strong"]): ?><span class="muted-cell">Not strong</span><?php else: ?>
                            <?php if ($s !== null): ?><span class="badge an-b-<?= $s['hit'] ? 'hit' : 'miss' ?>"><?= $s['hit'] ? 'Hit' : 'Miss' ?></span><?php endif; ?>
                            <?php if (! $strong && $r["{$bet}_strong"]): ?><span class="badge badge-pending">Strong</span><?php endif; ?>
                            <?= $pct(100 * $ticket['chance']) ?> with <?= $count($ticket['bets'], 'bet') ?><?= $s !== null && $s['hit'] && $s['back'] !== null ? ', paid&nbsp;' . $money($s['back']) : '' ?>
                            <small class="muted-cell tk-of"><?= esc($bet === 'quinella'
                                ? implode(' · ', array_map(static fn ($pair) => implode('-', $pair), $ticket['runners']))
                                : implode(' / ', array_map(static fn ($place) => implode(',', $place), $ticket['runners']))) ?></small>
                        <?php endif; ?></td>
                    <?php endforeach; ?>
                    <td data-label="Bankers"><?php foreach ($bankers = TicketStats::bankers($r) as $b): ?>
                            <div class="tk-banker"><?php if ($b['hit'] !== null): ?><span class="badge an-b-<?= $b['hit'] ? 'hit' : 'miss' ?>"><?= $b['hit'] ? 'Hit' : 'Miss' ?></span><?php endif; ?>
                                <b class="tk-num"><?= esc($b['number']) ?></b> <?= $pct(100 * $b['chance']) ?></div>
                        <?php endforeach; ?><?php if (! $bankers): ?><span class="muted-cell">None</span><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>

        <?php if ($pages > 1): ?>
            <nav class="sr-pager" aria-label="Pages">
                <?php if ($page > 1): ?><a href="<?= esc($pageUrl($page - 1), 'attr') ?>" rel="prev">← Newer</a><?php else: ?><span></span><?php endif; ?>
                <span class="muted-cell">Page <?= $page ?> of <?= $pages ?></span>
                <?php if ($page < $pages): ?><a href="<?= esc($pageUrl($page + 1), 'attr') ?>" rel="next">Older →</a><?php else: ?><span></span><?php endif; ?>
            </nav>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</section>

<script src="<?= asset_url('public/js/analysis.js') ?>"></script>
<?= $this->endSection() ?>
