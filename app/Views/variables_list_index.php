<?php

use App\Libraries\AnalysisStats;
use App\Libraries\VariableCatalog;
use App\Libraries\VariableService;
use App\Libraries\VariableStats;

/** @var string $disc @var array $stats @var array $settings @var int $missing @var bool $building @var array $use @var bool $isAdmin */

$records = $stats['variables'][$disc] ?? [];
$races   = $stats['races'][$disc] ?? 0;
$all     = VariableCatalog::forType($disc);
$signed  = static fn (float $v, int $dp = 1) => ($v >= 0 ? '+' : '−') . number_format(abs($v), $dp);
$badges  = ['proven' => '<span class="badge badge-success">Proven</span>', 'promising' => '<span class="badge badge-pending">Promising</span>',
    'none' => '<span class="muted-cell">No clear gap</span>', 'few' => '<span class="muted-cell">Too few runners</span>'];
$judged  = array_filter($records, static fn ($r) => $r['verdict'] !== 'few');
$found   = array_filter($records, static fn ($r) => in_array($r['verdict'], ['proven', 'promising'], true));
uasort($found, static fn ($a, $b) => abs($b['z']) <=> abs($a['z']));
$byLuck  = count($judged) * 0.0455 / 2; // |z| of 2 or more, and the same way in both halves
$typeOf  = static fn (string $t) => strlen($t) === 3 ? 'All' : implode(', ', array_map(static fn ($d) => AnalysisStats::DISCIPLINES[$d], str_split($t)));
?>
<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?>Variables<?= $this->endSection() ?>

<?= $this->section('content') ?>
<section class="panel analysis variables" id="variables">
    <div class="panel-head db-head">
        <div>
            <p class="eyebrow">Racing</p>
            <h1 class="h-page">Variables</h1>
        </div>
    </div>

    <p class="an-rule">Every sign the AI checks for each runner before the jump, and whether the market missed it.
        <strong>Won</strong> = how often runners with the sign won. <strong>Odds said</strong> = how often their price at the time expected them to, with the bookmaker's margin taken out.
        A sign can win often and still be useless: only a <strong>gap</strong> between the two means the market did not see it.</p>

    <form method="get" action="<?= site_url('variables') ?>" class="rc-controls an-filters" id="vaFilters" data-no-ajax>
        <label class="an-field"><span class="an-label">Type</span>
            <select name="discipline">
                <option value="">All types</option>
                <?php foreach (AnalysisStats::DISCIPLINES as $k => $label): ?>
                    <option value="<?= $k ?>" <?= $disc === $k ? 'selected' : '' ?>><?= esc($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <noscript><button type="submit" class="btn-gold btn-inline">Apply</button></noscript>
    </form>

    <?php if ($building): ?>
        <p class="ai-note">Past races are being read in the background. Reload this page later to see them counted.</p>
    <?php elseif ($missing): ?>
        <form method="post" action="<?= site_url('variables/build') ?>" data-no-ajax class="ai-note">
            <?= csrf_field() ?>
            <?= $missing ?> finished race<?= $missing === 1 ? ' is' : 's are' ?> not counted yet. The feed drops a race after about two weeks, so read them before then.
            <button class="btn-ghost">Read past races</button> <span class="muted-cell">No AI cost.</span>
        </form>
    <?php endif; ?>

    <section class="an-card">
        <h2 class="an-h">What the market did not see <span class="rc-count"><?= $races ?> race<?= $races === 1 ? '' : 's' ?></span></h2>
        <?php if ($found === []): ?>
            <p class="muted-cell"><?= $races ? 'Nothing yet: over these races no variable shows a clear gap.' : 'No race is counted yet.' ?></p>
        <?php else: ?>
            <ul class="insights-improve">
                <?php foreach ($found as $key => $r): ?>
                    <li><?= $badges[$r['verdict']] ?> <b><?= esc(VariableCatalog::ALL[$key][1]) ?>:</b>
                        won <?= $r['rate'] ?>%, the odds said <?= $r['expectedRate'] ?>% (<?= $r['runners'] ?> runners).
                        <span class="muted-cell">The market rates them too <?= $r['gap'] > 0 ? 'low' : 'high' ?>.</span></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <p class="an-sub"><b>Proven</b> = 100 or more runners, a gap too big for luck, and the same in the earlier and the later races.
            <b>Promising</b> = <?= VariableStats::MIN_PROMISING ?> or more runners and a smaller gap: keep watching.
            <?php if ($judged !== []): ?>With <?= count($judged) ?> variables judged here, expect about <?= max(1, (int) round($byLuck)) ?> to look promising by luck alone.<?php endif; ?></p>
    </section>

    <form method="post" action="<?= site_url('admin/variables') ?>" data-no-ajax>
        <?= csrf_field() ?>
        <?php if ($isAdmin): ?>
            <section class="an-card va-save">
                <label><input type="checkbox" name="enabled" value="1" <?= $settings['enabled'] ? 'checked' : '' ?>> <b>Give the variables to the AI</b></label>
                <p class="an-sub">New race analyses get the ticked variables of each runner with their record. The AI may move a runner freely for a proven one,
                    by at most <?= VariableService::PROMISING_MAX ?> points for a promising one, and not at all for the others on their own.</p>
                <button class="btn-gold btn-inline">Save</button>
            </section>
        <?php elseif (! $settings['enabled']): ?>
            <p class="ai-note">An admin has switched the variables off: the AI does not get them now.</p>
        <?php endif; ?>

        <?php foreach (VariableCatalog::GROUPS as $group => [$title, $about]):
            $list = array_filter($all, static fn ($v) => $v[0] === $group);
            $off  = array_filter(VariableCatalog::ALL, static fn ($v, $k) => ! isset($all[$k]) && $v[0] === $group && ! in_array($k, $settings['off'], true), ARRAY_FILTER_USE_BOTH);
            foreach ($isAdmin ? array_keys($off) : [] as $k): // not shown for this race type: keep them as they are ?>
                <input type="hidden" name="on[]" value="<?= $k ?>">
            <?php endforeach;
            if ($list === []) { continue; } ?>
            <section class="an-card">
                <h2 class="an-h"><?= esc($title) ?></h2>
                <p class="an-sub"><?= esc($about) ?></p>
                <div class="table-wrap"><table class="table an-group an-stack va-table">
                    <thead><tr><th>Variable</th><th class="num">Runners</th><th class="num">Won</th><th class="num">Odds said</th>
                        <th class="num" title="Won minus what the odds said, in percentage points">Gap</th>
                        <th class="num" title="Profit or loss on the same win bet on every one of them, at the odds when analysed">Return</th><th>Verdict</th><th>AI</th></tr></thead>
                    <tbody>
                    <?php foreach ($list as $key => [, $label, $meaning, $types]): $r = $records[$key] ?? null; $on = ! in_array($key, $settings['off'], true); ?>
                        <tr>
                            <th scope="row" class="an-name"><?= esc($label) ?><small class="muted-cell va-what"><?= esc($meaning) ?><?= $disc === '' && strlen($types) < 3 ? ' · ' . esc($typeOf($types)) : '' ?></small></th>
                            <?php if ($r === null): ?>
                                <td class="num" data-label="Runners">0</td><td class="num va-none">—</td><td class="num va-none">—</td><td class="num va-none">—</td><td class="num va-none">—</td>
                                <td data-label="Verdict"><span class="muted-cell">Not seen yet</span></td>
                            <?php else: $clear = isset($found[$key]); ?>
                                <td class="num" data-label="Runners"><?= $r['runners'] ?></td>
                                <td class="num" data-label="Won"><?= number_format($r['rate'], 1) ?>%</td>
                                <td class="num" data-label="Odds said"><?= number_format($r['expectedRate'], 1) ?>%</td>
                                <td class="num" data-label="Gap"><span class="<?= $clear ? ($r['gap'] > 0 ? 'wp-up' : 'wp-down') : '' ?>"><?= $signed($r['gap']) ?></span></td>
                                <td class="num" data-label="Return"><?= $signed($r['return'], 0) ?>%</td>
                                <td data-label="Verdict"><?= $badges[$r['verdict']] ?></td>
                            <?php endif; ?>
                            <td data-label="AI"><?php if ($isAdmin): ?><input type="checkbox" name="on[]" value="<?= $key ?>" aria-label="Give to the AI: <?= esc($label, 'attr') ?>" <?= $on ? 'checked' : '' ?>><?php
                                else: ?><?= $on ? 'Used' : '<span class="muted-cell">Off</span>' ?><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            </section>
        <?php endforeach; ?>
    </form>

    <?php $us = $use['stats']; $mk = $us['market']; ?>
    <section class="an-card">
        <h2 class="an-h">Does the AI use them well? <span class="rc-count"><?= $us['races'] ?> analys<?= $us['races'] === 1 ? 'is' : 'es' ?></span></h2>
        <?php if (! $us['races']): ?>
            <p class="muted-cell">No analysis made with the variables has a result yet. This fills up as new analyses are made and their races run.</p>
        <?php else: ?>
            <p class="an-sub">Your analyses made with the variables: <b><?= $us['hits'] ?></b> hits in <?= $us['races'] ?>.
                <?php if ($mk['races']): ?>Of the <?= $mk['races'] ?> that had odds, the AI hit <?= $mk['aiHits'] ?> and the market alone <?= $mk['hits'] ?>.<?php endif; ?></p>
            <?php if ($use['moves']): ?>
            <div class="table-wrap"><table class="table an-group an-stack">
                <thead><tr><th>Variable the AI named</th><th>Moved</th><th class="num">Runners</th><th class="num">Won</th><th class="num">Odds said</th></tr></thead>
                <tbody>
                <?php foreach ($use['moves'] as $m): ?>
                    <tr><th scope="row" class="an-name"><?= esc(VariableCatalog::ALL[$m['key']][1] ?? $m['key']) ?></th>
                        <td data-label="Moved"><?= $m['side'] === 'up' ? 'Up' : 'Down' ?></td><td class="num" data-label="Runners"><?= $m['runners'] ?></td>
                        <td class="num" data-label="Won"><?= $m['won'] ?></td><td class="num" data-label="Odds said"><?= number_format($m['expected'], 1) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <p class="an-sub">Moved up is right when more won than the odds said; moved down when fewer did. Under <?= VariableService::MIN_USES ?> runners says little.</p>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <p class="an-sub">The AI also reads the runner and race comments, breeding, gear, weather and rail position. Those are words, not signs a runner has or has not, so they are not counted here.</p>
</section>
<script>document.getElementById('vaFilters')?.addEventListener('change', e => e.currentTarget.submit());</script>
<?= $this->endSection() ?>
