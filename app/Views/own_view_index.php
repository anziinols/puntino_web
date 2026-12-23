<?php

use App\Libraries\AnalysisStats;
use App\Libraries\HitRule;
use App\Libraries\OwnViewService;

/** @var string $type @var array|null $report OwnViewService::report() @var string|null $error @var string|null $reason @var bool $isAdmin */

$pct    = static fn (int $part, int $total) => $total > 0 ? round(100 * $part / $total) . '%' : '—';
$return = static fn (array $s) => $s['bets'] ? ($s['back'] >= $s['bets'] ? '+' : '−') . round(abs(100 * ($s['back'] / $s['bets'] - 1))) . '%' : '—';
$blend  = (int) round(OwnViewService::BLEND * 100);
$labels = [
    'own'     => ["AI's own view", 'never sees the odds'],
    'current' => ['Current tips', 'market + AI adjustments'],
    'market'  => ['Market only', 'shortest prices'],
    'blend'   => ['Market with some own view', "{$blend}% own view, " . (100 - $blend) . '% market'],
];
$n = $report['races'] ?? 0;
?>
<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?>AI's own view<?= $this->endSection() ?>

<?= $this->section('content') ?>
<section class="panel analysis">
    <div class="panel-head db-head">
        <div>
            <p class="eyebrow">Racing · test</p>
            <h1 class="h-page">AI's own view</h1>
        </div>
    </div>

    <p class="an-rule">The current tips start from the market, so they nearly always follow it. Here the AI rates each race <strong>without seeing any odds</strong>
        and gets its own picks. It is made after each AI analysis of a race that has not started. This is a test: it does not change the analysis or the tips.
        <strong>Hit</strong> = the winner was pick 1 or pick 2.
        <?php if ($isAdmin): ?><a class="link" href="<?= site_url('admin/ai/features/' . OwnViewService::FEATURE) ?>">Settings</a><?php endif; ?></p>

    <?php if ($reason !== null): ?><p class="ai-note"><?= esc($reason) ?></p><?php endif; ?>
    <?php if ($error !== null): ?><p class="flash flash-error" role="alert"><?= esc($error) ?></p><?php endif; ?>

    <div class="rc-controls">
        <?php foreach (['' => 'All types'] + AnalysisStats::DISCIPLINES as $k => $label): ?>
            <a href="<?= esc(site_url('own-view') . ($k !== '' ? '?type=' . $k : ''), 'attr') ?>" class="<?= $k === $type ? 'btn-gold' : 'btn-ghost' ?> btn-inline" <?= $k === $type ? 'aria-current="page"' : '' ?>><?= esc($label) ?></a>
        <?php endforeach; ?>
    </div>

    <?php if ($report !== null && $report['list'] === []): ?>
        <div class="an-empty">
            <p><strong>No own views yet.</strong></p>
            <p>Run an AI analysis on the <a class="link" href="<?= site_url('form-guide') ?>">form guide</a> before a race starts: the own view is made right after it.</p>
        </div>
    <?php elseif ($report !== null): ?>

    <section class="an-card">
        <h2 class="an-h">Comparison</h2>
        <p class="an-sub"><?= $n ?> race<?= $n === 1 ? '' : 's' ?> with a result, the same races for every row.
            <?= $report['waiting'] ? $report['waiting'] . ' waiting for a result. ' : '' ?>
            <?= $report['noTips'] ? $report['noTips'] . ' left out: you have no saved analysis of them. ' : '' ?>
            <?= $n < 200 ? 'Wait for at least 200 races before deciding anything.' : '' ?></p>
        <?php if ($n): ?>
            <div class="table-wrap"><table class="table an-group an-stack">
                <thead><tr><th></th><th class="num">Hits</th><th class="num">Hit rate</th><th class="num">Pick 1 won</th><th class="num">Quinella</th><th class="num">Trifecta</th><th class="num" title="The right three in any order">Boxed</th>
                    <th class="num" title="Profit or loss on the same win bet on the first pick in every race, at the odds when the own view was made">Return, pick 1</th></tr></thead>
                <tbody>
                <?php foreach ($labels as $k => [$name, $note]): ?>
                    <?php $s = $report['sides'][$k]; ?>
                    <tr>
                        <th scope="row" class="an-name"><?= esc($name) ?> <small class="muted-cell">(<?= esc($note) ?>)</small></th>
                        <td class="num" data-label="Hits"><?= $s['hits'] ?></td>
                        <td class="num" data-label="Hit rate"><b><?= $pct($s['hits'], $n) ?></b></td>
                        <td class="num" data-label="Pick 1 won"><?= $pct($s['first'], $n) ?></td>
                        <td class="num" data-label="Quinella"><?= $s['exotics']['quinella'] ?></td>
                        <td class="num" data-label="Trifecta"><?= $s['exotics']['trifecta'] ?></td>
                        <td class="num" data-label="Boxed trifecta"><?= $s['exotics']['trifectaBox'] ?></td>
                        <td class="num" data-label="Return on first pick"><?= $return($s) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <ul class="insights-improve">
                <li><b>When the own view and the current tips have the same top 2</b> (<?= $report['agree']['races'] ?> races): <?= $pct($report['agree']['hits'], $report['agree']['races']) ?> hits.</li>
                <li><b>When they differ</b> (<?= $report['differ']['races'] ?> races): only the own view hit in <?= $report['differ']['own'] ?>, only the current tips in <?= $report['differ']['current'] ?>.
                    <?php // Only races where one side hit and the other did not can tell them apart (about 95% sure)
                    $d = $report['differ']['own'] - $report['differ']['current']; ?>
                    <b><?= $d ** 2 < 4 * max(1, $report['differ']['own'] + $report['differ']['current']) ? 'This gap can easily be luck: too early to say which is better.'
                        : ($d > 0 ? 'The own view is ahead by more than luck usually explains.' : 'The current tips are ahead by more than luck usually explains.') ?></b></li>
                <?php if ($w = $report['winnerChance']): ?>
                    <li><b>Chance typically given to the winner:</b> own view <?= number_format($w['own'], 1) ?>%, market <?= number_format($w['market'], 1) ?>%.
                        <span class="muted-cell">Higher is better.</span></li>
                <?php endif; ?>
            </ul>
        <?php else: ?>
            <p class="muted-cell">The comparison appears here once the first race has a result.</p>
        <?php endif; ?>
        <p class="muted-cell">AI cost of these own views: $<?= number_format($report['cost'], 2) ?></p>
    </section>

    <section class="an-card">
        <h2 class="an-h">Race by race</h2>
        <p class="an-sub">First two picks of each, newest first<?= count($report['list']) > 100 ? ' (the last 100)' : '' ?>.</p>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Start</th><th>Race</th><th>AI's own view</th><th>Current tips</th><th>Market</th><th>Winner</th></tr></thead>
            <tbody>
            <?php foreach (array_slice($report['list'], 0, 100) as $r): ?>
                <tr>
                    <td><time data-utc="<?= esc(str_replace(' ', 'T', $r['start']) . 'Z', 'attr') ?>"><?= esc($r['start']) ?></time></td>
                    <td><?= esc($r['meeting']) ?><br><span class="muted-cell"><?= esc($r['title']) ?></span></td>
                    <?php foreach (['own', 'current', 'market'] as $k): ?>
                        <td><?= $r['picks'][$k] ? '#' . esc(implode(', #', array_slice($r['picks'][$k], 0, HitRule::TOP))) : '—' ?>
                            <?php if (isset($r['hit'][$k])): ?><span class="badge <?= $r['hit'][$k] ? 'badge-success' : 'badge-error' ?>"><?= $r['hit'][$k] ? 'hit' : 'miss' ?></span><?php endif; ?></td>
                    <?php endforeach; ?>
                    <td><?= $r['winners'] ? '#' . esc(implode(', #', $r['winners'])) : '<span class="muted-cell">' . ($r['noResult'] ? 'no result' : 'waiting') . '</span>' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    </section>
    <?php endif; ?>
</section>

<script>
    // Times are stored in UTC: show them in the reader's own time zone
    document.querySelectorAll('.analysis time[data-utc]').forEach(t => {
        t.textContent = new Date(t.dataset.utc).toLocaleString([], { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
    });
</script>
<?= $this->endSection() ?>
