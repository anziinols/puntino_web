<?php /** The versions of one guideline (GuidelineUpdater::lineages()), newest first. */ ?>
<div class="table-wrap mt">
    <table class="table">
        <thead><tr><th>Version</th><th>Status</th><th>Score</th><th class="num" title="Average points (0-10) the analyses gave it for the race before rating the runners">Importance</th><th class="num">Cited</th><th class="num">Hit rate</th><th class="num">Helped</th><th class="num">Hurt</th><th class="num">No effect</th><th>Wording</th></tr></thead>
        <tbody>
        <?php foreach (array_reverse($lineage['versions'], true) as $i => $w): ?>
            <?php $r = $w['record']; ?>
            <tr>
                <td>v<?= $i + 1 ?><?= in_array($w['key'], $lineage['active'], true) ? ' <span class="badge badge-success">in use</span>' : '' ?>
                    <?php if ($w['from']): ?><br><small class="muted-cell"><?= esc(date('d M Y', strtotime($w['from']))) ?></small><?php endif; ?></td>
                <td><?= $statusBadge($w['status']) ?></td>
                <td><?= $scoreBadge($w) ?><?php if ($w['change']): ?><br><small class="muted-cell" title="Score per race cited, against the version judged before it"><?= ['better' => '▲ better', 'worse' => '▼ worse', 'same' => '= same'][$w['change']] ?></small><?php endif; ?></td>
                <td class="num"><?= empty($r['scored']) ? '—' : $r['importance'] . '/10' ?></td>
                <td class="num"><?= (int) ($r['cited'] ?? 0) ?></td>
                <td class="num"><?= empty($r['cited']) ? '—' : (int) $r['hit_pct'] . '% <small class="muted-cell">usual ' . (int) $r['usual_pct'] . '%</small>' ?></td>
                <td class="num"><?= (int) ($r['helped'] ?? 0) ?></td>
                <td class="num"><?= (int) ($r['hurt'] ?? 0) ?></td>
                <td class="num"><?= (int) ($r['no_effect'] ?? 0) ?></td>
                <td><?= esc($w['text']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
