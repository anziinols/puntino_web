<?php
/**
 * Prompt and context files of one AI feature: shared by its page on System → AI and by features with a page of their own.
 *
 * @var string $key
 * @var array  $settings
 * @var list<array> $files
 * @var \Config\Ai $config
 */
$promptDraft = ($draft['target'] ?? '') === 'prompt' ? $draft : null; // AI draft of the prompt, not saved yet
?>
<div class="sys-card" id="prompt">
    <h2>Prompt</h2>
    <?php if ($promptDraft): ?>
        <p class="ai-note"><strong>AI draft, not saved yet.</strong> <?= esc($promptDraft['summary']) ?></p>
    <?php endif; ?>
    <form action="<?= site_url('admin/ai/features/' . $key) ?>" method="post">
        <?= csrf_field() ?>
        <div class="field-check sys-check">
            <label><input type="checkbox" name="enabled" value="1" <?= $settings['enabled'] ? 'checked' : '' ?>> Feature switched on</label>
        </div>
        <label class="block-label">Instructions for the AI
            <textarea name="prompt" class="sys-input wide mono" rows="16" maxlength="20000" spellcheck="true"><?= esc($promptDraft['text'] ?? $settings['prompt']) ?></textarea>
        </label>
        <p class="note">Clear the box and save to go back to the built-in prompt.</p>
        <button type="submit" class="btn-gold btn-inline">Save settings</button>
    </form>
</div>

<div class="sys-card">
    <h2>Context files</h2>
    <p class="note">
        Reference material sent with every request, such as your own ratings, track bias notes or a staking plan.
        Text files (<?= esc(implode(', ', array_keys(array_filter($config->contextTypes, static fn ($m) => str_starts_with($m, 'text/') || $m === 'application/json')))) ?>) are sent as text.
        PDFs and images need a model that accepts files and images. Up to <?= round($config->contextMaxKb / 1024) ?> MB each.
        Every file adds to the cost of each analysis.
    </p>

    <?php if ($files): ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Actions</th><th>File</th><th>Type</th><th class="num">Size</th><th>Uploaded</th></tr></thead>
                <tbody>
                <?php foreach ($files as $f): ?>
                    <tr>
                        <td class="actions">
                            <form action="<?= site_url('admin/ai/features/' . $key . '/files/delete') ?>" method="post"
                                  onsubmit="return confirm('Delete <?= esc($f['name'], 'js') ?>?');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="name" value="<?= esc($f['name']) ?>">
                                <button type="submit" class="link link-danger">Delete</button>
                            </form>
                        </td>
                        <td class="mono"><?= esc($f['name']) ?></td>
                        <td><?= esc(ucfirst($f['kind'])) ?></td>
                        <td class="num"><?= esc(\App\Libraries\DbBackupService::humanSize($f['size'])) ?></td>
                        <td class="muted-cell"><?= esc(date('d M Y, H:i', $f['time'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <p class="muted-cell">No context files yet.</p>
    <?php endif; ?>

    <form action="<?= site_url('admin/ai/features/' . $key . '/files') ?>" method="post" enctype="multipart/form-data" class="sys-form mt">
        <?= csrf_field() ?>
        <label class="grow">Add files
            <input type="file" name="files[]" class="sys-input" multiple required
                   accept="<?= esc(implode(',', array_map(static fn ($e) => '.' . $e, array_keys($config->contextTypes)))) ?>">
        </label>
        <button type="submit" class="btn-gold btn-inline">Upload</button>
    </form>
</div>
