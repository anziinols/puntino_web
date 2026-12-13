<?php
/**
 * Audit history table shared by the System pages.
 *
 * @var list<array> $history
 * @var string      $title
 * @var string      $empty
 */
?>
<div class="sys-card">
    <h2><?= esc($title) ?></h2>
    <?php if ($history === []): ?>
        <p class="muted-cell"><?= esc($empty) ?></p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>When</th>
                        <th>Action</th>
                        <th>Result</th>
                        <th>Details</th>
                        <th>By</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($history as $h): ?>
                    <tr>
                        <td class="muted-cell nowrap"><?= esc(date('d M Y, H:i', strtotime($h['created_at']))) ?></td>
                        <td class="mono"><?= esc($h['action']) ?></td>
                        <td><span class="badge badge-<?= esc($h['result'], 'attr') ?>"><?= esc($h['result']) ?></span></td>
                        <td class="details-cell"><?= esc($h['message']) ?></td>
                        <td><?= esc($h['username'] ?? '—') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
