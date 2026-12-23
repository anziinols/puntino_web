<?php

use App\Libraries\ChecklistService;

/**
 * @var string $type @var list<array> $races @var string $raceId @var array|null $race @var array|null $saved
 * @var string|null $reason @var array|null $measure @var string|null $feedError @var bool $isAdmin
 */

$types   = ['T' => 'Thoroughbred', 'H' => 'Harness', 'G' => 'Greyhound'];
$url     = static fn (array $q) => site_url('checklist') . '?' . http_build_query($q);
$utc     = static fn ($ts) => gmdate('Y-m-d\TH:i:s\Z', is_numeric($ts) ? (int) $ts : strtotime($ts . ' UTC'));
$ord     = static fn (int $n) => $n . ([1 => 'st', 2 => 'nd', 3 => 'rd'][($n % 100 > 10 && $n % 100 < 14) ? 0 : $n % 10] ?? 'th');
$runners = $race['runners'] ?? [];
$resulted = array_filter($runners, static fn ($r) => ! empty($r['position'])) !== [];
if ($resulted) {
    usort($runners, static fn ($a, $b) => ($a['position'] ?: 999) <=> ($b['position'] ?: 999) ?: ($a['number'] ?? 99) <=> ($b['number'] ?? 99));
}
$levelLabel = static function (array $item, int $points): string {
    foreach ($item['levels'] as $l) {
        if ($l['points'] === $points) {
            return $l['label'];
        }
    }

    return '';
};
$topPoints = $saved && $saved['totals'] ? max(array_column($saved['totals'], 'points')) : null;
?>
<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?>Checklist<?= $this->endSection() ?>

<?= $this->section('content') ?>
<section class="panel analysis checklist">
    <div class="panel-head db-head">
        <div>
            <p class="eyebrow">Racing · experiment</p>
            <h1 class="h-page">Conditional checklist</h1>
        </div>
    </div>

    <p class="an-rule">Each runner is scored against a checklist of questions with fixed points. Some items only count
        <strong>if</strong> a condition holds: a race fact the system checks itself (track, distance, surface, start), or a runner's
        score on another item. The AI only picks the points for each item; the system checks the conditions and adds up the totals.
        This is an experiment: it does not change the AI analysis or tips.
        <?php if ($isAdmin): ?><a class="link" href="<?= site_url('admin/ai/features/' . ChecklistService::BUILDER) ?>">Edit the checklist</a>.<?php endif; ?></p>

    <?php if ($measure && $measure['races']): ?>
        <p class="ai-note">Over <?= (int) $measure['races'] ?> scored race<?= $measure['races'] === 1 ? '' : 's' ?> with a result:
            the top checklist runner won <b><?= $measure['top_won_pct'] ?? '—' ?>%</b> (<?= (int) $measure['top_won'] ?>)<?php if ($measure['favourite_races']): ?>,
            the favourite won <b><?= $measure['favourite_pct'] ?? '—' ?>%</b> (<?= (int) $measure['favourite_won'] ?> of <?= (int) $measure['favourite_races'] ?>)<?php endif; ?>.
            Runners level on the top score all count. Small samples move a lot.</p>
    <?php endif; ?>

    <form method="get" action="<?= site_url('checklist') ?>" class="rc-controls">
        <?php foreach ($types as $k => $label): ?>
            <a href="<?= esc($url(['type' => $k]), 'attr') ?>" class="<?= $k === $type ? 'btn-gold' : 'btn-ghost' ?> btn-inline" <?= $k === $type ? 'aria-current="page"' : '' ?>><?= esc($label) ?></a>
        <?php endforeach; ?>
        <input type="hidden" name="type" value="<?= esc($type, 'attr') ?>">
        <select name="race" aria-label="Race" onchange="this.form.submit()">
            <option value="">— Choose a race (<?= count($races) ?>) —</option>
            <?php foreach ($races as $r): ?>
                <option value="<?= esc($r['id'], 'attr') ?>" data-utc="<?= esc($utc($r['time']), 'attr') ?>" <?= $r['id'] === $raceId ? 'selected' : '' ?>>
                    <?= esc(gmdate('H:i', $r['time'])) ?> · <?= esc($r['meeting']) ?> R<?= esc((string) $r['number']) ?><?= $r['distance'] ? ' · ' . esc((string) $r['distance']) . 'm' : '' ?><?= $r['country'] ? ' (' . esc($r['country']) . ')' : '' ?>
                </option>
            <?php endforeach; ?>
        </select>
        <noscript><button type="submit" class="btn-ghost">Show</button></noscript>
    </form>

    <?php if ($feedError !== null): ?>
        <p class="flash flash-error" role="alert"><?= esc($feedError) ?></p>
    <?php endif; ?>

    <?php if ($race !== null): ?>
        <section class="an-card">
            <h2 class="an-h"><?= esc(($race['meeting'] ?? '') . ' ' . ($race['title'] ?? '')) ?></h2>
            <div class="fg-chips">
                <?php if (! empty($race['start'])): ?><span class="fg-chip"><time data-utc="<?= esc($utc(strtotime($race['start'])), 'attr') ?>"><?= esc(gmdate('H:i', strtotime($race['start']))) ?> UTC</time></span><?php endif; ?>
                <?php if (! empty($race['distance'])): ?><span class="fg-chip"><?= esc((string) $race['distance']) ?>m</span><?php endif; ?>
                <?php foreach ($race['info'] ?? [] as $i): ?><span class="fg-chip"><?= esc($i) ?></span><?php endforeach; ?>
            </div>

            <div class="cl-actions">
                <?php if ($reason !== null): ?>
                    <p class="ai-note"><?= esc($reason) ?></p>
                <?php else: ?>
                    <form method="post" action="<?= site_url('checklist/score') ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="race" value="<?= esc($raceId, 'attr') ?>">
                        <input type="hidden" name="type" value="<?= esc($type, 'attr') ?>">
                        <button type="submit" class="btn-gold btn-inline"><?= $saved ? 'Score again' : 'Score checklist' ?></button>
                    </form>
                <?php endif; ?>
                <?php if ($saved): ?>
                    <span class="muted-cell">
                        <b>Run <?= (int) $saved['run'] ?> of <?= count($saved['runs']) ?></b> · saved <time data-utc="<?= esc($utc($saved['scoredAt']), 'attr') ?>"><?= esc($saved['scoredAt']) ?></time> · <?= esc($saved['model']) ?>
                        <?= $saved['cost'] !== null ? ' · $' . esc(number_format($saved['cost'], 4)) : '' ?>
                        · checklist v<?= (int) $saved['checklist'] ?>
                        <?= $saved['version']['current'] ? '' : '<span class="badge badge-pending">older checklist version</span>' ?>
                        <?= $saved['afterStart'] ? ' · scored after the start' : '' ?>
                    </span>
                <?php endif; ?>
            </div>
            <?php if ($resulted && ! $saved): ?>
                <p class="an-sub">This race has been run. Scoring it now works from the pre-race data (the AI is not shown the result).</p>
            <?php endif; ?>

            <div class="table-wrap"><table class="table cl-runners">
                <thead><tr>
                    <?php if ($resulted): ?><th class="num">Fin</th><?php endif; ?>
                    <th class="num">#</th><th>Runner</th><th class="num">Odds</th>
                    <?php if ($saved): ?>
                        <th class="num" title="Odds-implied win chance when it was scored">Market</th>
                        <th class="num" title="Points scored out of the most this runner could score">Checklist</th>
                        <th>Points by item</th>
                    <?php endif; ?>
                </tr></thead>
                <tbody>
                <?php foreach ($runners as $r): ?>
                    <?php
                    $n     = (string) ($r['number'] ?? '');
                    $total = $saved['totals'][$n] ?? null;
                    $mine  = $saved['scores'][$n] ?? [];
                    ?>
                    <tr class="<?= ! empty($r['scratched']) ? 'scratched' : '' ?>">
                        <?php if ($resulted): ?><td class="num"><?= ! empty($r['position']) ? esc($ord((int) $r['position'])) : (! empty($r['scratched']) ? 'Scr' : '—') ?></td><?php endif; ?>
                        <td class="num"><?= esc($n) ?></td>
                        <td><b><?= esc($r['name'] ?? '') ?></b><?= ! empty($r['scratched']) ? ' <span class="muted-cell">scratched</span>' : '' ?></td>
                        <td class="num"><?= empty($r['scratched']) && (float) ($r['odds'] ?? 0) > 1 ? '$' . esc(number_format((float) $r['odds'], 2)) : '—' ?></td>
                        <?php if ($saved): ?>
                            <td class="num"><?= isset($saved['market'][$n]) ? esc((string) $saved['market'][$n]) . '%' : '—' ?></td>
                            <td class="num">
                                <?php if ($total): ?>
                                    <span class="cl-total<?= $total['points'] === $topPoints && $topPoints > 0 ? ' cl-total-top' : '' ?>" title="Rank <?= (int) $total['rank'] ?>"><?= $total['points'] === $topPoints && $topPoints > 0 ? '★ ' : '' ?><?= (int) $total['points'] ?></span><small class="muted-cell">/<?= (int) $total['max'] ?></small>
                                <?php else: ?><span class="muted-cell">—</span><?php endif; ?>
                            </td>
                            <td><span class="cl-refs">
                                <?php foreach ($saved['items'] as $item): ?>
                                    <?php if (! isset($mine[$item['id']])) {
                                        continue;
                                    } $s = $mine[$item['id']]; ?>
                                    <span class="ai-ref ai-ref-checklist<?= $s['points'] === 0 ? ' cl-zero' : '' ?>"
                                          title="<?= esc($item['id'] . ': ' . $item['question'] . "\n" . $s['points'] . ' pts — ' . $levelLabel($item, $s['points']) . ($s['reason'] !== '' ? "\n" . $s['reason'] : ''), 'attr') ?>"><?= esc($item['id']) ?> · <?= (int) $s['points'] ?></span>
                                <?php endforeach; ?>
                            </span></td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php if ($saved): ?>
                <p class="an-sub">★ marks the top checklist score. Hover over a reference for the item, the level chosen and the AI's reason. Faded references scored 0.</p>
            <?php endif; ?>
        </section>

        <?php if ($saved): ?>
            <section class="an-card">
                <h2 class="an-h">Saved scorings of this race</h2>
                <div class="table-wrap"><table class="table">
                    <thead><tr><th>Run</th><th>Saved</th><th>By</th><th>Checklist</th><th>Model</th><th>Top runner</th><th>Result</th><th class="num">Cost</th><th></th></tr></thead>
                    <tbody>
                    <?php $names = array_column($race['runners'] ?? [], 'name', 'number'); ?>
                    <?php foreach ($saved['runs'] as $run): ?>
                        <?php $shown = $run['number'] === $saved['run']; ?>
                        <tr>
                            <td><b><?= (int) $run['number'] ?></b></td>
                            <td><time data-utc="<?= esc($utc($run['scoredAt']), 'attr') ?>"><?= esc($run['scoredAt']) ?></time><?= $run['afterStart'] ? ' <span class="muted-cell">after the start</span>' : '' ?></td>
                            <td><?= esc($run['by'] ?: '—') ?></td>
                            <td>v<?= (int) $run['checklist'] ?></td>
                            <td class="mono"><?= esc($run['model']) ?></td>
                            <td><?= $run['top'] ? esc(implode(', ', array_map(static fn ($n) => trim("#{$n} " . ($names[$n] ?? '')), $run['top']))) . ' <span class="muted-cell">(' . (int) $run['points'] . ' pts)</span>' : '—' ?></td>
                            <td><?= $run['won'] === null ? '—' : ($run['won'] ? '<span class="badge badge-success">won</span>' : '<span class="badge badge-error">lost</span>') ?></td>
                            <td class="num"><?= $run['cost'] !== null ? '$' . esc(number_format($run['cost'], 4)) : '—' ?></td>
                            <td><?php if ($shown): ?><span class="muted-cell">shown</span><?php else: ?><a class="link" href="<?= esc($url(['type' => $type, 'race' => $raceId, 'run' => $run['id']]), 'attr') ?>">View</a><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
                <p class="an-sub">Every scoring is saved as a new run and none is replaced. In the overall figures a race counts once: its newest run made before the start.</p>
            </section>

            <section class="an-card">
                <h2 class="an-h">Checklist used for this run</h2>
                <ol class="cl-key">
                    <?php foreach ($saved['items'] as $item): ?>
                        <li>
                            <span class="ai-ref ai-ref-checklist"><?= esc($item['id']) ?></span>
                            <b><?= esc($item['question']) ?></b>
                            <?php if ($item['applies_to'] !== 'all'): ?><span class="badge insights-scope"><?= esc(ChecklistService::SCOPES[$item['applies_to']]) ?></span><?php endif; ?>
                            <?php if ($item['condition'] !== ''): ?><span class="badge badge-pending"><?= esc($item['condition']) ?></span><?php endif; ?>
                            <div class="muted-cell"><?= esc(implode(' · ', array_map(static fn ($l) => $l['points'] . ' = ' . $l['label'], $item['levels']))) ?></div>
                        </li>
                    <?php endforeach; ?>
                </ol>
                <?php if ($saved['skipped']): ?>
                    <p class="an-sub">Not used for this race:
                        <?= esc(implode(' · ', array_map(static fn ($i) => "{$i['id']} ({$i['skip']})", $saved['skipped']))) ?>.</p>
                <?php endif; ?>
                <p class="an-sub">Race facts the conditions were checked on:
                    <?= esc(implode(' · ', array_filter([
                        'track ' . ($saved['facts']['track'] ?? '' ?: 'unknown'),
                        'distance ' . ($saved['facts']['distance'] ?? '' ?: 'unknown'),
                        'surface ' . ($saved['facts']['surface'] ?? '' ?: 'unknown'),
                        ($saved['facts']['start'] ?? '') !== '' ? 'start ' . $saved['facts']['start'] : '',
                    ]))) ?>.</p>
            </section>
        <?php endif; ?>
    <?php elseif ($races === [] && $feedError === null): ?>
        <p class="muted-cell">No <?= esc(strtolower($types[$type])) ?> races in the next <?= 12 ?> hours.</p>
    <?php endif; ?>
</section>
<script>
    // Times are stored in UTC: show them in the reader's own time zone
    document.querySelectorAll('.checklist time[data-utc]').forEach(t => {
        t.textContent = new Date(t.dataset.utc).toLocaleString([], { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
    });
    document.querySelectorAll('.checklist option[data-utc]').forEach(o => {
        o.textContent = o.textContent.trim().replace(/^\d{2}:\d{2}/, new Date(o.dataset.utc).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }));
    });
</script>
<?= $this->endSection() ?>
