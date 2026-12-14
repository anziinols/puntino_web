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
                    "Analyse reviews" sends your prompt, the current guidelines and the post-race reviews you choose (all users; written from the
                    date and time you pick, up to the newest <?= (int) $config->insightsMaxReviews ?>) to the model, with performance stats the system measures, including how the tips compare with simply backing the favourite.
                    It returns an assessment, suggested system improvements and an updated list of up to <?= (int) $config->insightsMaxGuidelines ?> guidelines,
                    saved together as a new version. While this feature is on, the guidelines are added to every
                    <strong>Race analysis &amp; tips</strong> prompt (by race type).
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
            </div>

            <?php $utcIso = static fn (?string $utc) => $utc ? gmdate('Y-m-d\TH:i:s\Z', strtotime($utc . ' UTC')) : ''; ?>
            <form action="<?= site_url('admin/ai/insights/generate') ?>" method="post" class="insights-run"
                  onsubmit="this.querySelector('button').disabled = true; this.querySelector('button').textContent = 'Analysing reviews…';">
                <?= csrf_field() ?>
                <input type="hidden" name="from_utc" value="">
                <div class="insights-run-fields">
                    <label class="block-label">Reviews written from <small class="muted-cell">(your local time)</small>
                        <input type="datetime-local" class="sys-input" data-insights-from data-default-utc="<?= esc($utcIso($defaultFrom), 'attr') ?>">
                    </label>
                    <span class="insights-run-to">to now</span>
                    <label class="insights-run-check"><input type="checkbox" name="market_only" value="1" checked>
                        Only analyses made with the market baseline</label>
                </div>
                <p class="note">
                    The start time is filled in with when the market baseline began<?= $defaultFrom ? '' : ' (no such analyses yet)' ?>.
                    Clear it to read reviews from any time. The newest <?= (int) $config->insightsMaxReviews ?> matching reviews are read.
                </p>
                <button type="submit" class="btn-gold btn-inline" <?= $reviewCount && $model ? '' : 'disabled' ?>
                        title="<?= $reviewCount ? ($model ? 'Read the chosen reviews and update the guidelines' : 'Choose a model first') : 'No reviews yet' ?>">
                    <?= $guidelines ? 'Analyse reviews &amp; update guidelines' : 'Analyse reviews &amp; create guidelines' ?>
                </button>
            </form>
            <script>
                // The admin picks a local date and time; the server works in UTC. Also shows saved UTC times locally.
                (() => {
                    const input = document.querySelector('[data-insights-from]');
                    const hidden = input?.form.querySelector('input[name="from_utc"]');
                    const pad = n => String(n).padStart(2, '0');
                    const toLocalInput = d => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
                    if (input && hidden) {
                        const sync = () => { hidden.value = input.value ? new Date(input.value).toISOString() : ''; };
                        if (input.dataset.defaultUtc && !input.value) input.value = toLocalInput(new Date(input.dataset.defaultUtc));
                        input.max = toLocalInput(new Date());
                        input.addEventListener('input', sync);
                        input.addEventListener('change', sync);
                        sync();
                    }
                    document.querySelectorAll('time[data-utc]').forEach(t => {
                        t.textContent = new Date(t.dataset.utc).toLocaleString([], { day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' });
                    });
                })();
            </script>

            <?php if ($guidelines && $guidelines['summary']): ?>
                <p class="ai-note"><?= esc($guidelines['summary']) ?></p>
            <?php endif; ?>

            <?php if ($range = $guidelines['reportData']['range'] ?? null): ?>
                <?php $t = static fn (?string $utc) => $utc ? '<time data-utc="' . esc($utcIso($utc), 'attr') . '">' . esc(date('d M Y, H:i', strtotime($utc))) . ' UTC</time>' : ''; ?>
                <p class="note">
                    Read <?= (int) $guidelines['review_count'] ?> review<?= (int) $guidelines['review_count'] === 1 ? '' : 's' ?>
                    <?= $range['from'] ? 'written from ' . $t($range['from']) : 'from any time' ?> to <?= $t($range['to']) ?><?= $range['market_only'] ? ', market-baseline analyses only' : '' ?>.
                    <?php if ($range['first']): ?>Reviews found: <?= $t($range['first']) ?> – <?= $t($range['last']) ?>.<?php endif; ?>
                    <?= ! empty($range['capped']) ? 'More reviews matched than the ' . (int) $config->insightsMaxReviews . ' read; the oldest were left out.' : '' ?>
                </p>
            <?php endif; ?>

            <?php if ($report = $guidelines['reportData'] ?? null): ?>
                <?php
                $a   = $report['stats']['analysis'] ?? [];
                $mk  = $report['stats']['market'] ?? null; // reports made before the market stats have none
                $pct = static fn ($v) => $v === null ? '—' : $v . '%';
                ?>
                <h3 class="insights-sub">Performance</h3>
                <div class="insights-stats">
                    <div class="insights-stat"><span class="fg-label">Tips hit</span><b><?= $pct($a['hit_rate_pct'] ?? null) ?></b><small><?= (int) ($a['hits'] ?? 0) ?> of <?= (int) ($a['reviews'] ?? 0) ?> races</small></div>
                    <div class="insights-stat"><span class="fg-label">Pick 1 won</span><b><?= $pct($a['top_pick_rate_pct'] ?? null) ?></b><small><?= (int) ($a['top_pick_won'] ?? 0) ?> races</small></div>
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
                <p class="note">Guidelines are added to the race analysis prompt: general ones for every race, race-type ones for that type only.</p>
            <?php endif; ?>

            <?php if ($guidelines && $guidelines['list']): ?>
                <ol class="insights-list">
                    <?php foreach ($guidelines['list'] as $g): ?>
                        <li><?php if ($g['applies_to'] !== 'all'): ?><span class="badge insights-scope"><?= esc($scopes[$g['applies_to']]) ?></span> <?php endif; ?><?= esc($g['text']) ?><?php if (isset($g['support'])): ?> <small class="muted-cell">(<?= (int) $g['support'] ?> reviews)</small><?php endif; ?></li>
                    <?php endforeach; ?>
                </ol>
            <?php endif; ?>

            <details class="mt">
                <summary class="link">Edit guidelines by hand</summary>
                <form action="<?= site_url('admin/ai/insights') ?>" method="post" class="mt">
                    <?= csrf_field() ?>
                    <label class="block-label">One guideline per line. Start a line with [T], [H] or [G] for thoroughbred, harness or greyhound races only.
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
