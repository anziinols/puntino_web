<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?>Guidelines<?= $this->endSection() ?>

<?= $this->section('content') ?>
<?php
use App\Libraries\GuidelineUpdater as Updater;

$guidelineDraft = ($draft['target'] ?? '') === 'guidelines' ? $draft : null;
$scopes         = \App\Libraries\ReviewInsightsService::SCOPES;
$utcIso         = static fn (?string $utc) => $utc ? gmdate('Y-m-d\TH:i:s\Z', strtotime($utc . ' UTC')) : '';
$localTime      = static fn (?string $utc) => $utc ? '<time data-utc="' . esc($utcIso($utc), 'attr') . '">' . esc(date('d M Y, H:i', strtotime($utc))) . ' UTC</time>' : '';
// Which reviews a run read: used by the guideline update and the review analysis
$rangeNote      = static fn (array $range, int $n) => 'Read ' . $n . ' review' . ($n === 1 ? '' : 's') . ' '
    . ($range['from'] ? 'written from ' . $localTime($range['from']) : 'from any time') . ' to ' . $localTime($range['to']) . ($range['market_only'] ? ', market-baseline analyses only' : '') . '.'
    . ($range['first'] ? ' Reviews found: ' . $localTime($range['first']) . ' – ' . $localTime($range['last']) . '.' : '')
    . (! empty($range['capped']) ? ' More reviews matched than the ' . (int) $config->insightsMaxReviews . ' read; the oldest were left out.' : '');
$runForm        = static fn (string $action, string $button, string $busy, string $title, ?string $model, ?int $max = null) => view('admin_guidelines_run_form', [
    'action' => $action, 'button' => $button, 'busy' => $busy, 'ready' => $reviewCount && $model, 'default' => $utcIso($defaultFrom), 'max' => $max ?? $config->insightsMaxReviews,
    'title'  => ! $reviewCount ? 'No reviews yet' : ($model ? $title : 'Choose a model first'),
], ['saveData' => false]);
$statusBadge    = static fn (string $status) => '<span class="badge ' . Updater::STATUSES[$status][1] . '" title="' . esc(Updater::STATUSES[$status][2], 'attr') . '">' . Updater::STATUSES[$status][0] . '</span>';
$scoreBadge     = static fn (array $w) => '<span class="badge ' . ($w['score'] > 0 ? 'badge-success' : ($w['score'] < 0 ? 'badge-error' : 'badge-user')) . '" title="Helped minus hurt">Score '
    . ($w['score'] > 0 ? '+' : '') . $w['score'] . '</span>';
$versionTable   = static fn (array $lineage) => view('admin_guidelines_versions', ['lineage' => $lineage, 'statusBadge' => $statusBadge, 'scoreBadge' => $scoreBadge], ['saveData' => false]);
?>
<section class="panel">
    <div class="panel-head">
        <div>
            <p class="eyebrow">Racing</p>
            <h1 class="h-page">Guidelines</h1>
        </div>
    </div>
    <p class="lead-sm">What the system has learnt from post-race reviews. The guidelines are added to every race analysis: general ones for every race, race-type ones for that type only.</p>

    <div class="sys-card">
        <h2>Guidelines in use</h2>
        <p class="note">
            <?php if ($guidelines): ?>
                <?= count($guidelines['list']) ?> guidelines · <?= $guidelines['model'] ? 'learned from ' . (int) $guidelines['review_count'] . ' reviews by ' . esc($guidelines['model']) : 'edited by hand' ?>
                · <?= esc(date('d M Y, H:i', strtotime($guidelines['created_at']))) ?>
                · <?= $settings['enabled'] ? '<span class="badge badge-success">Attached to race analysis</span>' : '<span class="badge badge-pending">Not attached (feature off)</span>' ?>
            <?php else: ?>
                No guidelines yet.
            <?php endif; ?>
            <?= (int) $reviewCount ?> post-race review<?= $reviewCount === 1 ? '' : 's' ?> available.
        </p>

        <?php if ($guidelines && $guidelines['list']): ?>
            <ol class="insights-list">
                <?php foreach ($guidelines['list'] as $g): ?>
                    <li><?php if ($g['applies_to'] !== 'all'): ?><span class="badge insights-scope"><?= esc(\App\Libraries\ReviewInsightsService::scopeName($g)) ?></span> <?php endif; ?><?= esc($g['text']) ?><?php if (isset($g['support'])): ?> <small class="muted-cell">(<?= (int) $g['support'] ?> reviews<?= ! empty($g['verified']) ? ', counted from tags' : (array_key_exists('verified', $g) ? ', AI estimate' : '') ?>)</small><?php endif; ?><?php if (! empty($g['tag'])): ?> <span class="badge insights-scope" title="Error tag this guideline corrects"><?= esc(str_replace('_', ' ', $g['tag']) . (! empty($g['direction']) ? ' · ' . $g['direction'] : '')) ?></span><?php endif; ?>
                        <?php if ($own = Updater::lineageOf($live['lineages'] ?? [], $g['text'])): ?>
                            <?php $n = array_search(Updater::key($g['text']), array_column($own['versions'], 'key'), true); $w = $own['versions'][$n]; $r = $w['record']; ?>
                            <div class="gl-meta"><?= $statusBadge($w['status']) ?> <?= $scoreBadge($w) ?> <span class="badge insights-scope">v<?= $n + 1 ?></span>
                                <small class="muted-cell"><?= empty($r['cited']) ? 'Given to ' . (int) ($r['attached'] ?? 0) . ' reviewed races, not cited yet' : 'Cited in ' . (int) $r['cited'] . ' of ' . (int) $r['attached'] . ' races: tips hit ' . (int) $r['hit_pct'] . '% (usual ' . (int) $r['usual_pct'] . '%), helped ' . (int) $r['helped'] . ', hurt ' . (int) $r['hurt'] . ', no effect ' . (int) $r['no_effect'] ?><?= empty($r['scored']) ? '' : ' · importance ' . $r['importance'] . '/10 on average over ' . (int) $r['scored'] . ' races'
                                    . ($r['too_high'] + $r['too_low'] ? ' (reviews: ' . (int) $r['too_high'] . ' too high, ' . (int) $r['too_low'] . ' too low)' : '') ?></small></div>
                            <?php if (count($own['versions']) > 1): ?>
                                <details><summary class="link">Versions (<?= count($own['versions']) ?>)</summary><?= $versionTable($own) ?></details>
                            <?php endif; ?>
                        <?php endif; ?></li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>

        <?php if (! empty($live['lineages'])): ?>
            <details class="mt">
                <summary class="link">What the scores and statuses mean</summary>
                <p class="note">Score = times the reviews said it helped, minus times it hurt; no effect counts 0. A guideline is judged once
                    <?= (int) $config->insightsTrackMin ?> reviewed races have cited it. It is retired by the next update after it hurt <?= (int) $config->insightsRetireHurt ?> or more times and
                    at least twice as often as it helped while its tips hit less than usual, or once <?= (int) $config->insightsMaxFailed ?> of its versions have failed. Every new wording is a new version with its own score; only the best version of a guideline stays in use.</p>
                <ul class="insights-improve">
                    <?php foreach (Updater::STATUSES as $key => [, , $means]): ?><li><?= $statusBadge($key) ?> <?= esc($means) ?></li><?php endforeach; ?>
                </ul>
            </details>
        <?php endif; ?>

        <?php $gone = array_filter($live['lineages'] ?? [], static fn ($f) => $f['active'] === []); ?>
        <?php if ($gone): ?>
            <?php usort($gone, static fn ($a, $b) => strcmp((string) $b['last'], (string) $a['last'])); ?>
            <details class="mt">
                <summary class="link">Guidelines no longer in use (<?= count($gone) ?>)</summary>
                <ul class="insights-improve">
                    <?php foreach ($gone as $f): ?>
                        <?php $w = end($f['versions']); ?>
                        <li><span class="badge insights-scope"><?= ['merged' => 'merged', 'hand' => 'removed by hand', 'failed' => 'retired'][$f['end']] ?? 'dropped by an update' ?></span>
                            <?= $statusBadge($w['status']) ?> <?= $scoreBadge($w) ?> <?= esc($w['text']) ?>
                            <?php if ($f['last']): ?><small class="muted-cell">(until <?= esc(date('d M Y', strtotime($f['last']))) ?>)</small><?php endif; ?>
                            <details><summary class="link">Versions (<?= count($f['versions']) ?>)</summary><?= $versionTable($f) ?></details></li>
                    <?php endforeach; ?>
                </ul>
            </details>
        <?php endif; ?>

        <details class="mt" id="edit-guidelines" <?= $guidelineDraft ? 'open' : '' ?>>
            <summary class="link">Edit guidelines by hand</summary>
            <?php if ($guidelineDraft): ?>
                <p class="ai-note mt"><strong>AI draft, not saved yet.</strong> <?= esc($guidelineDraft['summary']) ?></p>
            <?php endif; ?>
            <form action="<?= site_url('admin/guidelines') ?>" method="post" class="mt">
                <?= csrf_field() ?>
                <?php if ($guidelineDraft): ?><input type="hidden" name="from_draft" value="1"><?php endif; ?>
                <label class="block-label">One guideline per line. Start a line with [T], [H] or [G] for thoroughbred, harness or greyhound races only, and add a distance band for one distance only: [T staying], [H long], [G short] (T: short sprint, sprint, middle, staying; H: sprint, middle, long; G: short, middle, long).
                    <textarea name="guidelines" class="sys-input wide" rows="12" maxlength="20000"><?= esc($guidelineDraft['text'] ?? \App\Libraries\ReviewInsightsService::toText($guidelines['list'] ?? [])) ?></textarea>
                </label>
                <p class="note">
                    "Analyse reviews" and the review trigger build on this list, including lines you add here. A guideline you remove here is not
                    brought back by them.
                </p>
                <button type="submit" class="btn-ghost">Save as new version</button>
            </form>
        </details>

        <?php if (count($history) > 1): ?>
            <details class="mt">
                <summary class="link">Version history</summary>
                <div class="table-wrap mt">
                    <table class="table">
                        <thead><tr><th>Saved</th><th>By</th><th>Source</th><th class="num">Reviews</th><th>What changed</th></tr></thead>
                        <tbody>
                        <?php foreach ($history as $h): ?>
                            <tr>
                                <td class="muted-cell"><?= esc(date('d M Y, H:i', strtotime($h['created_at']))) ?></td>
                                <td><?= esc($h['created_by_name'] ?: ($h['created_by_username'] ?? '—')) ?></td>
                                <td class="mono"><?= esc($h['model'] ?? 'by hand') ?></td>
                                <td class="num"><?= (int) $h['review_count'] ?></td>
                                <td class="muted-cell"><?= esc($h['summary'] ?? '') ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </details>
        <?php endif; ?>
    </div>

    <div class="sys-card">
        <h2>Update guidelines</h2>
        <p class="note">Works only on the guidelines: checks each one against the reviews, and refines, adds or brings back guidelines where the records show a need.</p>
        <?= $runForm('admin/guidelines/generate', $guidelines ? 'Update guidelines' : 'Create guidelines', 'Updating guidelines…', 'Read the chosen reviews and update the guidelines', $model) ?>

        <?php if ($guidelines && $guidelines['summary']): ?>
            <p class="ai-note"><?= esc($guidelines['summary']) ?></p>
        <?php endif; ?>

        <?php if ($range = $guidelines['reportData']['range'] ?? null): ?>
            <p class="note"><?= $rangeNote($range, (int) $guidelines['review_count']) ?></p>
        <?php endif; ?>

        <?php if ($checked = $guidelines['reportData']['checked'] ?? null): ?>
            <p class="ai-note"><strong>No update needed.</strong> Last checked
                <?= $localTime($checked['at']) ?>
                against <?= (int) $checked['reviews'] ?> reviews: every guideline was kept as it is.</p>
            <?php if ($checked['refused']): ?>
                <ul class="insights-improve">
                    <?php foreach ($checked['refused'] as $c): ?>
                        <li><span class="badge insights-scope">not done</span> <?= esc($c['text']) ?><br><small class="muted-cell"><?= esc($c['reason']) ?></small></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        <?php endif; ?>

        <?php if (isset($guidelines['reportData']['changes'])): ?>
            <?php $changes = $guidelines['reportData']['changes']; ?>
            <h3 class="insights-sub">What the last update changed</h3>
            <?php if ($changes === []): ?><p class="note">Nothing: every guideline was kept as it was.</p><?php endif; ?>
            <ul class="insights-improve">
                <?php foreach (['restored' => 'brought back', 'refined' => 'refined', 'reverted' => 'earlier wording back', 'merged' => 'merged', 'added' => 'added', 'retired' => 'retired', 'refused' => 'not done'] as $kind => $label): ?>
                    <?php foreach ($changes[$kind] ?? [] as $c): ?>
                        <li><span class="badge insights-scope"><?= esc($label) ?></span> <?= esc($c['to'] ?? $c['text']) ?>
                            <?php if (isset($c['from'])): ?><br><small class="muted-cell">Was: <?= esc($c['from']) ?></small><?php endif; ?>
                            <?php if (! empty($c['record'])): ?><br><small class="muted-cell">Cited in <?= (int) $c['record']['cited'] ?> races: tips hit <?= (int) $c['record']['hit_pct'] ?>% (usual <?= (int) $c['record']['usual_pct'] ?>%), helped <?= (int) $c['record']['helped'] ?>, hurt <?= (int) $c['record']['hurt'] ?>.</small><?php endif; ?>
                            <?php if (! empty($c['reason'])): ?><br><small class="muted-cell"><?= esc($c['reason']) ?></small><?php endif; ?></li>
                    <?php endforeach; ?>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php if ($trigger): ?>
            <h3 class="insights-sub">Review trigger</h3>
            <p class="note">
                The decision model sorts each review's recommendations into the mistake categories. Since the current guidelines
                <?= $trigger['since'] ? '(' . esc(date('d M Y, H:i', strtotime($trigger['since']))) . ' UTC)' : '' ?>:
                <?= (int) $trigger['classified'] ?> of <?= (int) $trigger['reviews'] ?> reviews sorted.
                A category in <?= (int) $config->reviewTriggerMin ?> or more reviews starts a background run that reviews the other resulted races and updates the guidelines.
                <?= $trigger['running'] ? '<span class="badge badge-pending">Running now</span>' : '' ?>
            </p>
            <?php if ($trigger['counts']): ?>
                <ul class="insights-improve">
                    <?php foreach ($trigger['counts'] as $theme => $n): ?>
                        <li><span class="badge <?= $n >= $config->reviewTriggerMin ? 'insights-prio insights-prio-high' : 'insights-scope' ?>"><?= (int) $n ?> / <?= (int) $config->reviewTriggerMin ?></span>
                            <?= esc(str_replace('_', ' ', $theme)) ?> <small class="muted-cell"><?= esc($config->reviewErrorTags[$theme] ?? '') ?></small></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php if (! empty($guidelines['reportData']['focus'])): ?>
                <p class="note">The current guidelines were updated by the trigger for:
                    <?= esc(implode(', ', array_map(static fn ($t, $n) => str_replace('_', ' ', $t) . " ({$n} reviews)", array_keys($guidelines['reportData']['focus']), $guidelines['reportData']['focus']))) ?>.</p>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <div class="sys-card">
        <h2>Review analysis</h2>
        <p class="note">
            Reads the reviews and reports how the tips are doing, with suggested updates and fixes to the system for you to decide on. It never changes the guidelines.
            Model: <span class="mono"><?= esc($reportModel ?? 'not set') ?></span> · <a href="<?= site_url('admin/ai/features/' . \App\Libraries\ReviewAnalysisService::FEATURE) ?>" class="link">settings and prompt</a>
        </p>
        <?= $runForm('admin/guidelines/analyse', 'Analyse reviews', 'Analysing reviews…', 'Read the chosen reviews and suggest system improvements', $reportModel, 0) ?>

        <?php if ($saved = $report): ?>
            <?php $report = $saved['reportData']; ?>
            <p class="note">Last analysis: <?= $localTime($saved['created_at']) ?><?= $saved['model'] ? ' by ' . esc($saved['model']) : '' ?>.
                <?= ! empty($report['range']) ? $rangeNote($report['range'], (int) $saved['review_count']) : '' ?></p>
            <?php
            $a   = $report['stats']['analysis'] ?? [];
            $mk  = $report['stats']['market'] ?? null; // reports made before the market stats have none
            $pct = static fn ($v) => $v === null ? '—' : $v . '%';
            ?>
            <h3 class="insights-sub">Performance</h3>
            <div class="insights-stats">
                <div class="insights-stat"><span class="fg-label">Tips hit</span><b><?= $pct($a['hit_rate_pct'] ?? null) ?></b><small><?= (int) ($a['hits'] ?? 0) ?> of <?= (int) ($a['reviews'] ?? 0) ?> races</small></div>
                <div class="insights-stat"><span class="fg-label">Pick 1 won</span><b><?= $pct($a['top_pick_rate_pct'] ?? null) ?></b><small><?= (int) ($a['top_pick_won'] ?? 0) ?> races</small></div>
                <?php if (isset($a['quinella_hits'])): // reports made before these were counted have none ?>
                    <div class="insights-stat"><span class="fg-label">Quinella hits</span><b><?= (int) $a['quinella_hits'] ?></b><small>picks 1 and 2 ran 1st and 2nd, any order</small></div>
                    <div class="insights-stat"><span class="fg-label">Trifecta hits</span><b><?= (int) $a['trifecta_hits'] ?></b><small>in order · <?= (int) $a['trifecta_hits_any_order'] ?> boxed (any order)</small></div>
                <?php endif; ?>
                <?php if ($mk): ?>
                    <div class="insights-stat"><span class="fg-label">Pick 1 vs favourite</span><b><?= $pct($mk['pick1_rate_pct']) ?> vs <?= $pct($mk['favourite_rate_pct']) ?></b><small>over <?= (int) $mk['races_with_odds'] ?> races with odds recorded</small></div>
                    <div class="insights-stat"><span class="fg-label">Pick 1 off the favourite</span><b><?= (int) $mk['pick1_off_favourite'] ?> races</b><small>pick 1 won <?= (int) $mk['off_favourite_pick1_won'] ?> · favourite won <?= (int) $mk['off_favourite_favourite_won'] ?></small></div>
                    <div class="insights-stat"><span class="fg-label">No odds at analysis</span><b><?= (int) $mk['races_without_odds'] ?> races</b><small>pick 1 won <?= $pct($mk['without_odds_pick1_rate_pct']) ?> · hit <?= $pct($mk['without_odds_hit_rate_pct']) ?></small></div>
                    <?php if (isset($mk['error_score_final'])): ?>
                        <div class="insights-stat"><span class="fg-label">Error score vs market</span><b><?= esc((string) $mk['error_score_final']) ?> vs <?= esc((string) $mk['error_score_market']) ?></b>
                            <small>lower is better · <?= $mk['error_vs_market_pct'] >= 0 ? esc((string) $mk['error_vs_market_pct']) . '% better' : esc((string) abs($mk['error_vs_market_pct'])) . '% worse' ?> than the market alone, <?= (int) $mk['error_races'] ?> races</small></div>
                    <?php endif; ?>
                    <div class="insights-stat"><span class="fg-label">Value tip won</span><b><?= (int) $mk['value_won'] ?> of <?= (int) $mk['value_tips'] ?></b><small>value is named only when the price beats the rated chance</small></div>
                <?php endif; ?>
            </div>
            <?php if (! empty($a['by_race_type'])): ?>
                <p class="note">By race type:
                    <?= esc(implode(' · ', array_map(static fn ($t, $k) => "{$k} {$t['hits']}/{$t['races']}" . ($t['hit_rate_pct'] !== null ? " ({$t['hit_rate_pct']}%)" : ''), $a['by_race_type'], array_keys($a['by_race_type'])))) ?>
                </p>
            <?php endif; ?>

            <div class="sys-grid insights-assess">
                <div>
                    <h3 class="insights-sub">Race analysis AI</h3>
                    <p><?= esc($report['analysis_assessment'] ?: 'No assessment.') ?></p>
                </div>
                <?php if (! empty($report['market_assessment'])): ?>
                    <div>
                        <h3 class="insights-sub">Against the market</h3>
                        <p><?= esc($report['market_assessment']) ?></p>
                    </div>
                <?php endif; ?>
            </div>

            <?php if (! empty($report['improvements'])): ?>
                <h3 class="insights-sub">Suggested updates and fixes</h3>
                <ul class="insights-improve">
                    <?php foreach ($report['improvements'] as $i): ?>
                        <li>
                            <span class="badge insights-prio insights-prio-<?= esc($i['priority']) ?>"><?= esc($i['priority']) ?></span>
                            <span class="badge insights-scope"><?= esc($i['area']) ?></span>
                            <?= esc($i['suggestion']) ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($live): ?>
            <?php $fmtPct = static fn ($v) => $v === null ? '—' : $v . '%'; ?>
            <?php if ($live['versions']): ?>
                <h3 class="insights-sub">Accuracy by guideline version</h3>
                <p class="note">Every reviewed analysis, grouped by the guidelines attached when it was made. Error score: lower is better; "vs market" above 0 means the final chances beat the market alone. Small samples move a lot.</p>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Version</th><th class="num">Races</th><th class="num">Tips hit</th><th class="num">Pick 1 won</th><th class="num">Error score</th><th class="num">Market</th><th class="num">vs market</th></tr></thead>
                        <tbody>
                        <?php foreach ($live['versions'] as $v): ?>
                            <tr>
                                <td>
                                    <?php if ($v['id'] === 'none'): ?>No guidelines
                                    <?php else: ?><?= $v['created_at'] ? esc(date('d M Y, H:i', strtotime($v['created_at']))) : '<span class="mono">' . esc($v['id']) . '</span>' ?>
                                        <small class="muted-cell"><?= esc($v['model'] ?? 'by hand') ?></small><?= $v['current'] ? ' <span class="badge badge-success">in use</span>' : '' ?>
                                    <?php endif; ?>
                                </td>
                                <td class="num"><?= (int) $v['races'] ?></td>
                                <td class="num"><?= $fmtPct($v['hit_rate_pct']) ?></td>
                                <td class="num"><?= $fmtPct($v['pick1_rate_pct']) ?></td>
                                <td class="num"><?= $v['error_score_final'] === null ? '—' : esc((string) $v['error_score_final']) ?></td>
                                <td class="num"><?= $v['error_score_market'] === null ? '—' : esc((string) $v['error_score_market']) ?></td>
                                <td class="num"><?= $v['error_vs_market_pct'] === null ? '—' : esc(($v['error_vs_market_pct'] > 0 ? '+' : '') . $v['error_vs_market_pct'] . '%') ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <h3 class="insights-sub">Guidelines and past races the AI relied on</h3>
            <p class="note">Each guideline, past race review (case notes) or winner profile the reviewed analyses cited: how often, the tips' hit rate in those races,
                how often the picks that cited it finished in the top places, and what the reviews said it did.</p>
            <?php if ($live['references'] === []): ?>
                <p class="muted-cell">No reviewed analysis cited any yet.</p>
            <?php else: ?>
                <?php $share = static fn (int $part, int $total) => $total > 0 ? round(100 * $part / $total) . '%' : '—'; ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Reference</th><th class="num">Races</th><th class="num">Tips hit</th><th class="num">Picks placed</th><th class="num">Reviews say</th></tr></thead>
                        <tbody>
                        <?php foreach ($live['references'] as $r): ?>
                            <tr>
                                <td><span class="ai-ref ai-ref-<?= esc($r['kind'], 'attr') ?>"><?= esc(['guideline' => 'Guideline', 'case' => 'Past races', 'profiles' => 'Profiles'][$r['kind']] ?? 'Other') ?></span> <?= esc($r['label']) ?></td>
                                <td class="num"><?= (int) $r['analyses'] ?></td>
                                <td class="num"><?= $share($r['hits'], $r['analyses']) ?></td>
                                <td class="num"><?= $r['picks'] ? (int) $r['picksPlaced'] . ' of ' . (int) $r['picks'] : '—' ?></td>
                                <td class="num"><?= $r['helped'] + $r['hurt'] + $r['noEffect'] ? (int) $r['helped'] . ' helped · ' . (int) $r['hurt'] . ' hurt · ' . (int) $r['noEffect'] . ' no effect' : '—' ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <h3 class="insights-sub">With and without past-race lessons</h3>
            <p class="note">Reviewed analyses that were given the reviews of similar past races, against those made without them (including all made before case notes existed).<?=
                min($live['learning']['with']['races'], $live['learning']['without']['races']) < 20 ? ' Fewer than 20 races on one side: too few to tell whether they help.' : '' ?></p>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th></th><th class="num">Races</th><th class="num">Tips hit</th><th class="num">Pick 1 won</th></tr></thead>
                    <tbody>
                    <?php foreach (['with' => 'With past-race lessons', 'without' => 'Without'] as $k => $label): ?>
                        <?php $l = $live['learning'][$k]; ?>
                        <tr><td><?= $label ?></td><td class="num"><?= (int) $l['races'] ?></td>
                            <td class="num"><?= $l['races'] ? round(100 * $l['hits'] / $l['races']) . '%' : '—' ?></td>
                            <td class="num"><?= $l['races'] ? round(100 * $l['topWon'] / $l['races']) . '%' : '—' ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php $err = $live['errors']; ?>
            <h3 class="insights-sub">Mistakes, tagged by reviews</h3>
            <?php if (! $err['tags']): ?>
                <p class="note"><?= (int) $err['tagged_reviews'] ?> of <?= (int) $err['reviews'] ?> reviews carry error tags<?= $err['tagged_reviews'] ? ', with no mistakes tagged' : ' (reviews written before tags existed have none)' ?>.</p>
            <?php else: ?>
                <p class="note">Counted by the system over the <?= (int) $err['tagged_reviews'] ?> tagged reviews (of <?= (int) $err['reviews'] ?>). Guidelines tied to a tag get their support from these counts once <?= (int) $config->insightsVerifyFrom ?> reviews are tagged.</p>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Mistake</th><th class="num">Reviews</th><th class="num">Overrated</th><th class="num">Underrated</th><th>By race type</th></tr></thead>
                        <tbody>
                        <?php foreach ($err['tags'] as $tag => $t): ?>
                            <tr>
                                <td><?= esc(str_replace('_', ' ', $tag)) ?> <small class="muted-cell"><?= esc($config->reviewErrorTags[$tag] ?? '') ?></small><?= ! empty($t['not_an_error']) ? ' <span class="badge badge-pending">not an analysis error</span>' : '' ?></td>
                                <td class="num"><?= (int) $t['reviews'] ?></td>
                                <td class="num"><?= (int) $t['overrated'] ?></td>
                                <td class="num"><?= (int) $t['underrated'] ?></td>
                                <td class="muted-cell"><?= esc(implode(' · ', array_map(static fn ($n, $k) => ($scopes[$k] ?? $k) . " {$n}", $t['by_type'], array_keys($t['by_type'])))) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <script>
        // The admin picks a local date and time; the server works in UTC. Also shows saved UTC times locally.
        (() => {
            const pad = n => String(n).padStart(2, '0');
            const toLocalInput = d => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
            document.querySelectorAll('[data-insights-from]').forEach(input => {
                const hidden = input.form.querySelector('input[name="from_utc"]');
                const sync = () => { hidden.value = input.value ? new Date(input.value).toISOString() : ''; };
                if (input.dataset.defaultUtc && !input.value) input.value = toLocalInput(new Date(input.dataset.defaultUtc));
                input.max = toLocalInput(new Date());
                input.addEventListener('input', sync);
                input.addEventListener('change', sync);
                sync();
            });
            document.querySelectorAll('time[data-utc]').forEach(t => {
                t.textContent = new Date(t.dataset.utc).toLocaleString([], { day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' });
            });
        })();
    </script>

    <div class="sys-card">
        <h2>Additional context</h2>
        <p class="note">
            Anything the AI should know or do that the reviews don't show, such as track changes, your own observations or what the guidelines
            should focus on. It is sent with every guideline update, including the automatic ones.
            You can also have the AI update the guidelines or the prompt from it now: the draft opens on this page for you to check, and is only used once you save it.
        </p>
        <form action="<?= site_url('admin/guidelines/context') ?>" method="post">
            <?= csrf_field() ?>
            <label class="block-label">Context for the AI
                <textarea name="context" class="sys-input wide" rows="7" maxlength="<?= \App\Libraries\AiFeatureService::CONTEXT_MAX ?>" spellcheck="true"><?= esc(old('context', $settings['context'], false)) ?></textarea>
            </label>
            <button type="submit" name="next_step" value="save" class="btn-gold btn-inline">Save context</button>
            <button type="submit" name="next_step" value="guidelines" class="btn-ghost" <?= $model ? '' : 'disabled title="Choose a model first"' ?>>Save &amp; draft guidelines</button>
            <button type="submit" name="next_step" value="prompt" class="btn-ghost" <?= $model ? '' : 'disabled title="Choose a model first"' ?>>Save &amp; draft prompt</button>
        </form>
    </div>

    <div class="sys-grid">
        <div class="sys-card">
            <dl class="kv">
                <dt>Model</dt>
                <dd>
                    <span class="mono"><?= esc($model ?? 'not set') ?></span>
                    · <a href="<?= site_url('admin/ai') ?>#model-<?= esc($key, 'attr') ?>" class="link">change</a>
                </dd>
                <dt>Prompt</dt><dd><?= $settings['customPrompt'] ? 'Custom' : 'Default' ?><?= $settings['updatedAt'] ? ' · saved ' . esc(date('d M Y, H:i', strtotime($settings['updatedAt']))) : '' ?></dd>
                <dt>Context files</dt><dd><?= count($files) ?> of <?= $config->contextMaxFiles ?></dd>
            </dl>
        </div>
        <div class="sys-card">
            <h2>How it works</h2>
            <p class="note">
                "Update guidelines" sends your prompt, your additional context, the current guidelines and the post-race reviews you choose (all users; written from the
                date and time you pick, up to the newest <?= (int) $config->insightsMaxReviews ?>) to the model, with performance stats the system measures.
                It returns changes to the guidelines, nothing else. "Analyse reviews" is a separate AI feature with its own model and prompt; it reads every review from the time you pick, in parts.
                Each guideline is assessed first. Proven ones (cited in <?= (int) $config->insightsTrackMin ?> or more races, helping more than hurting and hitting at least as
                often as usual) are locked, and ones with too few races to judge are left alone. Only a failing one can be changed, when a review shows where it hurt.
                A new version is saved only when something changes. At most <?= (int) $config->insightsMaxNew ?> are added per update (up to <?= (int) $config->insightsMaxGuidelines ?> in all), and past guidelines
                with a proven record are brought back. While this feature is on, the guidelines are added to every
                <strong>Race analysis &amp; tips</strong> prompt (by race type).
                The <a href="<?= site_url('admin/ai/features/' . \App\Libraries\ReviewTriggerService::FEATURE) ?>">review trigger</a> also
                updates them by itself when the same kind of recommendation comes up in <?= (int) $config->reviewTriggerMin ?> reviews since the current guidelines.
            </p>
        </div>
    </div>

    <?= $this->include('admin_ai_settings_cards') ?>
</section>
<script src="<?= asset_url('public/js/guidelines.js') ?>"></script>
<?php if ($draft): ?>
    <script>setTimeout(() => document.getElementById('<?= $guidelineDraft ? 'edit-guidelines' : 'prompt' ?>')?.scrollIntoView()); // after app.js scrolls the swapped page to the top</script>
<?php endif; ?>
<?= $this->endSection() ?>
