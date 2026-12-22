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
                    After each post-race review, your prompt plus one recommendation becomes a question for each of the review's recommendations;
                    the review (summary, what went wrong, recommendations) is sent as the state. The model returns a probability for each
                    mistake category (plus "other"), never text, so you don't need to describe the output. A recommendation is counted in
                    its category when the model is at least <?= (int) round($config->reviewTriggerMinConfidence * 100) ?>% sure.
                    When one category reaches <?= (int) $config->reviewTriggerMin ?> reviews since the current guidelines, a background run
                    (<code>php spark reviews:auto</code>) reviews the other resulted races and updates the guidelines to address it.
                    Counts and status are on <a href="<?= site_url('admin/ai/features/' . \App\Libraries\ReviewInsightsService::FEATURE) ?>">Learnings from reviews</a>.
                </p>
            <?php elseif ($key === \App\Libraries\ReviewInsightsService::FEATURE): ?>
                <p class="note">
                    "Analyse reviews" sends your prompt, your additional context, the current guidelines and the post-race reviews you choose (all users; written from the
                    date and time you pick, up to the newest <?= (int) $config->insightsMaxReviews ?>) to the model, with performance stats the system measures, including how the tips compare with simply backing the favourite.
                    It returns an assessment, suggested system improvements and changes to the guidelines, saved together as a new version.
                    The list is refined, never rewritten: guidelines stay word for word unless the reviews show a reason to change one, at most
                    <?= (int) $config->insightsMaxNew ?> are added per update (up to <?= (int) $config->insightsMaxGuidelines ?> in all), and past guidelines
                    with a proven record are brought back. While this feature is on, the guidelines are added to every
                    <strong>Race analysis &amp; tips</strong> prompt (by race type).
                    The <a href="<?= site_url('admin/ai/features/' . \App\Libraries\ReviewTriggerService::FEATURE) ?>">review trigger</a> also
                    updates them by itself when the same kind of recommendation comes up in <?= (int) $config->reviewTriggerMin ?> reviews since the current guidelines.
                </p>
            <?php elseif ($key === \App\Libraries\ChecklistService::BUILDER): ?>
                <p class="note">
                    "Draft checklist" sends your prompt, the current checklist, how each item has done against race results (measured by the system)
                    and your additional context to the model. It returns a complete checklist, which opens in the editor below: nothing changes until you save it.
                    Each save is a new version. The checklist is scored on <a class="link" href="<?= site_url('checklist') ?>">Racing → Checklist</a> by
                    <a class="link" href="<?= site_url('admin/ai/features/' . \App\Libraries\ChecklistService::SCORING) ?>">Checklist scoring</a>.
                </p>
            <?php elseif ($key === \App\Libraries\ChecklistService::SCORING): ?>
                <p class="note">
                    "Score checklist" on <a class="link" href="<?= site_url('checklist') ?>">Racing → Checklist</a> sends your prompt, the race data and the checklist items
                    that apply to the race. The model only picks a point level and a short reason per runner and item; the system checks the conditions,
                    asks a second time for items that depend on another item's score, and adds up the totals. Results never reach the race analysis or tips.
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

    <?php
    $guidelineDraft = ($draft['target'] ?? '') === 'guidelines' ? $draft : null;
    $promptDraft    = ($draft['target'] ?? '') === 'prompt' ? $draft : null;
    ?>
    <?php if ($key === \App\Libraries\ReviewInsightsService::FEATURE): ?>
        <div class="sys-card">
            <h2>Additional context</h2>
            <p class="note">
                Anything the AI should know or do that the reviews don't show, such as track changes, your own observations or what the guidelines
                should focus on. It is sent with every review analysis, including the automatic ones.
                You can also have the AI update the guidelines or the prompt from it now: the draft opens on this page for you to check, and is only used once you save it.
            </p>
            <form action="<?= site_url('admin/ai/insights/context') ?>" method="post">
                <?= csrf_field() ?>
                <label class="block-label">Context for the AI
                    <textarea name="context" class="sys-input wide" rows="7" maxlength="<?= \App\Libraries\AiFeatureService::CONTEXT_MAX ?>" spellcheck="true"><?= esc(old('context', $settings['context'], false)) ?></textarea>
                </label>
                <button type="submit" name="next_step" value="save" class="btn-gold btn-inline">Save context</button>
                <button type="submit" name="next_step" value="guidelines" class="btn-ghost" <?= $model ? '' : 'disabled title="Choose a model first"' ?>>Save &amp; draft guidelines</button>
                <button type="submit" name="next_step" value="prompt" class="btn-ghost" <?= $model ? '' : 'disabled title="Choose a model first"' ?>>Save &amp; draft prompt</button>
            </form>
        </div>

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

            <?php if (isset($guidelines['reportData']['changes'])): ?>
                <?php $changes = $guidelines['reportData']['changes']; ?>
                <h3 class="insights-sub">What the last update changed</h3>
                <?php if ($changes === []): ?><p class="note">Nothing: every guideline was kept as it was.</p><?php endif; ?>
                <ul class="insights-improve">
                    <?php foreach (['restored' => 'brought back', 'refined' => 'refined', 'reverted' => 'earlier wording back', 'merged' => 'merged', 'added' => 'added', 'retired' => 'retired', 'refused' => 'not done'] as $kind => $label): ?>
                        <?php foreach ($changes[$kind] ?? [] as $c): ?>
                            <li><span class="badge insights-scope"><?= esc($label) ?></span> <?= esc($c['to'] ?? $c['text']) ?>
                                <?php if (isset($c['from'])): ?><br><small class="muted-cell">Was: <?= esc($c['from']) ?></small><?php endif; ?>
                                <?php if (! empty($c['record'])): ?><br><small class="muted-cell">Cited in <?= (int) $c['record']['cited'] ?> races: tips hit <?= (int) $c['record']['hit_pct'] ?>% (usual <?= (int) $c['record']['usual_pct'] ?>%), helped <?= (int) $c['record']['helped'] ?>, hurt <?= (int) $c['record']['hurt'] ?>.</small><?php endif; ?>
                                <?php if (! empty($c['reason'])): ?><br><small class="muted-cell"><?= esc($c['reason']) ?></small><?php endif; ?></li>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                </ul>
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
                        <li><?php if ($g['applies_to'] !== 'all'): ?><span class="badge insights-scope"><?= esc(\App\Libraries\ReviewInsightsService::scopeName($g)) ?></span> <?php endif; ?><?= esc($g['text']) ?><?php if (isset($g['support'])): ?> <small class="muted-cell">(<?= (int) $g['support'] ?> reviews<?= ! empty($g['verified']) ? ', counted from tags' : (array_key_exists('verified', $g) ? ', AI estimate' : '') ?>)</small><?php endif; ?><?php if (! empty($g['tag'])): ?> <span class="badge insights-scope" title="Error tag this guideline corrects"><?= esc(str_replace('_', ' ', $g['tag']) . (! empty($g['direction']) ? ' · ' . $g['direction'] : '')) ?></span><?php endif; ?>
                            <?php if ($r = $live['records'][\App\Libraries\GuidelineUpdater::key($g['text'])] ?? null): ?><br><small class="muted-cell"><?= $r['cited'] ? 'Cited in ' . (int) $r['cited'] . ' of ' . (int) $r['attached'] . ' races: tips hit ' . (int) $r['hit_pct'] . '% (usual ' . (int) $r['usual_pct'] . '%), helped ' . (int) $r['helped'] . ', hurt ' . (int) $r['hurt'] : 'Given to ' . (int) $r['attached'] . ' races, not cited yet' ?><?= in_array($r['status'], ['proven', 'failing'], true) ? ' · <strong>' . esc($r['status']) . '</strong>' : '' ?></small><?php endif; ?></li>
                    <?php endforeach; ?>
                </ol>
            <?php endif; ?>

            <?php if ($trigger): ?>
                <h3 class="insights-sub">Review trigger</h3>
                <p class="note">
                    The decision model sorts each review's recommendations into the mistake categories. Since the current guidelines
                    <?= $trigger['since'] ? '(' . esc(date('d M Y, H:i', strtotime($trigger['since']))) . ' UTC)' : '' ?>:
                    <?= (int) $trigger['classified'] ?> of <?= (int) $trigger['reviews'] ?> reviews sorted.
                    A category in <?= (int) $config->reviewTriggerMin ?> or more reviews starts a background run that reviews the other resulted races and updates the guidelines.
                    <?= $trigger['running'] ? '<span class="badge badge-pending">Running now</span>' : '' ?>
                </p>
                <?php if ($trigger['counts']): ?>
                    <ul class="insights-improve">
                        <?php foreach ($trigger['counts'] as $theme => $n): ?>
                            <li><span class="badge <?= $n >= $config->reviewTriggerMin ? 'insights-prio insights-prio-high' : 'insights-scope' ?>"><?= (int) $n ?> / <?= (int) $config->reviewTriggerMin ?></span>
                                <?= esc(str_replace('_', ' ', $theme)) ?> <small class="muted-cell"><?= esc($config->reviewErrorTags[$theme] ?? '') ?></small></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <?php if (! empty($guidelines['reportData']['focus'])): ?>
                    <p class="note">The current guidelines were updated by the trigger for:
                        <?= esc(implode(', ', array_map(static fn ($t, $n) => str_replace('_', ' ', $t) . " ({$n} reviews)", array_keys($guidelines['reportData']['focus']), $guidelines['reportData']['focus']))) ?>.</p>
                <?php endif; ?>
            <?php endif; ?>

            <?php if ($live): ?>
                <?php $fmtPct = static fn ($v) => $v === null ? '—' : $v . '%'; ?>
                <?php if ($live['versions']): ?>
                    <h3 class="insights-sub">Accuracy by guideline version</h3>
                    <p class="note">Every reviewed analysis, grouped by the guidelines attached when it was made. Error score: lower is better; "vs market" above 0 means the final chances beat the market alone. Small samples move a lot.</p>
                    <div class="table-wrap">
                        <table class="table">
                            <thead><tr><th>Version</th><th class="num">Races</th><th class="num">Tips hit</th><th class="num">Pick 1 won</th><th class="num">Error score</th><th class="num">Market</th><th class="num">vs market</th></tr></thead>
                            <tbody>
                            <?php foreach ($live['versions'] as $v): ?>
                                <tr>
                                    <td>
                                        <?php if ($v['id'] === 'none'): ?>No guidelines
                                        <?php else: ?><?= $v['created_at'] ? esc(date('d M Y, H:i', strtotime($v['created_at']))) : '<span class="mono">' . esc($v['id']) . '</span>' ?>
                                            <small class="muted-cell"><?= esc($v['model'] ?? 'by hand') ?></small><?= $v['current'] ? ' <span class="badge badge-success">in use</span>' : '' ?>
                                        <?php endif; ?>
                                    </td>
                                    <td class="num"><?= (int) $v['races'] ?></td>
                                    <td class="num"><?= $fmtPct($v['hit_rate_pct']) ?></td>
                                    <td class="num"><?= $fmtPct($v['pick1_rate_pct']) ?></td>
                                    <td class="num"><?= $v['error_score_final'] === null ? '—' : esc((string) $v['error_score_final']) ?></td>
                                    <td class="num"><?= $v['error_score_market'] === null ? '—' : esc((string) $v['error_score_market']) ?></td>
                                    <td class="num"><?= $v['error_vs_market_pct'] === null ? '—' : esc(($v['error_vs_market_pct'] > 0 ? '+' : '') . $v['error_vs_market_pct'] . '%') ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>

                <?php $err = $live['errors']; ?>
                <h3 class="insights-sub">Mistakes, tagged by reviews</h3>
                <?php if (! $err['tags']): ?>
                    <p class="note"><?= (int) $err['tagged_reviews'] ?> of <?= (int) $err['reviews'] ?> reviews carry error tags<?= $err['tagged_reviews'] ? ', with no mistakes tagged' : ' (reviews written before tags existed have none)' ?>.</p>
                <?php else: ?>
                    <p class="note">Counted by the system over the <?= (int) $err['tagged_reviews'] ?> tagged reviews (of <?= (int) $err['reviews'] ?>). Guidelines tied to a tag get their support from these counts once <?= (int) $config->insightsVerifyFrom ?> reviews are tagged.</p>
                    <div class="table-wrap">
                        <table class="table">
                            <thead><tr><th>Mistake</th><th class="num">Reviews</th><th class="num">Overrated</th><th class="num">Underrated</th><th>By race type</th></tr></thead>
                            <tbody>
                            <?php foreach ($err['tags'] as $tag => $t): ?>
                                <tr>
                                    <td><?= esc(str_replace('_', ' ', $tag)) ?> <small class="muted-cell"><?= esc($config->reviewErrorTags[$tag] ?? '') ?></small><?= ! empty($t['not_an_error']) ? ' <span class="badge badge-pending">not an analysis error</span>' : '' ?></td>
                                    <td class="num"><?= (int) $t['reviews'] ?></td>
                                    <td class="num"><?= (int) $t['overrated'] ?></td>
                                    <td class="num"><?= (int) $t['underrated'] ?></td>
                                    <td class="muted-cell"><?= esc(implode(' · ', array_map(static fn ($n, $k) => ($scopes[$k] ?? $k) . " {$n}", $t['by_type'], array_keys($t['by_type'])))) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            <?php endif; ?>

            <details class="mt" id="edit-guidelines" <?= $guidelineDraft ? 'open' : '' ?>>
                <summary class="link">Edit guidelines by hand</summary>
                <?php if ($guidelineDraft): ?>
                    <p class="ai-note mt"><strong>AI draft, not saved yet.</strong> <?= esc($guidelineDraft['summary']) ?></p>
                <?php endif; ?>
                <form action="<?= site_url('admin/ai/insights') ?>" method="post" class="mt">
                    <?= csrf_field() ?>
                    <?php if ($guidelineDraft): ?><input type="hidden" name="from_draft" value="1"><?php endif; ?>
                    <label class="block-label">One guideline per line. Start a line with [T], [H] or [G] for thoroughbred, harness or greyhound races only, and add a distance band for one distance only: [T staying], [H long], [G short] (T: short sprint, sprint, middle, staying; H: sprint, middle, long; G: short, middle, long).
                        <textarea name="guidelines" class="sys-input wide" rows="12" maxlength="20000"><?= esc($guidelineDraft['text'] ?? \App\Libraries\ReviewInsightsService::toText($guidelines['list'] ?? [])) ?></textarea>
                    </label>
                    <p class="note">
                        "Analyse reviews" and the review trigger build on this list, including lines you add here. A guideline you remove here is not
                        brought back by them.
                    </p>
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

    <?php if ($key === \App\Libraries\ChecklistService::BUILDER): ?>
        <?= $this->include('admin_ai_checklist_card') ?>
    <?php endif; ?>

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
</section>
<?php if ($guidelineDraft || $promptDraft): ?>
    <script>setTimeout(() => document.getElementById('<?= $promptDraft ? 'prompt' : 'edit-guidelines' ?>')?.scrollIntoView()); // after app.js scrolls the swapped page to the top</script>
<?php endif; ?>
<?= $this->endSection() ?>
