<?php

use App\Libraries\ExoticChances;
use App\Libraries\TicketStats;

/**
 * How the saved tickets did, all together, and the patterns in them (tickets_analysis_patterns.php). The races one by one are
 * under the Results tab of the dashboard (tickets_results_list.php).
 *
 * @var array $filters @var bool $saving @var int $pending @var array $stats @var array $patterns @var array $trial DogTrial::totals() @var array $ai TicketStats::againstAi() @var int $total
 */

$strong  = $filters['races'] === 'strong';
$bets    = ['Quinella' => $filters['quinella'], 'Trifecta' => $filters['trifecta']]; // the chosen ticket of each, or 'all'
$shown   = []; // what the tables below split up: ticket => its heading, by its size only when all sizes are side by side
foreach (TicketStats::shown($filters) as $key) {
    $ticket      = TicketStats::TICKETS[$key] ?? null;
    $shown[$key] = $ticket === null ? 'First 3' : ($filters[$ticket['bet']] === 'all' ? $ticket['name'] : ucfirst($ticket['bet']));
}
$totals  = $stats['tickets'];
$counted = $total - $stats['waiting'] - $stats['left'];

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
    : $bar($t) . '<small class="muted-cell tk-of">' . number_format($t['hits']) . '&nbsp;of&nbsp;' . number_format($t['races']) . ', said&nbsp;' . $pct($said($t)) . '</small>';

// Each ticket and the first 3: name, and in the past test the hits, the races and what $1 paid back
$list = array_map(static fn ($t) => [$t['name'], ...$t['past'][$strong ? $filters['bar'] : 'all']], TicketStats::TICKETS)
    + ['top3' => ['First 3: all 3 of them', ...TicketStats::TOP3_PAST[$strong ? $filters['first3'] : 'all'], null]];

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
?>
<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?>Analysis<?= $this->endSection() ?>

<?= $this->section('content') ?>
<?php /* ticket_analysis.js: submits the filters when one changes, turns the tabs of the patterns, and looks for new results (settle) */ ?>
<section class="panel analysis racing" id="ticketAnalysis" data-settle-url="<?= esc(site_url('tickets/settle'), 'attr') ?>" data-pending="<?= (int) $pending ?>">
    <div class="panel-head db-head">
        <div>
            <p class="eyebrow">Analysis</p>
            <h1 class="h-page">How the saved tickets did</h1>
        </div>
        <a class="btn-ghost btn-inline" href="<?= site_url('dashboard?view=results') ?>">Race by race</a>
    </div>

    <p class="an-rule">The <a class="link" href="<?= site_url('dashboard') ?>">dashboard</a> saves each race's tickets and bankers from the odds of its last two minutes, and they are never changed after the race.
        A ticket is a <strong>hit</strong> when the winning quinella or trifecta was on it. The <strong>first 3</strong>, our three likeliest runners, are a hit when all 3 of them finished in the first three, in any order.
        <strong>Said</strong> = how often they should hit by the chances they were given. Compare the two: a week of easy races has more hits without the tickets being any better.</p>

    <?php if (! $saving): ?>
        <div class="flash flash-error" role="alert">Tickets are not saved yet: an administrator has to run the new database migration first (System → Migrations).</div>
    <?php endif; ?>

    <form method="get" action="<?= site_url('analysis') ?>" class="rc-controls an-filters tk-filters" id="anFilters" data-no-ajax>
        <label class="an-field"><span class="an-label">Strong from</span>
            <select name="bar">
                <option value="all">All races</option>
                <?php foreach (ExoticChances::BARS as $from): ?>
                    <option value="<?= $from ?>" <?= $strong && $from === $filters['bar'] ? 'selected' : '' ?>><?= $from ?>%</option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php if ($strong): ?>
            <label class="an-field"><span class="an-label">First 3 from</span>
                <select name="first3">
                    <?php foreach (ExoticChances::TOP3_BARS as $from): ?>
                        <option value="<?= $from ?>" <?= $from === $filters['first3'] ? 'selected' : '' ?>><?= $from ?>%</option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php endif; ?>
        <label class="an-field"><span class="an-label">Type</span>
            <select name="discipline">
                <option value="">All types</option>
                <?php foreach (TicketStats::DISCIPLINES as $k => $label): ?>
                    <option value="<?= $k ?>" <?= $filters['discipline'] === $k ? 'selected' : '' ?>><?= esc($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php foreach ($bets as $label => $key): $bet = strtolower($label); ?>
            <label class="an-field"><span class="an-label"><?= $label ?></span>
                <select name="<?= $bet ?>">
                    <option value="all">All sizes</option>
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
        <a href="<?= site_url('analysis') ?>" class="an-reset">Reset</a>
    </form>
    <?php if ($strong): ?>
        <p class="an-rule tk-only">Counted now: tickets whose own chance was <strong><?= $filters['bar'] ?>% or more</strong> (the best pair goes by its three pairs together), and the first 3 where the chance of all 3 was <strong><?= $filters['first3'] ?>% or more</strong>.
            <a class="link" href="<?= esc(site_url('analysis?' . http_build_query(['bar' => 'all'] + array_diff_key($filters, ['races' => 0, 'bar' => 0, 'first3' => 0]))), 'attr') ?>">Count all races</a></p>
    <?php endif; ?>

    <div id="settleBox" class="an-settle" role="status" <?= $pending ? '' : 'hidden' ?>>
        <span class="ai-spinner" aria-hidden="true"></span>
        <span id="settleText">Checking <?= $count($pending, 'saved race') ?> for results…</span>
    </div>

    <?php if ($total === 0): ?>
        <div class="an-empty">
            <p><strong>No saved tickets here yet.</strong></p>
            <p>Keep the <a class="link" href="<?= site_url('dashboard') ?>">dashboard</a> open, in a background tab if you like. Each race's tickets and bankers are saved two minutes before its start and counted here once it has run.</p>
            <?php if ($strong || $filters['discipline'] . $filters['from'] . $filters['to'] !== ''): ?>
                <p class="muted-cell">Races that do not match the choices above are left out. <a class="link" href="<?= site_url('analysis') ?>">Count every saved race</a></p>
            <?php endif; ?>
        </div>
    <?php else: ?>

    <?php /* ---------- Headline ---------- */ ?>
    <div class="an-tiles tk-tiles<?= count($shown) > 3 ? ' is-many' : '' ?>">
        <?php foreach ($shown as $key => $label): $t = $totals[$key]; ?>
            <div class="an-tile an-tile-rate">
                <span class="an-tile-label"><?= $label ?> hit rate</span>
                <span class="an-tile-value"><?= $t['races'] ? $pct($rate($t)) : '—' ?></span>
                <span class="an-tile-note"><?= $t['races'] ? $t['hits'] . ' of ' . $count($t['races'], 'race') . ' · said ' . $pct($said($t)) : 'none has finished yet' ?></span>
            </div>
        <?php endforeach; ?>
        <?php foreach (in_array('all', $bets, true) ? [] : $bets as $label => $key): $t = $totals[$key]; /* of all sizes it is in the table below */ ?>
            <div class="an-tile">
                <span class="an-tile-label"><?= $label ?> paid back</span>
                <span class="an-tile-value"><?= $t['staked'] ? $money($t['back'] / $t['staked']) : '—' ?></span>
                <span class="an-tile-note"><?= $t['staked'] ? 'for each $1 bet · ' . $count($t['paidRaces'], 'race') . ' with known dividends' : 'no dividends known yet' ?></span>
            </div>
        <?php endforeach; ?>
        <div class="an-tile">
            <span class="an-tile-label"><?= $strong ? 'Strong races' : 'Races saved' ?></span>
            <span class="an-tile-value"><?= number_format($total) ?></span>
            <span class="an-tile-note"><?= number_format($counted) ?> counted · <?= number_format($stats['waiting']) ?> waiting for a result<?= $stats['left'] ? ' · ' . number_format($stats['left']) . ' not counted' : '' ?></span>
        </div>
    </div>

    <?php endif; ?>

    <?= view('tickets_analysis_patterns', ['patterns' => $patterns, 'filters' => $filters, 'cell' => $cell, 'rate' => $rate, 'said' => $said, 'pct' => $pct]) ?>

    <?php if ($counted > 0): ?>
    <section class="an-card">
        <h2 class="an-h">How the tickets and the first 3 did</h2>
        <p class="an-sub">Gold bar: how often it hit. White line: how often it said it would.
            Verdict: better or worse only when the gap is too big for luck.
            One that grows with the race is the smallest ticket that reaches <?= $filters['bar'] ?>%, or else the biggest. Tickets of 6 pairs and 60 bets came on 29 December 2026: for races saved before, they are worked out from the same saved odds.
            Past test: the same on <?= number_format(TicketStats::TICKETS['q1']['past']['all'][1]) ?> races of 11 to 28 December 2026, all types, at their final odds.
            Paid back: what each $1 bet returned at the average tote dividend. Under $1.00 is a loss, however often it hits.</p>
        <div class="table-wrap"><table class="table an-group an-stack tk-each">
            <thead><tr><th>Bet</th><th>Hit rate</th><th>Verdict</th><th class="num">Past test</th><th class="num">Paid back</th><th class="num">Past test</th></tr></thead>
            <tbody>
            <?php foreach ($list as $key => [$name, $pastHits, $pastRaces, $pastPaid]): $t = $totals[$key]; if (! $t['races']) { continue; } ?>
                <?php [$cls, $verdict] = $verdicts[TicketStats::verdict($t)]; $tooFew = $pastRaces < TicketStats::MIN_RACES; ?>
                <tr>
                    <th scope="row" class="an-name"><?= $name ?></th>
                    <td data-label="Hit rate"><?= $cell($t) ?></td>
                    <td data-label="Verdict"><span class="badge <?= $cls ?>"><?= $verdict ?></span></td>
                    <td class="num muted-cell" data-label="Past test"><?= $tooFew ? '—' : $pct(100 * $pastHits / $pastRaces) ?></td>
                    <td class="num" data-label="Paid back"><?= $t['staked'] ? $money($t['back'] / $t['staked']) : '—' ?>
                        <?php if ($t['staked']): ?><small class="muted-cell tk-of"><?= $money($t['back'] - $t['staked'], 0) ?> on&nbsp;<?= $money($t['staked'], 0) ?></small><?php endif; ?></td>
                    <td class="num muted-cell" data-label="Past test paid"><?= $tooFew || $pastPaid === null ? '—' : $money($pastPaid) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    </section>

    <?= view('tickets_analysis_ai', ['ai' => $ai, 'strong' => $strong, 'count' => $count]) ?>

    <section class="an-card">
        <h2 class="an-h">Are they getting better?</h2>
        <p class="an-sub">The first half of these races against the second half. They follow fixed rules, so expect no real change until the rules are changed.</p>
        <?php foreach ($shown as $key => $label): [$earlier, $later] = $stats['halves'][$key]; $change = TicketStats::change($earlier, $later); ?>
            <p class="an-sub tk-change"><strong><?= $label ?>:</strong> <?= $changes[$change] ?>
                <?php if ($change !== 'few'): ?>
                    First half <?= $pct($rate($earlier)) ?> (said <?= $pct($said($earlier)) ?>), second half <?= $pct($rate($later)) ?> (said <?= $pct($said($later)) ?>).
                <?php endif; ?></p>
        <?php endforeach; ?>
        <div class="table-wrap"><table class="table an-group tk-split<?= count($shown) > 3 ? ' is-many' : '' ?>">
            <thead><tr><th>Races of</th><?php foreach ($shown as $label): ?><th><?= $label ?></th><?php endforeach; ?></tr></thead>
            <tbody>
            <?php foreach ($stats['groups']['period'] as $g): ?>
                <tr><th scope="row"><?= $g['label'] ?></th><?php foreach ($shown as $key => $label): ?><td><?= $cell($g[$key] ?? null) ?></td><?php endforeach; ?></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    </section>

    <?php endif; ?>

    <?php /* Not only with saved races: the trial goes on while the computer is off */ ?>
    <?php if ($counted > 0 || $trial['all']['races'] > 0): $past = TicketStats::OWN_PAST; ?>
    <section class="an-card">
        <h2 class="an-h">Our own 3 for UK greyhounds</h2>
        <p class="an-sub">Our own 3 add to the odds how each dog ran before, above all whether it finishes better than it starts. The picks and tickets of UK greyhounds go by them. Here they are set beside the three of the odds alone, in the same races: this shows whether our own formula keeps its promise.</p>
        <?php foreach ([
            ['Every UK race, judged afterwards', $trial, 'All races since 31 December 2026, also those that ran while the computer was off: from their starting prices, the same fixed weights and only what was known before the day of the race. A day is added once it is over.', 'The first day is not over yet.'],
            ['Saved before the start', $stats['own'], 'The same with the odds of the last two minutes, as the race page showed them. Only races that ran while the computer was on.' . ($strong ? ' Now only strong races count: choose “All races” above to count them all.' : ''), 'No race with our own 3 has a result here yet.'],
        ] as [$title, $own, $about, $none]): ?>
        <h3 class="an-label tk-own-h"><?= $title ?></h3>
        <p class="an-sub"><?= $about ?></p>
        <?php if ($own['all']['races'] === 0): ?>
            <p class="muted-cell"><?= $none ?></p>
        <?php else: [$cls, $verdict] = $verdicts[TicketStats::ownVerdict($own)]; $surer = static fn (float $sum, int $races) => number_format(100 * (exp($sum / $races) - 1), 1) . '%'; ?>
            <div class="table-wrap"><table class="table an-group an-stack">
                <thead><tr><th></th><th>By the odds alone</th><th>Our own 3</th><th>Past test</th></tr></thead>
                <tbody>
                <?php foreach (['all' => 'All 3 came in', 'changed' => 'All 3 came in, where the two differ'] as $in => $name): $hit = static fn (array $t, string $whose) => $t['races'] === 0 ? '—' : number_format(100 * $t[$whose]['hits'] / $t['races'], 1) . '%'; ?>
                    <tr>
                        <th scope="row" class="an-name"><?= $name ?></th>
                        <?php foreach (['odds' => 'By the odds', 'own' => 'Our own 3'] as $whose => $label): ?>
                            <td data-label="<?= $label ?>"><?= $hit($own[$in], $whose) ?> <small class="muted-cell"><?= number_format($own[$in][$whose]['hits']) ?> of <?= number_format($own[$in]['races']) ?></small></td>
                        <?php endforeach; ?>
                        <td class="muted-cell" data-label="Past test"><?= $hit($past[$in], 'odds') ?> and <?= $hit($past[$in], 'own') ?></td>
                    </tr>
                <?php endforeach; ?>
                    <tr>
                        <th scope="row" class="an-name">Of the 3, came in</th>
                        <?php foreach (['odds' => 'By the odds', 'own' => 'Our own 3'] as $whose => $label): ?>
                            <td data-label="<?= $label ?>"><?= number_format($own['all'][$whose]['placed'] / $own['all']['races'], 2) ?></td>
                        <?php endforeach; ?>
                        <td class="muted-cell" data-label="Past test"><?= number_format($past['all']['odds']['placed'] / $past['all']['races'], 2) ?> and <?= number_format($past['all']['own']['placed'] / $past['all']['races'], 2) ?></td>
                    </tr>
                </tbody>
            </table></div>
            <p class="an-sub tk-change">The orders in which these races finished were on average <strong><?= $surer($own['surer'], $own['all']['races']) ?></strong> likelier by our own score than by the odds alone (past test <?= $surer($past['surer'], 1) ?>). <span class="badge <?= $cls ?>"><?= $verdict ?></span></p>
        <?php endif; ?>
        <?php endforeach; ?>
        <p class="an-sub tk-change">The finishing orders show after one or two thousand races whether the score works. The hits need many more: in the past test our own 3 hit once more in <?= round($past['all']['races'] / ($past['all']['own']['hits'] - $past['all']['odds']['hits'])) ?> races.</p>
    </section>
    <?php endif; ?>

    <?php if ($counted > 0): ?>
    <div class="pt-pair tk-trials">
    <section class="an-card">
        <h2 class="an-h">First 3 by fit <span class="rc-count">on trial</span></h2>
        <p class="an-sub">The fit says how well the race card backs our first 3 on top of the odds. If it works, a good fit hits more often than said and a poor one less often.
            Only tickets saved since 29 December 2026 have one.<?php if ($strong): ?> Now only a strong first 3 counts: choose “All races” above to count them all.<?php endif; ?></p>
        <?php if ($stats['groups']['fit'] === []): ?>
            <p class="muted-cell">No race with a fit has a result here yet.</p>
        <?php else: $fits = array_column(TicketStats::FITS, 'past', 'name'); ?>
            <div class="table-wrap"><table class="table an-group tk-split">
                <thead><tr><th>Fit</th><th>First 3</th><th>Past test</th></tr></thead>
                <tbody>
                <?php foreach ($stats['groups']['fit'] as $g): [$cls, $verdict] = $verdicts[TicketStats::verdict($g['top3'])]; [$pastHits, $pastRaces, $pastSaid] = $fits[$g['label']]; ?>
                    <tr>
                        <th scope="row"><?= $g['label'] ?></th>
                        <td><?= $cell($g['top3']) ?><span class="badge <?= $cls ?>"><?= $verdict ?></span></td>
                        <td class="muted-cell"><?= $pct(100 * $pastHits / $pastRaces) ?>, said&nbsp;<?= $pct(100 * $pastSaid) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </section>

    <section class="an-card">
        <h2 class="an-h">Roughies by their signs <span class="rc-count">on trial</span></h2>
        <p class="an-sub">The roughies are the two runners outside our first 3 with the best chance of finishing in the first three. If their signs work, those with good signs come in more often than their odds said and those with poor signs less often.
            Only tickets saved since 29 December 2026 have them.<?php if ($strong): ?> Now only strong races count: choose “All races” above to count them all.<?php endif; ?></p>
        <?php $rough = $stats['roughies']; if ($rough['races'] === 0): ?>
            <p class="muted-cell">No race with roughies has a result here yet.</p>
        <?php else: $pastRate = static fn (string $what) => $pct(100 * TicketStats::ROUGHIES_PAST[$what][0] / TicketStats::ROUGHIES_PAST[$what][1]); ?>
            <p class="an-sub tk-change">In <strong><?= $count($rough['races'], 'race') ?></strong> one or both came in <strong><?= $pct(100 * $rough['in'] / $rough['races']) ?></strong> of the time (past test <?= $pastRate('in') ?>).
                Our first 3 and the roughies together held the whole first three <strong><?= $pct(100 * $rough['held'] / $rough['races']) ?></strong> of the time (past test <?= $pastRate('held') ?>).
                Third place went outside these five <strong><?= $pct($rate($rough['third'])) ?></strong> of the time (said <?= $pct($said($rough['third'])) ?>, past test <?= $pct(100 * TicketStats::THIRD_PAST['all'][0] / TicketStats::THIRD_PAST['all'][1]) ?>).</p>
            <div class="table-wrap"><table class="table an-group tk-split">
                <thead><tr><th>Signs</th><th>Came in</th><th>Past test</th></tr></thead>
                <tbody>
                <?php foreach ($rough['signs'] as $mark => $t): [$cls, $verdict] = $verdicts[TicketStats::verdict($t)]; ['name' => $name, 'past' => [$pastIn, $pastAll, $pastSaid]] = TicketStats::SIGNS[$mark]; ?>
                    <tr>
                        <th scope="row"><?= $name ?></th>
                        <td><?= $cell($t) ?><span class="badge <?= $cls ?>"><?= $verdict ?></span></td>
                        <td class="muted-cell"><?= $pct(100 * $pastIn / $pastAll) ?>, said&nbsp;<?= $pct(100 * $pastSaid) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </section>
    </div>
    <?php endif; ?>
</section>

<script src="<?= asset_url('public/js/ticket_analysis.js') ?>"></script>
<?= $this->endSection() ?>
