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
            <?php elseif ($key === \App\Libraries\ReviewInsightsService::FEATURE): ?>
                <p class="note">
                    "Analyse reviews" sends your prompt, the current guidelines and the newest <?= (int) $config->insightsMaxReviews ?> post-race reviews
                    (all users) to the model, with performance stats the system measures for both the race analysis AI and the tip decision model.
                    It returns an assessment of each AI, suggested system improvements and an updated list of up to <?= (int) $config->insightsMaxGuidelines ?> guidelines,
                    saved together as a new version. While this feature is on, race-type guidelines are added to every
                    <strong>Race analysis &amp; tips</strong> prompt and decision-model guidelines to the <strong>Tip decision model</strong>'s instructions.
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

    <?php if ($key === \App\Libraries\ReviewInsightsService::FEATURE): ?>
        <?php $scopes = \App\Libraries\ReviewInsightsService::SCOPES; ?>
        <div class="sys-card">
            <div class="insights-head">
                <div>
                    <h2>Guidelines for race analysis</h2>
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
                </div>
                <form action="<?= site_url('admin/ai/insights/generate') ?>" method="post"
                      onsubmit="this.querySelector('button').disabled = true; this.querySelector('button').textContent = 'Analysing reviews…';">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn-gold btn-inline" <?= $reviewCount && $model ? '' : 'disabled' ?>
                            title="<?= $reviewCount ? ($model ? 'Read all reviews and update the guidelines' : 'Choose a model first') : 'No reviews yet' ?>">
                        <?= $guidelines ? 'Analyse reviews &amp; update guidelines' : 'Analyse reviews &amp; create guidelines' ?>
                    </button>
                </form>
            </div>

            <?php if ($guidelines && $guidelines['summary']): ?>
                <p class="ai-note"><?= esc($guidelines['summary']) ?></p>
            <?php endif; ?>

            <?php if ($report = $guidelines['reportData'] ?? null): ?>
                <?php
                $a   = $report['stats']['analysis'] ?? [];
                $d   = $report['stats']['decision'] ?? [];
                $pct = static fn ($v) => $v === null ? '—' : $v . '%';
                ?>
                <h3 class="insights-sub">Performance</h3>
                <div class="insights-stats">
                    <div class="insights-stat"><span class="fg-label">Tips hit</span><b><?= $pct($a['hit_rate_pct'] ?? null) ?></b><small><?= (int) ($a['hits'] ?? 0) ?> of <?= (int) ($a['reviews'] ?? 0) ?> races</small></div>
                    <div class="insights-stat"><span class="fg-label">Pick 1 won</span><b><?= $pct($a['top_pick_rate_pct'] ?? null) ?></b><small><?= (int) ($a['top_pick_won'] ?? 0) ?> races</small></div>
                    <div class="insights-stat insights-stat-dot"><span class="fg-label"><span class="ai-likely-dot"></span>Green dot won</span><b><?= $pct($d['likely_hit_rate_pct'] ?? null) ?></b><small><?= (int) ($d['likely_hit_won'] ?? 0) ?> of <?= (int) ($d['races_scored'] ?? 0) ?> scored races</small></div>
                    <div class="insights-stat"><span class="fg-label">Dot's avg probability</span><b><?= $pct($d['avg_likely_probability_pct'] ?? null) ?></b><small>vs <?= $pct($d['likely_hit_rate_pct'] ?? null) ?> actual (calibration)</small></div>
                    <div class="insights-stat"><span class="fg-label">Dot vs pick 1</span><b><?= (int) ($d['disagreed_with_pick1'] ?? 0) ?> disagreements</b><small>dot won <?= (int) ($d['disagreed_dot_won'] ?? 0) ?> · pick 1 won <?= (int) ($d['disagreed_pick1_won'] ?? 0) ?></small></div>
                    <div class="insights-stat"><span class="fg-label">Untipped winner</span><b><?= $pct($d['untipped_winner_rate_pct'] ?? null) ?></b><small>model said <?= $pct($d['avg_untipped_probability_pct'] ?? null) ?></small></div>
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
                    <div>
                        <h3 class="insights-sub">Tip decision model (green dot)</h3>
                        <p><?= esc($report['decision_assessment'] ?: 'No assessment.') ?></p>
                    </div>
                </div>

                <?php if (! empty($report['improvements'])): ?>
                    <h3 class="insights-sub">Suggested system improvements</h3>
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

                <h3 class="insights-sub">Guidelines</h3>
                <p class="note">Race-type guidelines are added to the race analysis prompt; <span class="badge insights-scope">Decision model</span> ones to the tip decision model's instructions.</p>
            <?php endif; ?>

            <?php if ($guidelines && $guidelines['list']): ?>
                <ol class="insights-list">
                    <?php foreach ($guidelines['list'] as $g): ?>
                        <li><?php if ($g['applies_to'] !== 'all'): ?><span class="badge insights-scope"><?= esc($scopes[$g['applies_to']]) ?></span> <?php endif; ?><?= esc($g['text']) ?></li>
                    <?php endforeach; ?>
                </ol>
            <?php endif; ?>

            <details class="mt">
                <summary class="link">Edit guidelines by hand</summary>
                <form action="<?= site_url('admin/ai/insights') ?>" method="post" class="mt">
                    <?= csrf_field() ?>
                    <label class="block-label">One guideline per line. Start a line with [T], [H] or [G] for thoroughbred, harness or greyhound races only, or [D] for the tip decision model.
                        <textarea name="guidelines" class="sys-input wide" rows="12" maxlength="20000"><?= esc(\App\Libraries\ReviewInsightsService::toText($guidelines['list'] ?? [])) ?></textarea>
                    </label>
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
    <?php endif; ?>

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
