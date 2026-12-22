<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?>AI management<?= $this->endSection() ?>

<?php
/** "id · 128K context · $0.15 in / $0.60 out per 1M" for the model picker. */
$describe = static function (array $m): string {
    $parts = [$m['name']];

    if ($m['context_length']) {
        $parts[] = round($m['context_length'] / 1000) . 'K context';
    }

    if ($m['prompt_price'] === null || $m['completion_price'] === null) {
        $parts[] = 'variable price';
    } elseif ($m['prompt_price'] == 0 && $m['completion_price'] == 0) {
        $parts[] = 'Free';
    } elseif (($m['type'] ?? 'text') === 'decision') {
        $parts[] = '$' . round($m['prompt_price'] * 1e6, 3) . ' per 1M in';
    } else {
        $parts[] = '$' . round($m['prompt_price'] * 1e6, 3) . ' in / $' . round($m['completion_price'] * 1e6, 3) . ' out per 1M';
    }

    if (in_array('image', $m['input_modalities'], true)) {
        $parts[] = 'images';
    }

    return implode(' · ', $parts);
};
$catalogIds  = array_column($catalog, 'id');
$providers   = count(array_unique(array_map(static fn ($id) => strtok(ltrim($id, '~'), '/'), $catalogIds)));
// Chat and decision models go to different APIs, so each feature only offers its own kind
$isDecision     = static fn (string $key): bool => ($features[$key]['type'] ?? '') === 'decision';
$decisionModels = array_values(array_filter($catalog, static fn ($m) => ($m['type'] ?? 'text') === 'decision'));
$textModels     = array_values(array_filter($catalog, static fn ($m) => ($m['type'] ?? 'text') !== 'decision'));
$ready       = $hasKey && isset($models['default']);
?>

<?= $this->section('content') ?>
<section class="panel">
    <div class="panel-head">
        <div>
            <p class="eyebrow">System</p>
            <h1 class="h-page">AI management</h1>
        </div>
    </div>
    <p class="lead-sm">AI features call OpenRouter through one saved key. Pick a model per feature here; code never names a model, so switching models needs no deploy.</p>

    <?php if (! $ready): ?>
        <div class="warn" role="status">AI is not set up yet: <?= ! $hasKey ? 'save an OpenRouter API key' . (isset($models['default']) ? '.' : ', then choose a default model.') : 'choose a default model.' ?></div>
    <?php endif; ?>

    <div class="sys-card">
        <h2>AI features</h2>
        <p class="note">Where AI is used in Puntino. Configure a feature to change its instructions or give it reference files.</p>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Actions</th>
                        <th>Feature</th>
                        <th>Used in</th>
                        <th>Model</th>
                        <th>Status</th>
                        <th class="num">Context files</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($featureStatus as $key => $s): ?>
                    <tr>
                        <td class="actions">
                            <?php if ($s['configurable']): ?>
                                <a href="<?= site_url(\App\Libraries\AiFeatureService::page($key)) ?>" class="link">Configure</a>
                            <?php else: ?>—<?php endif; ?>
                        </td>
                        <td>
                            <strong><?= esc($features[$key]['label']) ?></strong>
                            <div class="fg-sub"><?= $s['custom'] ? 'Custom prompt' : 'Default prompt' ?></div>
                        </td>
                        <td class="muted-cell"><?= esc($features[$key]['where'] ?? '—') ?></td>
                        <td class="mono"><?= esc($s['model'] ?? 'not set') ?><?= isset($models[$key]) || $s['model'] === null ? '' : ' <span class="fg-sub">(default)</span>' ?></td>
                        <td>
                            <?php if (! $s['enabled']): ?>
                                <span class="badge badge-pending">Off</span>
                            <?php elseif ($ready && $s['model'] !== null): ?>
                                <span class="badge badge-success">On</span>
                            <?php else: ?>
                                <span class="badge badge-error">Needs setup</span>
                            <?php endif; ?>
                        </td>
                        <td class="num"><?= $s['files'] ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="sys-grid">
        <div class="sys-card">
            <h2>API key</h2>
            <?php if ($hasKey): ?>
                <p class="note">Saved <?= esc(date('d M Y, H:i', $keySavedAt)) ?>. The key is stored on the server only and is never shown again.</p>
            <?php else: ?>
                <p class="note">No key saved. Create one at <a class="link" href="https://openrouter.ai/settings/keys" target="_blank" rel="noopener">openrouter.ai/settings/keys</a> and set a credit limit on it.</p>
            <?php endif; ?>

            <form action="<?= site_url('admin/ai/key') ?>" method="post" class="sys-form">
                <?= csrf_field() ?>
                <label class="grow">OpenRouter API key
                    <input type="password" name="api_key" class="sys-input" autocomplete="new-password" spellcheck="false" placeholder="sk-or-…" required>
                </label>
                <button type="submit" class="btn-gold btn-inline"><?= $hasKey ? 'Replace key' : 'Save key' ?></button>
            </form>

            <?php if ($hasKey): ?>
                <div class="btn-row">
                    <form action="<?= site_url('admin/ai/key/check') ?>" method="post">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn-ghost">Check key &amp; usage</button>
                    </form>
                    <form action="<?= site_url('admin/ai/key/delete') ?>" method="post" onsubmit="return confirm('Remove the OpenRouter key? AI features stop working until a new key is saved.');">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn-danger">Remove key</button>
                    </form>
                </div>
            <?php endif; ?>
        </div>

        <div class="sys-card">
            <h2>Available models</h2>
            <?php if ($catalog): ?>
                <p class="note"><?= count($textModels) ?> text models and <?= count($decisionModels) ?> decision models from <?= $providers ?> providers, loaded <?= esc(date('d M Y, H:i', strtotime($catalogLoadedAt . ' UTC'))) ?>.</p>
            <?php else: ?>
                <p class="note">No model list loaded. You can still type a model id such as <span class="mono">openai/gpt-4o-mini</span>.</p>
            <?php endif; ?>
            <form action="<?= site_url('admin/ai/models') ?>" method="post">
                <?= csrf_field() ?>
                <button type="submit" class="btn-ghost"><?= $catalog ? 'Reload models' : 'Load models' ?></button>
            </form>
        </div>
    </div>

    <div class="sys-card">
        <h2>Model per feature</h2>
        <p class="note">Type to search by name, provider or id. Features left empty use the default model.</p>
        <form action="<?= site_url('admin/ai/assignments') ?>" method="post">
            <?= csrf_field() ?>
            <?php foreach ($features as $key => $feature): ?>
                <?php $current = $models[$key] ?? ''; ?>
                <div class="feature-row">
                    <div>
                        <label for="model-<?= esc($key, 'attr') ?>"><strong><?= esc($feature['label']) ?></strong><?= $key === 'default' ? ' <span class="gold">*</span>' : '' ?></label>
                        <p class="note"><?= esc($feature['description']) ?></p>
                    </div>
                    <div>
                        <input type="text" id="model-<?= esc($key, 'attr') ?>" name="models[<?= esc($key, 'attr') ?>]" value="<?= esc($current) ?>"
                               class="sys-input mono wide" list="<?= $isDecision($key) ? 'ai-decision-models' : 'ai-models' ?>" autocomplete="off" spellcheck="false"
                               placeholder="<?= $key === 'default' ? 'author/model' : ($isDecision($key) ? 'Choose a decision model, e.g. ~typesafe/jev-latest' : 'Use the default model (' . esc($models['default'] ?? 'not set') . ')') ?>"
                               <?= $key === 'default' ? 'required' : '' ?>>
                        <?php if ($isDecision($key)): ?>
                            <p class="note">Decision models only<?= $catalog && ! $decisionModels ? ' — none loaded yet, click Reload models' : '' ?>. Leave empty to switch this feature off.</p>
                        <?php endif; ?>
                        <?php if ($current !== '' && $catalog && ! in_array($current, $catalogIds, true)): ?>
                            <p class="field-warn"><?= esc($current) ?> is no longer listed by OpenRouter.</p>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
            <datalist id="ai-models">
                <?php foreach ($textModels as $m): ?>
                    <option value="<?= esc($m['id']) ?>"><?= esc($describe($m)) ?></option>
                <?php endforeach; ?>
            </datalist>
            <datalist id="ai-decision-models">
                <?php foreach ($decisionModels as $m): ?>
                    <option value="<?= esc($m['id']) ?>"><?= esc($describe($m)) ?></option>
                <?php endforeach; ?>
            </datalist>
            <button type="submit" class="btn-gold btn-inline">Save models</button>
        </form>
    </div>

    <div class="sys-card">
        <h2>Test</h2>
        <p class="note">Sends one prompt through a feature's model. Nothing is stored except the model, token count and cost.</p>
        <form action="<?= site_url('admin/ai/test') ?>" method="post">
            <?= csrf_field() ?>
            <div class="sys-form">
                <label>Feature
                    <select name="feature" class="sys-input">
                        <?php foreach ($features as $key => $feature): ?>
                            <?php if ($isDecision($key)) continue; // the test console sends a chat prompt ?>
                            <option value="<?= esc($key) ?>" <?= ($test['feature'] ?? '') === $key ? 'selected' : '' ?>>
                                <?= esc($feature['label']) ?> — <?= esc($models[$key] ?? $models['default'] ?? 'no model') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>
            <label class="block-label">Prompt
                <textarea name="prompt" class="sys-input wide" rows="3" maxlength="2000" required><?= esc($test['prompt'] ?? 'Say hello in five words.') ?></textarea>
            </label>
            <button type="submit" class="btn-gold btn-inline" <?= $ready ? '' : 'disabled' ?>>Send test</button>
        </form>

        <?php if ($test): ?>
            <p class="note mt"><span class="mono"><?= esc($test['model']) ?></span> · <?= (int) $test['tokens'] ?> tokens<?= $test['cost'] !== null ? ' · $' . esc((string) $test['cost']) : '' ?></p>
            <div class="ai-reply"><?= esc($test['reply']) ?></div>
        <?php endif; ?>
    </div>

    <?= view('admin_audit_history', ['history' => $history, 'title' => 'Recent AI activity', 'empty' => 'No AI actions yet.']) ?>
</section>
<?= $this->endSection() ?>
