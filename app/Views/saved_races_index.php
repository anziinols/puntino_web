<?php

use App\Libraries\AnalysisStats;
use App\Models\RaceAnalysisModel;

/** @var array $filters @var array $models @var array $rows @var int $total @var int $page @var int $pages */

$filtered = array_filter($filters) !== [];
$pageUrl  = static fn (int $p) => site_url('saved-races') . '?' . http_build_query(array_filter($filters + ['page' => $p > 1 ? $p : null]));
$statusOf = static fn (array $r) => match (true) {
    $r['status'] === 'upcoming'                            => ['waiting', 'Waiting for result'],
    $r['status'] === 'reviewed'                            => ['reviewed', 'Reviewed'],
    $r['status'] === 'resulted'                            => ['resulted', 'Resulted'],
    $r['status'] === 'abandoned'                           => ['none', 'Abandoned'],
    default                                               => ['none', 'No result'],
};
?>
<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?>Saved races<?= $this->endSection() ?>

<?= $this->section('content') ?>
<section class="panel analysis saved-races" id="savedRaces"
         data-delete-url="<?= esc(site_url('saved-races/delete'), 'attr') ?>"
         data-filters="<?= esc(json_encode($filters), 'attr') ?>" data-total="<?= (int) $total ?>">
    <div class="panel-head db-head">
        <div>
            <p class="eyebrow">System</p>
            <h1 class="h-page">Saved races</h1>
        </div>
    </div>

    <p class="an-rule">Every race you saved an AI analysis for, including races still waiting for a result.
        Deleting a race removes its analysis, result and post-race review <strong>permanently</strong>: it cannot be undone,
        and it stops counting on the Analysis page and in the learning stats. A race analysed with odds, without odds and merged has a row for each.</p>

    <?php /* Filters: plain GET form, submitted when a field changes (saved_races.js) */ ?>
    <form method="get" action="<?= site_url('saved-races') ?>" class="rc-controls an-filters" id="srFilters" data-no-ajax>
        <label class="an-field an-field-wide"><span class="an-label">Search</span>
            <input type="search" name="search" class="rc-input" value="<?= esc($filters['search'], 'attr') ?>" placeholder="Race or meeting" maxlength="60">
        </label>
        <label class="an-field"><span class="an-label">Status</span>
            <select name="status">
                <option value="">All statuses</option>
                <?php foreach (RaceAnalysisModel::SAVED_STATUSES as $k => $label): ?>
                    <option value="<?= $k ?>" <?= $filters['status'] === $k ? 'selected' : '' ?>><?= esc($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="an-field"><span class="an-label">Analysis</span>
            <select name="variant">
                <option value="">All kinds</option>
                <?php foreach (RaceAnalysisModel::VARIANTS as $k => $label): ?>
                    <option value="<?= $k ?>" <?= $filters['variant'] === $k ? 'selected' : '' ?>><?= esc($label) ?></option>
                <?php endforeach; ?>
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
        <label class="an-field an-field-wide"><span class="an-label">AI model</span>
            <select name="model">
                <option value="">All models</option>
                <?php foreach ($models as $m): ?>
                    <option value="<?= esc($m, 'attr') ?>" <?= $filters['model'] === $m ? 'selected' : '' ?>><?= esc($m) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="an-field"><span class="an-label">From</span>
            <input type="date" name="from" class="rc-input" value="<?= esc($filters['from'], 'attr') ?>">
        </label>
        <label class="an-field"><span class="an-label">To</span>
            <input type="date" name="to" class="rc-input" value="<?= esc($filters['to'], 'attr') ?>">
        </label>
        <noscript><button type="submit" class="btn-gold btn-inline">Apply</button></noscript>
        <a href="<?= site_url('saved-races') ?>" class="an-reset">Reset</a>
    </form>

    <section class="an-card">
        <h2 class="an-h"><?= $filtered ? 'Matching races' : 'All saved races' ?> <span class="rc-count"><?= (int) $total ?> race<?= $total === 1 ? '' : 's' ?></span></h2>

        <?php if ($rows === []): ?>
            <p class="muted-cell"><?= $filtered ? 'No saved races match these filters.' : 'You have no saved races yet. Save an AI analysis on the form guide and it shows here.' ?></p>
        <?php else: ?>
            <div class="an-delete-bar">
                <span id="srSelCount" class="muted-cell">Tick races to delete them.</span>
                <span class="sr-actions">
                    <button type="button" class="btn-danger an-delete-btn" id="srDeleteSel" disabled>Delete selected</button>
                    <button type="button" class="btn-danger an-delete-btn" id="srDeleteAll">
                        Delete all <?= (int) $total ?> <?= $filtered ? 'matching' : '' ?></button>
                </span>
            </div>
            <div class="table-wrap"><table class="table an-races">
                <thead><tr>
                    <th class="an-sel"><input type="checkbox" id="srSelAll" aria-label="Select all races on this page" title="Select all races on this page"></th>
                    <th>Status</th><th>Race date</th><th>Race</th><th>Type</th><th>Pick 1</th><th>Result</th><th>Model</th><th>Analysed</th>
                    <th><span class="sr-only">Delete</span></th>
                </tr></thead>
                <tbody>
                <?php foreach ($rows as $r): ?>
                    <?php [$cls, $label] = $statusOf($r); ?>
                    <tr>
                        <td class="an-sel"><input type="checkbox" class="sr-box" value="<?= esc($r['id'], 'attr') ?>" aria-label="Select <?= esc($r['race'], 'attr') ?>"></td>
                        <td><span class="badge sr-st sr-st-<?= $cls ?>"><?= esc($label) ?></span></td>
                        <td class="muted-cell"><?= esc(date('j M Y', strtotime($r['race_date']))) ?></td>
                        <td class="an-race"><?= esc($r['name']) ?><?php if (isset($r['odds_when_analysed'])): ?>
                            <span class="badge rc-b-noodds" title="Analysed without odds: the tips are the AI's own estimate">No odds</span><?php endif; ?>
                            <?php if ($r['variant'] === 'merger'): ?><span class="badge rc-b-merger" title="Merger of the analyses with and without odds">Merger</span><?php endif; ?></td>
                        <td><span class="rc-type rc-type-<?= esc($r['discipline']) ?>"><?= esc($r['type']) ?></span></td>
                        <td><?= esc($r['pick1'] ?? '—') ?></td>
                        <td><?php if (isset($r['result'])): ?>
                                <span class="badge an-b-<?= $r['result'] ?>" title="<?= esc(\App\Libraries\HitRule::describeMissed($r['missed_pct'] ?? null), 'attr') ?>"><?= esc(\App\Libraries\HitRule::label($r['result'] === 'hit', $r['missed_pct'] ?? null)) ?></span>
                                <small class="muted-cell"><?= esc($r['score']) ?><?= isset($r['winner']) ? ' · won ' . esc($r['winner']) : '' ?></small>
                                <?php foreach ($r['bets_won'] ?? [] as $bet): ?><small class="badge an-b-hit"><?= esc($bet) ?></small> <?php endforeach; ?>
                            <?php else: ?><span class="muted-cell">—</span><?php endif; ?></td>
                        <td class="muted-cell an-model"><?= esc($r['model'] ?? '') ?></td>
                        <td class="muted-cell"><?= $r['generated_at'] ? esc(date('j M H:i', strtotime($r['generated_at']))) . ' UTC' : '—' ?></td>
                        <td><button type="button" class="an-del" data-delete-race="<?= esc($r['id'], 'attr') ?>" data-label="<?= esc($r['race'], 'attr') ?>"
                                title="Delete this saved race permanently" aria-label="Delete <?= esc($r['race'], 'attr') ?>">🗑</button></td>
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
        <?php endif; ?>
    </section>
</section>

<script src="<?= asset_url('public/js/saved_races.js') ?>"></script>
<?= $this->endSection() ?>
