<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?><?= esc($feature['label']) ?> · AI<?= $this->endSection() ?>

<?= $this->section('content') ?>
<section class="panel">
    <a href="<?= site_url('admin/ai') ?>" class="btn-back">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 5l-7 7 7 7"/></svg>
        <span>Back to AI management</span>
    </a>
    <div class="panel-head">
        <div>
            <p class="eyebrow">AI feature</p>
            <h1 class="h-page"><?= esc($feature['label']) ?></h1>
        </div>
    </div>
    <p class="lead-sm"><?= esc($feature['description']) ?></p>

    <div class="sys-grid">
        <div class="sys-card">
            <dl class="kv">
                <dt>Used in</dt><dd><?= esc($feature['where'] ?? '—') ?></dd>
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
            <?php if (($feature['type'] ?? '') === 'decision'): ?>
                <p class="note">
                    This feature uses a <strong>decision model</strong> (such as TypeSafe Jev) through OpenRouter's Decisions API.
                    Your prompt is the question's instructions; the race data, the analyst's tips and any text context files are sent as the state.
                    The model returns a probability for each tipped runner (plus "an untipped runner wins"), never text,
                    so you don't need to describe the output. PDFs and images are not sent.
                </p>
            <?php else: ?>
                <p class="note">
                    Each request sends your prompt as the model's instructions, then the race data from the page,
                    then every context file below. Puntino adds a fixed reply format after your prompt so the tips can be displayed;
                    you don't need to describe the output.
                </p>
            <?php endif; ?>
        </div>
    </div>

    <div class="sys-card">
        <h2>Prompt</h2>
        <form action="<?= site_url('admin/ai/features/' . $key) ?>" method="post">
            <?= csrf_field() ?>
            <div class="field-check sys-check">
                <label><input type="checkbox" name="enabled" value="1" <?= $settings['enabled'] ? 'checked' : '' ?>> Feature switched on</label>
            </div>
            <label class="block-label">Instructions for the AI
                <textarea name="prompt" class="sys-input wide mono" rows="16" maxlength="20000" spellcheck="true"><?= esc($settings['prompt']) ?></textarea>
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
</section>
<?= $this->endSection() ?>
