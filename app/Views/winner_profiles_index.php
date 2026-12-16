<?php

use App\Libraries\AnalysisStats;
use App\Libraries\RaceProfiler;
use App\Models\RaceProfileModel;

/** @var array $scope @var array $options @var array $stats @var array $breakdown */

$n        = max(1, $stats['races']);
$pct      = static fn (int $c, int $of) => $of > 0 ? (int) round($c * 100 / $of) : 0;
// "1.6x" against chance, highlighted when clear enough to count (RaceProfileModel::edgeOf)
$lift     = static function (?array $e): string {
    if ($e === null || $e['lift'] === null) {
        return '<span class="muted-cell">—</span>';
    }
    $edge = \App\Models\RaceProfileModel::edgeOf($e);
    $text = esc($e['lift'] . 'x');

    return '<span title="' . esc($e['wins'] . ' winners vs ' . $e['expected'] . ' by chance', 'attr') . '"'
        . ($edge === 'up' ? ' class="wp-up"' : ($edge === 'down' ? ' class="wp-down"' : '')) . '>' . $text . '</span>';
};
$url      = static fn (array $set) => site_url('winner-profiles') . '?' . http_build_query(array_filter(array_merge($scope, $set)));
$labels   = ['meeting' => 'Course', 'distance_band' => 'Distance', 'track' => 'Track', 'race_class' => 'Class'];
$few      = $stats['races'] < RaceProfileModel::MIN_RACES;
?>
<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?>Winner profiles<?= $this->endSection() ?>

<?= $this->section('content') ?>
<section class="panel analysis winner-profiles">
    <div class="panel-head db-head">
        <div>
            <p class="eyebrow">Racing</p>
            <h1 class="h-page">Winner profiles</h1>
        </div>
    </div>

    <p class="an-rule">The types of runner that win, from the profile made of every reviewed race. A <strong>winning type</strong> is the
        winner's market standing, run style (speed map) and recent form, e.g. <em>Favourite · on-pace · in form</em>.
        <strong>In form</strong> = finished in the first 3 at its last start, or won 2 of its last 5. Every user's reviewed races count, each race once.</p>

    <form method="get" action="<?= site_url('winner-profiles') ?>" class="rc-controls an-filters" id="wpFilters" data-no-ajax>
        <label class="an-field"><span class="an-label">Type</span>
            <select name="discipline">
                <option value="">All types</option>
                <?php foreach (AnalysisStats::DISCIPLINES as $k => $label): ?>
                    <option value="<?= $k ?>" <?= $scope['discipline'] === $k ? 'selected' : '' ?>><?= esc($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php foreach ($labels as $k => $label): ?>
            <label class="an-field<?= $k === 'meeting' ? ' an-field-wide' : '' ?>"><span class="an-label"><?= $label ?></span>
                <select name="<?= $k ?>">
                    <option value="">Any <?= strtolower($label) ?></option>
                    <?php foreach ($options[$k] as $v => $count): ?>
                        <option value="<?= esc($v, 'attr') ?>" <?= $scope[$k] === (string) $v ? 'selected' : '' ?>><?= esc($v) ?> (<?= (int) $count ?>)</option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php endforeach; ?>
        <noscript><button type="submit" class="btn-gold btn-inline">Apply</button></noscript>
        <a href="<?= site_url('winner-profiles') ?>" class="an-reset">Reset</a>
    </form>

    <?php if ($stats['races'] === 0): ?>
        <section class="an-card"><p class="muted-cell">No reviewed races match yet. Each post-race review adds a profile here.</p></section>
    <?php else: ?>
        <?php if ($few): ?>
            <p class="flash flash-error">Only <?= (int) $stats['races'] ?> race<?= $stats['races'] === 1 ? '' : 's' ?> match: too few to draw conclusions. Widen the filters.</p>
        <?php endif; ?>

        <section class="an-card">
            <h2 class="an-h">Winning types <span class="rc-count"><?= (int) $stats['races'] ?> races</span></h2>
            <div class="table-wrap"><table class="table wp-types">
                <thead><tr><th>Winning type</th><th class="num">Wins</th><th>Share of winners</th><th class="num" title="Wins ÷ the wins chance alone would give (every runner equally likely)">vs chance</th><th>Examples</th></tr></thead>
                <tbody>
                <?php foreach ($stats['types'] as $t): $p = $pct($t['wins'], $stats['races']); ?>
                    <tr>
                        <td><b><?= esc($t['label']) ?></b></td>
                        <td class="num"><?= (int) $t['wins'] ?></td>
                        <td><span class="wp-bar"><span style="width: <?= $p ?>%"></span></span> <?= $p ?>%</td>
                        <td class="num"><?= $lift($stats['type_edges'][$t['key']] ?? null) ?></td>
                        <td class="muted-cell"><?= esc(implode('; ', $t['examples'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        </section>

        <div class="wp-grid">
            <section class="an-card">
                <h2 class="an-h">How often winners had each trait</h2>
                <p class="an-sub">"vs chance" compares winners with the whole field: 1.5x = winners had the trait 1.5 times as often as
                    chance alone would give (every runner equally likely). Highlighted when clear enough to count<?= $stats['field_races'] < $stats['races'] ? ' (' . (int) $stats['field_races'] . ' of the races have field data)' : '' ?>.</p>
                <table class="table">
                    <thead><tr><th>Trait</th><th class="num">Winners</th><th>Share</th><th class="num">vs chance</th></tr></thead>
                    <tbody>
                    <?php foreach ($stats['traits'] as $t => $c): if (! isset(RaceProfiler::TRAITS[$t])) continue; $p = $pct($c, $stats['races']); ?>
                        <tr><td><?= esc(RaceProfiler::TRAITS[$t]) ?><?= in_array($t, RaceProfiler::AI_TRAITS, true) ? ' <small class="muted-cell">(about the AI, not the runner)</small>' : '' ?></td><td class="num"><?= (int) $c ?></td>
                            <td><span class="wp-bar"><span style="width: <?= $p ?>%"></span></span> <?= $p ?>%</td>
                            <td class="num"><?= $lift($stats['edges'][$t] ?? null) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </section>
            <section class="an-card">
                <h2 class="an-h">The winners</h2>
                <table class="table">
                    <tbody>
                    <?php foreach (['market' => 'In the market', 'barrier' => 'Barrier or box', 'style' => 'Run style', 'pace' => 'Pace of the race'] as $k => $label):
                        $known = array_sum($stats[$k]); if ($known === 0) continue; ?>
                        <tr><th colspan="2"><?= $label ?><?= $known < $stats['races'] ? ' <small class="muted-cell">(known for ' . $known . ')</small>' : '' ?></th></tr>
                        <?php foreach ($stats[$k] as $v => $c): ?>
                            <tr><td><?= esc(ucfirst((string) $v)) ?></td><td><span class="wp-bar"><span style="width: <?= $pct($c, $known) ?>%"></span></span> <?= $pct($c, $known) ?>% <small class="muted-cell">(<?= (int) $c ?>)</small></td></tr>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                    <?php if ($stats['median_odds'] !== null): ?>
                        <tr><th>Median winning price</th><th>$<?= esc(rtrim(rtrim(number_format($stats['median_odds'], 2, '.', ''), '0'), '.')) ?></th></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </section>
        </div>

        <?php foreach ($breakdown as $by => $groups): if (count($groups) < 2) continue; ?>
            <section class="an-card">
                <h2 class="an-h">By <?= strtolower($labels[$by]) ?></h2>
                <div class="table-wrap"><table class="table">
                    <thead><tr><th><?= $labels[$by] ?></th><th class="num">Races</th><th>Most common winning types</th></tr></thead>
                    <tbody>
                    <?php foreach ($groups as $g): ?>
                        <tr>
                            <td><?php if ($g['group'] !== 'not known'): ?><a href="<?= esc($url([$by => $g['group']]), 'attr') ?>"><?= esc($g['group']) ?></a><?php else: ?><span class="muted-cell">not known</span><?php endif; ?></td>
                            <td class="num"><?= (int) $g['races'] ?></td>
                            <td><?= implode(' · ', array_map(static fn ($t) => '<span class="fg-trait">' . esc($t['label']) . ' <small>' . $t['wins'] . '/' . $g['races'] . '</small></span>', $g['types'])) ?>
                                <?= $g['races'] < RaceProfileModel::MIN_RACES ? '<small class="muted-cell">few races</small>' : '' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            </section>
        <?php endforeach; ?>
    <?php endif; ?>
</section>
<script>document.getElementById('wpFilters')?.addEventListener('change', e => e.currentTarget.submit());</script>
<?= $this->endSection() ?>
