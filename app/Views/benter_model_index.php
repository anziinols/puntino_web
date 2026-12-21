<?php

use App\Libraries\AnalysisStats;
use App\Libraries\BenterModel;
use App\Libraries\ResearchPullService;

/** @var string $type @var array|null $model @var int $races @var array<array> $upcoming @var int|null $pulledAt @var array|null $race @var string $raceId @var list<array> $predictions @var string|null $feedError @var array|null $progress */

$pct    = static fn (?float $v, int $d = 1) => $v === null ? '—' : number_format($v * 100, $d) . '%';
$signed = static fn (?float $v) => $v === null ? '—' : ($v > 0 ? '+' : '') . number_format($v * 100, 1) . '%';
$url    = static fn (array $q) => site_url('benter') . '?' . http_build_query($q);
$h      = $model['holdout'] ?? null;
$proven = ! empty($h['proven']);
$running = ($progress['status'] ?? '') === 'running';
?>
<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?>Benter model<?= $this->endSection() ?>

<?= $this->section('content') ?>
<section class="panel analysis benter" id="benter"
         data-update-url="<?= esc(site_url('benter/update'), 'attr') ?>"
         data-status-url="<?= esc(site_url('benter/status'), 'attr') ?>"
         data-running="<?= $running ? '1' : '0' ?>">
    <div class="panel-head db-head">
        <div>
            <p class="eyebrow">Racing</p>
            <h1 class="h-page">Benter model</h1>
        </div>
    </div>

    <p class="an-rule">Bill Benter's two-stage model. <strong>Stage one</strong> rates every runner on form, class, speed, barrier and run style,
        without looking at prices. <strong>Stage two</strong> blends that with the market's chances. Races are split in time order: the oldest
        half trains stage one, the next quarter sets the blend, and the newest quarter, which the model never saw, tests it.</p>

    <nav class="rc-controls" aria-label="Race type">
        <?php foreach (AnalysisStats::DISCIPLINES as $k => $label): ?>
            <a href="<?= esc($url(['type' => $k]), 'attr') ?>" class="<?= $k === $type ? 'btn-gold' : 'btn-ghost' ?> btn-inline" <?= $k === $type ? 'aria-current="page"' : '' ?>><?= esc($label) ?></a>
        <?php endforeach; ?>
    </nav>

    <?php if ($model !== null && ! $proven): ?>
        <p class="flash flash-error" role="status">This model has <strong>not shown it can beat the market</strong> on its test races. Treat its value and stakes as an experiment, not as bets.</p>
    <?php endif; ?>
    <?php if ($feedError !== null): ?>
        <p class="flash flash-error" role="alert"><?= esc($feedError) ?></p>
    <?php endif; ?>

    <?php if ($race !== null): ?>
        <section class="an-card">
            <h2 class="an-h"><?= esc($race['meeting'] . ' ' . $race['title']) ?></h2>
            <?php if ($model === null): ?>
                <p class="muted-cell">Train the <?= esc(strtolower(AnalysisStats::DISCIPLINES[$type])) ?> model first (Update and train, below).</p>
            <?php elseif ($predictions === []): ?>
                <p class="muted-cell">This race has no runners.</p>
            <?php else: ?>
                <?php if (! empty($race['resulted'])): ?><p class="an-sub">This race has been run: prices are its final ones.</p><?php endif; ?>
                <?php if ($predictions[0]['combined'] === null): ?><p class="an-sub">Not every runner has a price yet, so only the stage one chances can be shown.</p><?php endif; ?>
                <div class="table-wrap"><table class="table">
                    <thead><tr><th>Runner</th><th class="num">Odds</th><th class="num" title="Stage one: form, class, speed, barrier, run style">Fundamental</th>
                        <th class="num" title="What the prices imply, bookmaker margin removed">Market</th><th class="num" title="Stage two: both blended">Combined</th>
                        <th class="num" title="Combined chance × odds − 1">Expected value</th><th class="num" title="<?= BenterModel::KELLY ?> of the full Kelly stake, from <?= BenterModel::MIN_EDGE * 100 ?>% expected value">Stake (% of bankroll)</th></tr></thead>
                    <tbody>
                    <?php foreach ($predictions as $p): ?>
                        <tr><td><b><?= esc($p['n']) ?></b> <?= esc($p['name']) ?></td><td class="num"><?= $p['odds'] === null ? '—' : '$' . number_format($p['odds'], 2) ?></td>
                            <td class="num"><?= $pct($p['fundamental']) ?></td><td class="num"><?= $pct($p['market']) ?></td><td class="num"><b><?= $pct($p['combined']) ?></b></td>
                            <td class="num"><span class="<?= $proven && $p['ev'] >= BenterModel::MIN_EDGE ? 'wp-up' : '' ?>"><?= $signed($p['ev']) ?></span></td>
                            <td class="num"><?= $p['stake'] ? $pct($p['stake'], 2) : '—' ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <section class="an-card">
        <h2 class="an-h">Next <?= esc(strtolower(AnalysisStats::DISCIPLINES[$type])) ?> races</h2>
        <form method="post" action="<?= site_url('benter/races') ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="type" value="<?= esc($type, 'attr') ?>">
            <button type="submit" class="btn-gold btn-inline"><?= $pulledAt === null ? 'Pull races' : 'Pull again' ?></button>
        </form>
        <?php $ago = $pulledAt === null ? 0 : (int) round((time() - $pulledAt) / 60); ?>
        <p class="an-sub"><?= $pulledAt === null ? 'Click Pull races to get the next open races from the racing feed.' : 'Pulled ' . ($ago < 1 ? 'just now' : $ago . ' min ago') . '.' ?></p>
        <?php if ($pulledAt === null): ?>
        <?php elseif ($upcoming === []): ?>
            <p class="muted-cell">No open races left in this list.</p>
        <?php else: ?>
            <div class="table-wrap"><table class="table">
                <thead><tr><th></th><th>Race</th><th class="num">Starts in</th></tr></thead>
                <tbody>
                <?php foreach ($upcoming as $r): $min = max(0, (int) round(($r['start'] - time()) / 60)); ?>
                    <tr><td><a href="<?= esc($url(['type' => $type, 'race' => $r['id']]), 'attr') ?>" <?= $r['id'] === $raceId ? 'aria-current="true"' : '' ?>>Predict</a></td>
                        <td><?= esc("{$r['meeting']} R{$r['number']}") ?> <small class="muted-cell"><?= esc(trim($r['name'] . ' · ' . $r['country'], ' ·')) ?></small></td>
                        <td class="num"><?= $min >= 60 ? intdiv($min, 60) . 'h ' . ($min % 60) . 'm' : $min . 'm' ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </section>

    <section class="an-card">
        <h2 class="an-h">The <?= esc(strtolower(AnalysisStats::DISCIPLINES[$type])) ?> model</h2>
        <p class="an-sub"><?php if ($model === null): ?>Not trained yet.<?php else: ?>Trained <?= esc($model['trained_at']) ?> UTC on <?= number_format($model['races']['all']) ?> races
            (<?= esc($model['dates']['first'] . ' to ' . $model['dates']['last']) ?>).<?php endif; ?>
            <?= number_format($races) ?> past races are saved to train on (at least <?= BenterModel::MIN_RACES ?> needed; thousands give a far more reliable model).
            Updating pulls the newest races not saved yet, up to the number you choose, then trains on every saved race. 1,000 races take roughly 15-20 minutes; 0 trains straight away without pulling.
            The racing feed only keeps the last 2 weeks.</p>
        <form id="btUpdate" class="rc-controls an-filters" data-no-ajax>
            <input type="hidden" name="type" value="<?= esc($type, 'attr') ?>">
            <label class="an-field"><span class="an-label">New races to pull</span>
                <input type="number" name="limit" class="rc-input" required min="0" max="<?= ResearchPullService::MAX_LIMIT ?>" step="1" value="<?= ResearchPullService::DEFAULT_LIMIT ?>"></label>
            <button type="submit" class="btn-gold btn-inline" <?= $running ? 'disabled' : '' ?>>Update and train</button>
        </form>
        <div id="btStatus" class="an-settle" role="status" <?= $progress ? '' : 'hidden' ?>>
            <span class="ai-spinner" aria-hidden="true" <?= $running ? '' : 'hidden' ?>></span>
            <span id="btStatusText"><?= esc($progress['message'] ?? '') ?></span>
        </div>
    </section>

    <?php if ($model !== null): ?>
        <div class="wp-grid">
            <section class="an-card">
                <h2 class="an-h">Test on unseen races <span class="rc-count"><?= number_format($model['races']['holdout']) ?> races from <?= esc($model['dates']['holdout']) ?></span></h2>
                <div class="table-wrap"><table class="table">
                    <thead><tr><th>Chances from</th><th class="num">Top pick won</th><th class="num" title="Your hit rule">Winner in top 2</th><th class="num" title="Share of the uncertainty about the winner explained: higher is better (McFadden's R²)">Accuracy (R²)</th></tr></thead>
                    <tbody>
                    <?php foreach (['fundamental' => 'Fundamental (stage one)', 'market' => 'Market alone', 'combined' => 'Combined (stage two)'] as $k => $label): ?>
                        <tr><td><?= $label ?></td><td class="num"><?= $pct($h[$k]['top1'], 0) ?></td><td class="num"><?= $pct($h[$k]['top2'], 0) ?></td><td class="num"><?= number_format($h[$k]['r2'], 4) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
                <p class="an-sub">Combined against the market: <strong><?= ($h['t'] > 0 ? '+' : '') . number_format($h['t'], 1) ?></strong> standard errors
                    (<?= $proven ? 'clearly better' : 'needs +' . BenterModel::PROVEN_T . ' to count as proven' ?>).</p>
                <p class="an-sub"><?php if ($h['bets'] > 0): ?>Betting $1 on the best value in each test race: <?= number_format($h['bets']) ?> bets, <?= number_format($h['won']) ?> won,
                    return <strong><?= $signed($h['roi']) ?></strong>; with quarter Kelly stakes the bankroll changed <strong><?= $signed($h['bank']) ?></strong>.
                    This assumes the final prices were available.<?php else: ?>No test race offered <?= BenterModel::MIN_EDGE * 100 ?>% expected value.<?php endif; ?></p>
            </section>
            <section class="an-card">
                <h2 class="an-h">What the model weighs</h2>
                <p class="an-sub">Blend: fundamental α = <?= number_format($model['alpha'], 2) ?>, market β = <?= number_format($model['beta'], 2) ?>.
                    An α near 0 means form adds nothing the prices do not already know. Weights below are per typical difference between runners.</p>
                <table class="table">
                    <thead><tr><th>Input</th><th class="num">Weight</th></tr></thead>
                    <tbody>
                    <?php $w = $model['weights']; uasort($w, static fn ($a, $b) => abs($b) <=> abs($a)); $names = BenterModel::features($type);
                    foreach ($w as $k => $v): ?>
                        <tr><td><?= esc($names[$k] ?? $k) ?></td><td class="num"><?= ($v > 0 ? '+' : '') . number_format($v, 3) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </section>
        </div>
    <?php endif; ?>
</section>
<script src="<?= asset_url('public/js/benter.js') ?>"></script>
<?= $this->endSection() ?>
