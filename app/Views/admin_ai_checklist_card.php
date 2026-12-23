<?php

use App\Libraries\AiFeatureService;
use App\Libraries\ChecklistService;

/**
 * Checklist builder card (System → AI → Checklist builder), included by admin_ai_feature_form.
 *
 * @var array|null $checklist      ChecklistService::adminData(), null when the tables are missing
 * @var array|null $checklistDraft AI draft: ChecklistService::draft()
 * @var array $settings @var string|null $model
 */

$current = $checklist['current'] ?? null;
$measure = $checklist['measure'] ?? null;
$draft   = $checklistDraft;
$known   = $checklist['evidence'] ?? null;
$byQ     = [];
foreach ($measure['items'] ?? [] as $m) {
    $byQ[mb_strtolower($m['question'])] = $m;
}
// The items in readable form, for the checklist in use and for a draft
$itemList = static function (array $list) use ($byQ): void { ?>
            <ol class="cl-key">
                <?php foreach ($list as $item): ?>
                    <?php $m = $byQ[mb_strtolower($item['question'])] ?? null; ?>
                    <li>
                        <span class="ai-ref ai-ref-checklist"><?= esc($item['id']) ?></span>
                        <b><?= esc($item['question']) ?></b>
                        <?php if ($item['applies_to'] !== 'all'): ?><span class="badge insights-scope"><?= esc(ChecklistService::SCOPES[$item['applies_to']]) ?></span><?php endif; ?>
                        <?php if (($c = ChecklistService::describe($item)) !== ''): ?><span class="badge badge-pending"><?= esc($c) ?></span><?php endif; ?>
                        <div class="muted-cell">
                            <?= esc(implode(' · ', array_map(static function ($l) use ($m) {
                                $s = $m['levels'][$l['points']] ?? null;

                                return $l['points'] . ' = ' . $l['label'] . ($s ? " ({$s['runners']} runners, {$s['wins']} won" . ($s['priced'] ? ", market expected {$s['expected']}" : '') . ')' : '');
                            }, $item['levels']))) ?>
                        </div>
                        <?php if (! empty($item['basis'])): ?><div class="muted-cell">Based on: <?= esc($item['basis']) ?></div><?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ol>
<?php };
?>
<div class="sys-card" id="checklist">
    <h2>Checklist</h2>
    <?php if ($checklist === null): ?>
        <p class="flash flash-error">The checklist tables are missing. Run the database migrations under System → Migrations.</p>
    <?php else: ?>
        <p class="note">
            <?php if ($current): ?>
                <?= count($current['list']) ?> items · <?= $current['model'] ? 'drafted by ' . esc($current['model']) : 'written by hand' ?>
                · saved <?= esc(date('d M Y, H:i', strtotime($current['created_at']))) ?>
            <?php else: ?>
                No checklist yet. Generate one with the AI below, or write one in the editor.
            <?php endif; ?>
            · <?= (int) $checklist['scored'] ?> race<?= $checklist['scored'] === 1 ? '' : 's' ?> scored, <?= (int) ($measure['races'] ?? 0) ?> with a result.
            <?php if (! empty($measure['races'])): ?>
                Top checklist runner won <?= $measure['top_won_pct'] ?? '—' ?>%<?= $measure['favourite_races'] ? ', the favourite ' . ($measure['favourite_pct'] ?? '—') . '%' : '' ?>.
            <?php endif; ?>
        </p>

        <?php if ($current): ?>
            <?php $itemList($current['list']) ?>
            <p class="note">In brackets: runners scored at that level over races with a result, how many won, and how many the market expected to win.
                A level winning clearly more often than expected picks winners the market misses.</p>
        <?php endif; ?>

        <h3 class="insights-sub">Generate with the AI</h3>
        <?php if ($known): ?>
            <p class="note">
                Analyses <?= number_format($known['races']) ?> resulted races, <?= number_format($known['reviews']) ?> post-race reviews and
                <?= number_format($known['guidelines']) ?> guidelines in use (with the records of all <?= number_format($known['versions']) ?> versions).
                This can take a minute or two.
            </p>
        <?php endif; ?>
        <form action="<?= site_url('admin/ai/checklist/draft') ?>" method="post">
            <?= csrf_field() ?>
            <label class="block-label">Additional context for the builder (optional): what the checklist should look at, items to add or drop, your own observations
                <textarea name="context" class="sys-input wide" rows="5" maxlength="<?= AiFeatureService::CONTEXT_MAX ?>" spellcheck="true"><?= esc(old('context', $settings['context'], false)) ?></textarea>
            </label>
            <button type="submit" name="next_step" value="save" class="btn-ghost">Save context</button>
            <button type="submit" name="next_step" value="draft" class="btn-gold btn-inline" <?= $model ? '' : 'disabled title="Choose a model for the Checklist builder first"' ?>>Generate checklist</button>
        </form>

        <?php if ($draft): ?>
            <div class="mt" id="checklist-draft">
                <h3 class="insights-sub">Generated checklist: <?= count($draft['items']) ?> items</h3>
                <p class="ai-note"><strong>Not saved yet.</strong> <?= esc($draft['summary']) ?></p>
                <?php $itemList($draft['items']) ?>
                <p class="note">Drafted by <span class="mono"><?= esc($draft['model']) ?></span>. The AI wrote the "Based on" lines, so check them before you rely on them.
                    Change anything in the editor below, then save.</p>
            </div>
        <?php endif; ?>

        <details class="mt" id="checklist-editor" <?= $draft || old('items') !== null ? 'open' : '' ?>>
            <summary class="link"><?= $draft ? 'AI draft: check it and save' : 'Edit the checklist by hand' ?></summary>
            <form action="<?= site_url('admin/ai/checklist') ?>" method="post" class="mt">
                <?= csrf_field() ?>
                <?php if ($draft): ?>
                    <input type="hidden" name="summary" value="<?= esc($draft['summary'] ?: 'Drafted by the AI.', 'attr') ?>">
                    <input type="hidden" name="model" value="<?= esc($draft['model'], 'attr') ?>">
                <?php endif; ?>
                <label class="block-label">Checklist as JSON: a list of items, each with id (CL1…), question, applies_to (all, T, H, G), 2 to 6 levels
                    (points 0-<?= ChecklistService::MAX_POINTS ?> and a label), an optional "basis" (why the item is there) and an optional "when": track, distance, surface, start, or item + min
                    (an earlier item that has no item condition of its own). At most <?= ChecklistService::MAX_ITEMS ?> items.
                    <textarea name="items" class="sys-input wide mono" rows="18" spellcheck="false"><?= esc(old('items', $draft['text'] ?? ($current ? json_encode($current['list'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) : ChecklistService::example()), false)) ?></textarea>
                </label>
                <button type="submit" class="btn-gold btn-inline">Save as new version</button>
            </form>
        </details>

        <?php if (count($checklist['history']) > 1): ?>
            <details class="mt">
                <summary class="link">Version history</summary>
                <div class="table-wrap mt"><table class="table">
                    <thead><tr><th>Saved</th><th>By</th><th>Source</th><th>What changed</th></tr></thead>
                    <tbody>
                    <?php foreach ($checklist['history'] as $h): ?>
                        <tr>
                            <td class="muted-cell"><?= esc(date('d M Y, H:i', strtotime($h['created_at']))) ?></td>
                            <td><?= esc($h['created_by_name'] ?: ($h['created_by_username'] ?? '—')) ?></td>
                            <td class="mono"><?= esc($h['model'] ?? 'by hand') ?></td>
                            <td class="muted-cell"><?= esc($h['summary'] ?? '') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            </details>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?php if ($draft): ?>
    <script>setTimeout(() => document.getElementById('checklist-draft')?.scrollIntoView()); // after app.js scrolls the swapped page to the top</script>
<?php endif; ?>
