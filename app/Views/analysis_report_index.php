<?php

use App\Libraries\AnalysisStats;
use App\Libraries\HitRule;
use App\Libraries\PatternStats;
use App\Models\RaceAnalysisModel;

/** @var array $filters @var array $models @var array $stats @var array $compare @var int $pending @var array $patterns */

// Display helpers (formatting only)
$pct  = static fn ($v, int $dp = 0) => $v === null ? '—' : number_format((float) $v, $dp) . '%';
$num  = static fn ($v, int $dp = 1) => $v === null ? '—' : number_format((float) $v, $dp);
$rate = static fn (int $part, int $total) => $total > 0 ? 100 * $part / $total : null;
$disc = static fn (string $d) => AnalysisStats::DISCIPLINES[$d] ?? 'Unknown';

$hasData     = $stats['races'] > 0;
$excluded    = $stats['abandoned'] + $stats['unavailable'];
$profileKeys = array_values(array_filter(['all', 'T', 'G', 'H', '?'], static fn ($k) => isset($stats['profiles'][$k])));

// One bar cell: a thin track with a fill, the number beside it (text keeps the text colour)
$bar = static function (?float $value, string $kind = 'hit') use ($pct) {
    if ($value === null) {
        return '<span class="muted-cell">—</span>';
    }
    $w = max(0, min(100, $value));

    return '<span class="an-bar an-bar-' . $kind . '"><span class="an-bar-track"><span class="an-bar-fill" style="width:' . number_format($w, 1, '.', '') . '%"></span></span>'
        . '<span class="an-bar-val">' . $pct($value) . '</span></span>';
};
?>
<?= $this->extend('templates/main_template') ?>

<?= $this->section('title') ?>Analysis<?= $this->endSection() ?>

<?= $this->section('content') ?>
<section class="panel analysis" id="analysis" data-settle-url="<?= esc(site_url('analysis/settle'), 'attr') ?>" data-pending="<?= (int) $pending ?>">
    <div class="panel-head db-head">
        <div>
            <p class="eyebrow">AI performance</p>
            <h1 class="h-page">Analysis</h1>
        </div>
    </div>

    <?php /* Filters: plain GET form; analysis.js submits it when a field changes */ ?>
    <form method="get" action="<?= site_url('analysis') ?>" class="rc-controls an-filters" id="anFilters" data-no-ajax>
        <label class="an-field"><span class="an-label">Type</span>
            <select name="discipline">
                <option value="">All types</option>
                <?php foreach (AnalysisStats::DISCIPLINES as $k => $label): ?>
                    <option value="<?= $k ?>" <?= $filters['discipline'] === $k ? 'selected' : '' ?>><?= esc($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="an-field"><span class="an-label">Analysis</span>
            <select name="variant">
                <option value="">All kinds</option>
                <?php foreach (RaceAnalysisModel::VARIANTS as $k => $label): ?>
                    <option value="<?= $k ?>" <?= $filters['variant'] === $k ? 'selected' : '' ?>><?= esc($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="an-field"><span class="an-label">Source</span>
            <select name="source">
                <option value="">All sources</option>
                <option value="ladbrokes" <?= $filters['source'] === 'ladbrokes' ? 'selected' : '' ?>>Ladbrokes</option>
            </select>
        </label>
        <label class="an-field an-field-wide"><span class="an-label">AI model</span>
            <select name="model">
                <option value="">All models</option>
                <?php foreach ($models as $m): ?>
                    <option value="<?= esc($m, 'attr') ?>" <?= $filters['model'] === $m ? 'selected' : '' ?>><?= esc($m) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="an-field"><span class="an-label">From</span>
            <input type="date" name="from" class="rc-input" value="<?= esc($filters['from'], 'attr') ?>">
        </label>
        <label class="an-field"><span class="an-label">To</span>
            <input type="date" name="to" class="rc-input" value="<?= esc($filters['to'], 'attr') ?>">
        </label>
        <noscript><button type="submit" class="btn-gold btn-inline">Apply</button></noscript>
        <a href="<?= site_url('analysis') ?>" class="an-reset">Reset</a>
    </form>

    <p class="an-rule"><strong>Hit</strong> = the winner was the AI's pick 1 or pick 2.
        <strong>Miss</strong> = the winner was any other runner. Lower picks, value and roughie tips don't count.
        <strong>Missed %</strong> = how far all the tips, value and roughie included, missed the first four places (the first three when there are only 3 tips), in any order. 3 in the first four = 25% missed; 2 in the first three = 33.3%; none = 100%.
        <strong>Hit %</strong> = the rest: 3 in the first four = 75% hit.
        A race with more than one analysis (with odds, without, merger) counts once for each; choose one under Analysis to see it alone.</p>

    <div id="settleBox" class="an-settle" role="status" <?= $pending ? '' : 'hidden' ?>>
        <span class="ai-spinner" aria-hidden="true"></span>
        <span id="settleText">Checking <?= (int) $pending ?> saved race<?= $pending === 1 ? '' : 's' ?> for results…</span>
    </div>

    <?php if (! $hasData): ?>
        <div class="an-empty">
            <p><strong>No finished races to analyse yet.</strong></p>
            <p>Save an AI analysis on the <a class="link" href="<?= site_url('form-guide') ?>">form guide</a>. Once the race has run, its result is checked here automatically and counted as a hit or a miss.</p>
            <?php if ($excluded): ?>
                <p class="muted-cell"><?= $stats['abandoned'] ?> abandoned, <?= $stats['unavailable'] ?> with no result available (not counted).</p>
            <?php endif; ?>
        </div>
    <?php else: ?>

    <?php /* ---------- Headline ---------- */ ?>
    <div class="an-tiles">
        <div class="an-tile">
            <span class="an-tile-label">Analyses</span>
            <span class="an-tile-value"><?= number_format($stats['races']) ?></span>
            <span class="an-tile-note"><?= $excluded ? $excluded . ' abandoned / no result, not counted' : 'of ' . count(array_unique(array_column($stats['recent'], 'raceId'))) . ' races with a result' ?></span>
        </div>
        <div class="an-tile">
            <span class="an-tile-label"><i class="an-key an-key-hit" aria-hidden="true"></i>Hits</span>
            <span class="an-tile-value"><?= number_format($stats['hits']) ?></span>
            <span class="an-tile-note">the winner was pick 1 or pick 2</span>
        </div>
        <div class="an-tile">
            <span class="an-tile-label"><i class="an-key an-key-miss" aria-hidden="true"></i>Misses</span>
            <span class="an-tile-value"><?= number_format($stats['misses']) ?></span>
            <span class="an-tile-note">the winner was any other runner</span>
        </div>
        <div class="an-tile">
            <span class="an-tile-label">Average hit</span>
            <span class="an-tile-value"><?= $pct(HitRule::hitPct(AnalysisStats::averageMissed($stats['missed'])), 1) ?></span>
            <span class="an-tile-note">of the first four places filled by our tips · <?= $stats['missed']['races'] ?> races</span>
        </div>
        <div class="an-tile">
            <span class="an-tile-label">Average missed</span>
            <span class="an-tile-value"><?= $pct(AnalysisStats::averageMissed($stats['missed']), 1) ?></span>
            <span class="an-tile-note">all tips against the first four places · <?= $stats['missed']['races'] ?> races, hits included</span>
        </div>
        <div class="an-tile an-tile-rate">
            <span class="an-tile-label">Hit rate</span>
            <span class="an-tile-value"><?= $pct($rate($stats['hits'], $stats['races'])) ?></span>
            <span class="an-tile-note"><?= $stats['hits'] ?> of <?= $stats['races'] ?> analyses</span>
        </div>
        <div class="an-tile">
            <span class="an-tile-label">Hits to misses</span>
            <span class="an-tile-value"><?= esc(HitRule::ratio($stats['hits'], $stats['misses'])) ?></span>
            <span class="an-tile-note"><?= $stats['hits'] ?> hit<?= $stats['hits'] === 1 ? '' : 's' ?> to <?= $stats['misses'] ?> miss<?= $stats['misses'] === 1 ? '' : 'es' ?></span>
        </div>
        <div class="an-tile">
            <span class="an-tile-label">Top pick won</span>
            <span class="an-tile-value"><?= $pct($rate($stats['topWon'], $stats['races'])) ?></span>
            <span class="an-tile-note"><?= $stats['topWon'] ?> of <?= $stats['races'] ?> races</span>
        </div>
        <?php $ex = $stats['exotics']; ?>
        <div class="an-tile">
            <span class="an-tile-label">Quinella hits</span>
            <span class="an-tile-value"><?= number_format($ex['quinella']) ?></span>
            <span class="an-tile-note"><?= $pct($rate($ex['quinella'], $ex['quinellaRaces'])) ?> of <?= $ex['quinellaRaces'] ?> races · picks 1 and 2 ran 1st and 2nd, any order</span>
        </div>
        <div class="an-tile">
            <span class="an-tile-label">Trifecta hits</span>
            <span class="an-tile-value"><?= number_format($ex['trifecta']) ?></span>
            <span class="an-tile-note"><?= $pct($rate($ex['trifecta'], $ex['trifectaRaces'])) ?> of <?= $ex['trifectaRaces'] ?> races · picks 1, 2, 3 ran 1st, 2nd, 3rd in order</span>
        </div>
        <div class="an-tile">
            <span class="an-tile-label">Boxed trifecta hits</span>
            <span class="an-tile-value"><?= number_format($ex['trifectaBox']) ?></span>
            <span class="an-tile-note"><?= $pct($rate($ex['trifectaBox'], $ex['trifectaRaces'])) ?> of <?= $ex['trifectaRaces'] ?> races · the same three in any order</span>
        </div>
    </div>

    <?php /* ---------- With odds, without odds and the merger, on the same races ---------- */
    $kinds = RaceAnalysisModel::VARIANTS; ?>
    <section class="an-card" id="compare">
        <h2 class="an-h">Which analysis works best <span class="rc-count"><?= $compare['races'] ?> shared race<?= $compare['races'] === 1 ? '' : 's' ?></span></h2>
        <p class="an-sub">With odds, without odds and the merger, compared only on races they share, so each one faced the same races.<?= $compare['races'] && count($compare['variants']) < 3 ? ' No finished race has a merger yet.' : '' ?></p>
        <?php if (! $compare['races']): ?>
            <p class="muted-cell">No finished race has been analysed both ways yet. On the form guide, save an analysis with odds and one without for the same race, then use the Merger tab.</p>
        <?php else: ?>
        <div class="table-wrap"><table class="table an-group an-stack">
            <thead><tr><th>Analysis</th><th class="num">Hits</th><th class="num">Misses</th><th>Hit rate</th><th class="num">Top pick won</th>
                <th class="num" title="How much of the first four places all the tips filled, in any order">Average hit</th>
                <th class="num" title="Races where this was the only one with a hit">Only one to hit</th>
                <th class="num" title="Quinellas, trifectas and boxed trifectas its picks would have won">Quin / tri / boxed</th></tr></thead>
            <tbody>
            <?php foreach ($compare['groups'] as $k => $g): ?>
                <tr>
                    <th scope="row" class="an-name"><?= esc($kinds[$k]) ?></th>
                    <td class="num" data-label="Hits"><?= $g['hits'] ?></td>
                    <td class="num" data-label="Misses"><?= $g['misses'] ?></td>
                    <td data-label="Hit rate"><?= $bar($rate($g['hits'], $g['races'])) ?></td>
                    <td class="num" data-label="Top pick won"><?= $g['topWon'] ?> <small class="muted-cell"><?= $pct($rate($g['topWon'], $g['races'])) ?></small></td>
                    <td class="num" data-label="Average hit"><?= $pct(HitRule::hitPct(AnalysisStats::averageMissed($g['missed'])), 1) ?></td>
                    <td class="num" data-label="Only one to hit"><?= $compare['alone'][$k] ?></td>
                    <td class="num" data-label="Quin / tri / boxed"><?= "{$g['exotics']['quinella']} / {$g['exotics']['trifecta']} / {$g['exotics']['trifectaBox']}" ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <p class="an-sub"><b><?php $lead = $compare['lead'];
            echo $lead['diff'] === 0 ? esc("{$kinds[$lead['best']]} and {$kinds[$lead['next']]} are level on hits.")
                : esc("{$kinds[$lead['best']]} leads {$kinds[$lead['next']]} by {$lead['diff']} hit" . ($lead['diff'] === 1 ? '' : 's') . '.'); ?></b>
            <?= $lead['clear'] ? 'That is more than chance would easily give.' : ($compare['races'] < AnalysisStats::MIN_COMPARED
                ? 'Too early to say which is best: wait for at least ' . AnalysisStats::MIN_COMPARED . ' shared races.' : 'A difference this small can easily be chance.') ?></p>
        <?php endif; ?>

        <?php if ($compare['list']): $shown = array_slice($compare['list'], 0, 50); ?>
        <h3 class="insights-sub">Race by race, side by side</h3>
        <p class="an-sub">Hit = the winner was its pick 1 or pick 2. Beside it: where its pick 1 finished.</p>
        <div class="table-wrap"><table class="table an-group an-stack">
            <thead><tr><th>Race</th><th>Winner</th><?php foreach ($kinds as $label): ?><th><?= esc($label) ?></th><?php endforeach; ?></tr></thead>
            <tbody>
            <?php foreach ($shown as $race): $any = reset($race); ?>
                <tr>
                    <th scope="row" class="an-name"><?= esc(($any['meeting'] ? $any['meeting'] . ' · ' : '') . $any['race']) ?> <small class="muted-cell"><?= esc(date('j M', strtotime($any['date']))) ?></small></th>
                    <td data-label="Winner">#<?= esc($any['winner']['number']) ?> <?= esc($any['winner']['name']) ?></td>
                    <?php foreach ($kinds as $k => $label): $v = $race[$k] ?? null; ?>
                        <td data-label="<?= esc($label) ?>"><?php if ($v === null): ?><span class="muted-cell">Not made</span><?php else: ?>
                            <span class="badge an-b-<?= $v['hit'] ? 'hit' : 'miss' ?>"><?= $v['hit'] ? 'Hit' : 'Miss' ?></span>
                            <small class="muted-cell"><?= $v['top'] ? '<span title="Its pick 1: ' . esc($v['top']['name'], 'attr') . '">#' . esc($v['top']['number']) . ' ran ' . esc(lcfirst(AnalysisStats::BUCKETS[$v['topPos']] ?? '—')) . '</span>' : '' ?></small><?php endif; ?></td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php if (count($compare['list']) > 50): ?><p class="muted-cell">The newest 50 of <?= count($compare['list']) ?> races.</p><?php endif; ?>
        <?php endif; ?>
    </section>

    <?php /* ---------- The AI against the market alone ---------- */
    $mk = $stats['market']; ?>
    <section class="an-card" id="vsMarket">
        <h2 class="an-h">AI against the market</h2>
        <p class="an-sub">The same hit rule applied to the market alone: a hit when the winner was one of the two shortest-priced runners.
            The AI adds value only when it beats these. Races analysed without odds are left out<?= $filters['variant'] === 'merger' ? '' : ', and mergers too' ?>. <?= $mk['races'] && $mk['preRace'] < $mk['races']
                ? ($mk['races'] - $mk['preRace']) . ' race' . ($mk['races'] - $mk['preRace'] === 1 ? '' : 's') . ' had no saved pre-race odds and use the final odds instead.'
                : 'Prices are the ones the AI saw when it made the analysis.' ?></p>
        <?php if (! $mk['races']): ?>
            <p class="muted-cell">No race in this view has odds to compare with.</p>
        <?php else: ?>
        <?php
        $return = static fn (array $b) => $b['bets'] ? ($b['back'] >= $b['bets'] ? '+' : '−') . number_format(abs(100 * ($b['back'] / $b['bets'] - 1)), 0) . '%' : '—';
        $sides  = [
            ['AI analysis', '', $mk['aiHits'], $mk['aiTopWon'], $mk['aiExotics'], $mk['bets']['ai'], 'hit'],
            ['Market only', '(shortest prices)', $mk['hits'], $mk['favWon'], $mk['mktExotics'], $mk['bets']['fav'], 'miss'],
        ];
        ?>
        <div class="table-wrap"><table class="table an-group an-stack">
            <thead><tr><th></th><th class="num">Races</th><th>Hit rate</th><th>Winner picked first</th><th class="num">Quinella</th><th class="num">Trifecta</th><th class="num">Boxed trifecta</th>
                <th class="num" title="Profit or loss on the same win bet on the first pick in every race, at the odds the AI saw">Return on first pick</th></tr></thead>
            <tbody>
            <?php foreach ($sides as [$name, $note, $hits, $first, $x, $bet, $kind]): ?>
                <tr>
                    <th scope="row" class="an-name"><?= $name ?> <small class="muted-cell"><?= $note ?></small></th>
                    <td class="num" data-label="Races"><?= $mk['races'] ?></td>
                    <td data-label="Hit rate"><?= $bar($rate($hits, $mk['races']), $kind) ?></td>
                    <td data-label="Winner picked first"><?= $bar($rate($first, $mk['races']), $kind) ?></td>
                    <td class="num" data-label="Quinella"><?= $x['quinella'] ?> <small class="muted-cell"><?= $pct($rate($x['quinella'], $x['quinellaRaces'])) ?></small></td>
                    <td class="num" data-label="Trifecta"><?= $x['trifecta'] ?> <small class="muted-cell"><?= $pct($rate($x['trifecta'], $x['trifectaRaces'])) ?></small></td>
                    <td class="num" data-label="Boxed trifecta"><?= $x['trifectaBox'] ?> <small class="muted-cell"><?= $pct($rate($x['trifectaBox'], $x['trifectaRaces'])) ?></small></td>
                    <td class="num" data-label="Return on first pick"><?= $return($bet) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <p class="an-sub"><?php
            $diff = $mk['aiHits'] - $mk['hits'];
            echo $diff === 0 ? 'Same number of hits as the market alone: the AI picks have not added anything yet.'
                : ($diff > 0 ? "The AI had {$diff} more hit" . ($diff === 1 ? '' : 's') . ' than the market alone.'
                    : 'The market alone had ' . -$diff . ' more hit' . ($diff === -1 ? '' : 's') . ' than the AI.');
            // Only races where one side hit and the other did not can tell them apart
            echo $diff !== 0 && $diff ** 2 < 4 * ($mk['aiOnly'] + $mk['mktOnly']) ? ' A difference this small can easily be chance.' : ''; ?></p>

        <h3 class="insights-sub">Where the AI went its own way</h3>
        <ul class="insights-improve">
            <li><b>Different top 2 picks</b> in <?= $mk['differ'] ?> of <?= $mk['races'] ?> races: the AI had <?= $mk['aiOnly'] ?> hit<?= $mk['aiOnly'] === 1 ? '' : 's' ?> the market missed, and missed <?= $mk['mktOnly'] ?> the market had.
                In the rest both picked the same two runners.</li>
            <?php foreach (['up' => ['Moved up', 'more'], 'down' => ['Moved down', 'less']] as $side => [$label, $good]): ?>
                <?php if ($m = $mk[$side]['runners'] ? $mk[$side] : null): ?>
                    <li><b><?= $label ?> from the market chance:</b> <?= $m['runners'] ?> runners, <?= $pct(100 * $m['won'] / $m['runners'], 1) ?> won; the market expected <?= $pct(100 * $m['expected'] / $m['runners'], 1) ?>.
                        <span class="muted-cell">Good adjustments win <?= $good ?> often than expected.</span></li>
                <?php endif; ?>
            <?php endforeach; ?>
            <?php if ($mk['bets']['value']['bets']): ?>
                <li><b>Value bets:</b> <?= $mk['bets']['value']['bets'] ?>, return <?= $return($mk['bets']['value']) ?>.</li>
            <?php endif; ?>
        </ul>
        <?php endif; ?>
    </section>

    <?php /* ---------- Measured patterns and timing (PatternStats) ---------- */
    $typeName = static fn (string $t) => $t === '' ? 'All types' : $disc($t);
    $proven   = array_filter($patterns['patterns'], static fn ($p) => $p['verdict'] === 'proven'); ?>
    <section class="an-card" id="patterns">
        <h2 class="an-h">Do the pre-jump figures point to the winner?</h2>
        <p class="an-sub">Each advantage and risk known before the jump, counted over <?= $patterns['races'] ?> races: how often those runners won, and how often their odds said they would.
            The odds already know most of it, so only a clear gap is worth using.
            <b>Proven</b> = at least <?= PatternStats::MIN_RUNNERS ?> runners, a gap too big for luck, and the same in the earlier and the later races. Only proven patterns are given to the AI.</p>
        <?php if ($patterns['unmeasured']): ?>
            <form method="post" action="<?= site_url('analysis/patterns') ?>" data-no-ajax class="an-sub">
                <?= csrf_field() ?>
                <?= $patterns['unmeasured'] ?> past race<?= $patterns['unmeasured'] === 1 ? ' is' : 's are' ?> not counted yet. The feed only keeps races for about two weeks.
                <button class="btn-ghost">Measure past races</button> <span class="muted-cell">No AI cost.</span>
            </form>
        <?php endif; ?>
        <?php if (! $patterns['patterns']): ?>
            <p class="muted-cell">No measured race in this view yet.</p>
        <?php else: ?>
            <p><b><?= $proven ? count($proven) . ' proven pattern' . (count($proven) === 1 ? '' : 's') . '.' : 'No pattern is proven yet, so the AI is given none.' ?></b></p>
            <div class="table-wrap"><table class="table an-group an-stack">
                <thead><tr><th>Known before the jump</th><th>Type</th><th class="num">Runners</th><th class="num">Won</th><th class="num">Odds said</th>
                    <th class="num" title="Won minus what the odds expected, in percentage points">Gap</th><th>Verdict</th></tr></thead>
                <tbody>
                <?php foreach (array_filter($patterns['patterns'], static fn ($p) => $p['type'] === $filters['discipline'] || $p['verdict'] === 'proven') as $p): $gap = $p['rate'] - $p['expectedRate']; ?>
                    <tr>
                        <th scope="row" class="an-name"><?= esc($p['label']) ?></th>
                        <td data-label="Type"><?= esc($typeName($p['type'])) ?></td>
                        <td class="num" data-label="Runners"><?= $p['runners'] ?></td>
                        <td class="num" data-label="Won"><?= $pct($p['rate'], 1) ?></td>
                        <td class="num" data-label="Odds said"><?= $pct($p['expectedRate'], 1) ?></td>
                        <td class="num" data-label="Gap"><?= ($gap >= 0 ? '+' : '−') . number_format(abs($gap), 1) ?></td>
                        <td data-label="Verdict"><?= ['proven' => '<span class="badge badge-success">Proven</span>', 'few' => '<span class="muted-cell">Too few runners</span>'][$p['verdict']] ?? '<span class="muted-cell">Could be luck</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>

        <?php if ($patterns['timing']): ?>
            <h3 class="insights-sub">Is it better to analyse close to the jump?</h3>
            <div class="table-wrap"><table class="table an-group an-stack">
                <thead><tr><th>Analysed before the start</th><th>Type</th><th class="num">Races</th><th class="num">Hits</th><th>Hit rate</th><th class="num" title="The chance the odds gave the same two picks">Odds said</th></tr></thead>
                <tbody>
                <?php foreach ($patterns['timing'] as $t): ?>
                    <tr>
                        <th scope="row" class="an-name"><?= esc($t['label']) ?></th>
                        <td data-label="Type"><?= esc($typeName($t['type'])) ?></td>
                        <td class="num" data-label="Races"><?= $t['races'] ?></td>
                        <td class="num" data-label="Hits"><?= $t['hits'] ?></td>
                        <td data-label="Hit rate"><?= $bar($t['rate']) ?></td>
                        <td class="num" data-label="Odds said"><?= $pct($t['expectedRate'], 1) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php if ($tt = $patterns['timingTest']): ?>
                <p class="an-sub">0-5 minutes against 6-15 minutes: <?= ($tt['raw'] >= 0 ? '+' : '−') . abs($tt['raw']) ?> points in hit rate, and
                    <?= ($tt['diff'] >= 0 ? '+' : '−') . abs($tt['diff']) ?> once the difficulty of the races is taken out.
                    <b><?php $better = $tt['diff'] > 0 ? 'Analysing close to the jump' : 'Analysing earlier';
                    echo $tt['clear'] ? "{$better} is better." : ($tt['hint'] ? "{$better} looks promising, but it is not proven." : 'That can easily be luck.'); ?></b></p>
            <?php endif; ?>
            <?php if (($sr = $patterns['sameRaces'])['races']): ?>
                <p class="an-sub"><b>What waiting is worth:</b> in the <?= $sr['races'] ?> races analysed 6 or more minutes before the start, the two shortest prices had the winner
                    <?= $sr['then'] ?> times (<?= $pct($rate($sr['then'], $sr['races'])) ?>) then, and <?= $sr['final'] ?> times (<?= $pct($rate($sr['final'], $sr['races'])) ?>) at the final prices.</p>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <?php /* ---------- Which call named the winner ---------- */ ?>
    <section class="an-card">
        <h2 class="an-h">Which AI call named the winner</h2>
        <p class="an-sub">For each analysis, the first call that named the winner, value and roughie included. This is separate from hit / miss, which counts only picks 1 and 2.</p>
        <div class="table-wrap"><table class="table an-caught">
            <thead><tr><th>Call</th><th class="num">Races</th><th>Share</th></tr></thead>
            <tbody>
            <?php foreach (AnalysisStats::ROLES as $role => $label): ?>
                <tr>
                    <th scope="row"><i class="an-key an-key-hit" aria-hidden="true"></i><?= esc($label) ?></th>
                    <td class="num"><?= $stats['caughtBy'][$role] ?></td>
                    <td><?= $bar($rate($stats['caughtBy'][$role], $stats['races'])) ?></td>
                </tr>
            <?php endforeach; ?>
                <tr class="an-row-miss">
                    <th scope="row"><i class="an-key an-key-miss" aria-hidden="true"></i>Not named</th>
                    <td class="num"><?= $stats['notNamed'] ?></td>
                    <td><?= $bar($rate($stats['notNamed'], $stats['races']), 'miss') ?></td>
                </tr>
            </tbody>
        </table></div>
    </section>

    <?php /* ---------- Tally: each call × finishing position ---------- */ ?>
    <section class="an-card">
        <h2 class="an-h">Where the AI's calls finished</h2>
        <p class="an-sub">How many times each call finished in each position. Shading shows the share of that call's runs.</p>
        <div class="table-wrap"><table class="table an-tally">
            <thead><tr>
                <th>Call</th>
                <?php foreach (AnalysisStats::BUCKETS as $label): ?><th class="num"><?= esc($label) ?></th><?php endforeach; ?>
                <th class="num">Runs</th><th class="num">Won</th><th class="num">Top 3</th>
            </tr></thead>
            <tbody>
            <?php foreach (AnalysisStats::ROLES as $role => $label):
                $row = $stats['tally'][$role];
                if (array_sum($row) === 0) { continue; }
                $runs = array_sum($row) - $row['scr']; ?>
                <tr>
                    <th scope="row"><?= esc($label) ?></th>
                    <?php foreach (AnalysisStats::BUCKETS as $b => $bLabel):
                        $share = $runs > 0 && $b !== 'scr' ? $row[$b] / $runs : 0; ?>
                        <td class="num an-cell" style="--s:<?= number_format($share, 3, '.', '') ?>" title="<?= esc($label) ?>: <?= $row[$b] ?> × <?= esc($bLabel) ?><?= $b !== 'scr' && $runs ? ' (' . round(100 * $share) . '% of runs)' : '' ?>"><?= $row[$b] ?: '<span class="muted-cell">0</span>' ?></td>
                    <?php endforeach; ?>
                    <td class="num"><?= $runs ?></td>
                    <td class="num"><?= $pct($rate($row['1'], $runs)) ?></td>
                    <td class="num"><?= $pct($rate($row['1'] + $row['2'] + $row['3'], $runs)) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    </section>

    <?php /* ---------- By type and by model ---------- */ ?>
    <?php foreach (['byOdds' => ['With odds, without, or merged: all races', 'Analysis'], 'byDiscipline' => ['By race type', 'Type'], 'byModel' => ['By AI model', 'Model']] as $group => [$title, $col]): ?>
    <section class="an-card">
        <h2 class="an-h"><?= $title ?></h2>
        <?php if ($group === 'byOdds'): ?>
            <p class="an-sub">Without odds the tips are the AI's own estimate from the form. With odds they start from the market.
                The merger combines the two. These rows can cover different races: <a class="link" href="#compare">Which analysis works best</a> compares them on the same ones. The market hit rate of the races without odds uses the final odds, which the AI did not see.</p>
        <?php endif; ?>
        <div class="table-wrap"><table class="table an-group an-stack">
            <thead><tr>
                <th><?= $col ?></th><th class="num">Analyses</th>
                <th class="num"><i class="an-key an-key-hit" aria-hidden="true"></i>Hits</th>
                <th class="num"><i class="an-key an-key-miss" aria-hidden="true"></i>Misses</th>
                <th class="num" title="How much of the first four places all the tips, value and roughie included, filled, in any order; the rest of the average missed">Average hit</th>
                <th class="num" title="How far all the tips, value and roughie included, missed the first four places, hits included; 100% = all missed">Average missed</th>
                <th>Hit rate</th><th class="num" title="Hit rate of the market alone: the winner was one of its two shortest-priced runners">Market hit rate</th><th class="num">Top pick won</th>
                <th class="num" title="Picks 1 and 2 ran first and second, in any order">Quinella</th>
                <th class="num" title="Picks 1, 2 and 3 ran 1st, 2nd and 3rd in that order">Trifecta</th>
                <th class="num" title="Picks 1, 2 and 3 filled the first three places in any order">Boxed trifecta</th>
                <th class="num" title="Median odds of the race winners">Winner odds</th>
            </tr></thead>
            <tbody>
            <?php foreach ($stats[$group] as $key => $g): ?>
                <tr>
                    <th scope="row" class="an-name"><?= esc(match ($group) { 'byDiscipline' => $disc((string) $key), 'byOdds' => AnalysisStats::ODDS[$key], default => (string) $key }) ?></th>
                    <td class="num" data-label="Analyses"><?= $g['races'] ?></td>
                    <td class="num" data-label="Hits"><?= $g['hits'] ?></td>
                    <td class="num" data-label="Misses"><?= $g['misses'] ?></td>
                    <td class="num" data-label="Average hit"><?= $pct(HitRule::hitPct(AnalysisStats::averageMissed($g['missed'])), 1) ?></td>
                    <td class="num" data-label="Average missed"><?= $pct(AnalysisStats::averageMissed($g['missed']), 1) ?></td>
                    <td data-label="Hit rate"><?= $bar($rate($g['hits'], $g['races'])) ?></td>
                    <td class="num" data-label="Market hit rate"><?= $pct($rate($g['mktHits'], $g['mktRaces'])) ?></td>
                    <td class="num" data-label="Top pick won"><?= $pct($rate($g['topWon'], $g['races'])) ?></td>
                    <?php foreach (['quinella' => ['Quinella', 'quinellaRaces'], 'trifecta' => ['Trifecta', 'trifectaRaces'], 'trifectaBox' => ['Boxed trifecta', 'trifectaRaces']] as $bet => [$label, $of]): ?>
                        <td class="num" data-label="<?= $label ?>"><?= $g['exotics'][$bet] ?> <small class="muted-cell"><?= $pct($rate($g['exotics'][$bet], $g['exotics'][$of])) ?></small></td>
                    <?php endforeach; ?>
                    <td class="num" data-label="Winner odds"><?= $num($g['odds'], 2) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    </section>
    <?php endforeach; ?>

    <?php /* ---------- Profiles: winners the AI caught vs missed ---------- */ ?>
    <section class="an-card" id="profiles">
        <h2 class="an-h">Winners the AI named vs missed</h2>
        <p class="an-sub">The race winner in each analysis: the ones the AI named (as a pick, value or roughie) against the ones it did not. Big differences show the kinds of winners the AI overlooks.</p>
        <div class="rc-tabs an-tabs" role="tablist" aria-label="Race type">
            <?php foreach ($profileKeys as $i => $k):
                $p = $stats['profiles'][$k]; ?>
                <button type="button" role="tab" data-profile="<?= $k ?>" aria-selected="<?= $i === 0 ? 'true' : 'false' ?>"><?= $k === 'all' ? 'All types' : esc($disc($k)) ?>
                    <span class="n"><?= ($p['hit']['n'] ?? 0) + ($p['miss']['n'] ?? 0) ?></span></button>
            <?php endforeach; ?>
        </div>

        <?php foreach ($profileKeys as $i => $k):
            $h = $stats['profiles'][$k]['hit'];
            $m = $stats['profiles'][$k]['miss'];
            $isDog = $k === 'G';
            $rows = [
                ['Winners', (string) ($h['n'] ?? 0), (string) ($m['n'] ?? 0), null],
                ['Odds (median)', $num($h['odds'] ?? null, 2), $num($m['odds'] ?? null, 2), null],
                ['Market favourite', $h['favourite'] ?? null, $m['favourite'] ?? null, 'pct'],
                ['Market rank (avg)', $num($h['rank'] ?? null), $num($m['rank'] ?? null), null],
                ['Won last start', $h['lastWon'] ?? null, $m['lastWon'] ?? null, 'pct'],
                ['Top 3 last start', $h['lastPlaced'] ?? null, $m['lastPlaced'] ?? null, 'pct'],
                ['Wins in last 5 (avg)', $num($h['wins5'] ?? null), $num($m['wins5'] ?? null), null],
                [$isDog ? 'Box 1–3' : 'Barrier 1–3', $h['barInside'] ?? null, $m['barInside'] ?? null, 'pct'],
                [$isDog ? 'Box 4–6' : 'Barrier 4–6', $h['barMiddle'] ?? null, $m['barMiddle'] ?? null, 'pct'],
                [$isDog ? 'Box 7+' : 'Barrier 7+', $h['barWide'] ?? null, $m['barWide'] ?? null, 'pct'],
                ['AI confidence: high', $h['confHigh'] ?? null, null, 'pct'],
                ['AI confidence: medium', $h['confMedium'] ?? null, null, 'pct'],
                ['AI confidence: low', $h['confLow'] ?? null, null, 'pct'],
                ['Age (avg)', $num($h['age'] ?? null), $num($m['age'] ?? null), null],
                ['Weight (avg kg)', $num($h['weight'] ?? null), $num($m['weight'] ?? null), null],
                ['Field size (avg)', $num($h['fieldSize'] ?? null), $num($m['fieldSize'] ?? null), null],
                ['Distance (avg m)', $num($h['distance'] ?? null, 0), $num($m['distance'] ?? null, 0), null],
            ];
            $names = static fn (array $list) => $list ? implode('', array_map(static fn ($x) => '<li>' . esc($x['name']) . ' <span class="muted-cell">×' . $x['count'] . '</span></li>', $list)) : '<li class="muted-cell">—</li>';
            ?>
            <div class="an-profile" data-profile-panel="<?= $k ?>" <?= $i === 0 ? '' : 'hidden' ?>>
                <div class="table-wrap"><table class="table an-compare">
                    <thead><tr>
                        <th>Winner's profile</th>
                        <th><i class="an-key an-key-hit" aria-hidden="true"></i>Named by the AI</th>
                        <th><i class="an-key an-key-miss" aria-hidden="true"></i>Not named</th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($rows as [$label, $hv, $mv, $type]): ?>
                        <tr>
                            <th scope="row"><?= esc($label) ?></th>
                            <td><?= $type === 'pct' ? $bar($hv, 'hit') : $hv ?></td>
                            <td><?= $type === 'pct' ? ($mv === null && str_starts_with($label, 'AI') ? '<span class="muted-cell">not named</span>' : $bar($mv, 'miss')) : $mv ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (! $isDog): ?>
                    <tr>
                        <th scope="row"><?= $k === 'H' ? 'Drivers' : 'Jockeys / drivers' ?> (most often)</th>
                        <td><ul class="an-names"><?= $names($h['jockeys'] ?? []) ?></ul></td>
                        <td><ul class="an-names"><?= $names($m['jockeys'] ?? []) ?></ul></td>
                    </tr>
                    <?php endif; ?>
                    <tr>
                        <th scope="row">Trainers (most often)</th>
                        <td><ul class="an-names"><?= $names($h['trainers'] ?? []) ?></ul></td>
                        <td><ul class="an-names"><?= $names($m['trainers'] ?? []) ?></ul></td>
                    </tr>
                    </tbody>
                </table></div>
            </div>
        <?php endforeach; ?>
    </section>

    <?php /* ---------- Race by race ---------- */ ?>
    <section class="an-card" id="anRaces" data-delete-url="<?= esc(site_url('analysis/delete'), 'attr') ?>">
        <h2 class="an-h">Race by race <span class="rc-count"><?= count($stats['recent']) ?> analyses</span></h2>
        <div class="an-delete-bar">
            <span id="anSelCount" class="muted-cell">Tick races to delete them.</span>
            <button type="button" class="btn-danger an-delete-btn" id="anDeleteSel" disabled>Delete selected</button>
        </div>
        <div class="table-wrap"><table class="table an-races an-stack">
            <thead><tr>
                <th class="an-sel"><input type="checkbox" id="anSelAll" aria-label="Select all races shown" title="Select all races shown"></th>
                <th>Result</th><th>Date</th><th>Race</th><th>Type</th><th>Winner</th><th>Named as</th><th>Top pick finished</th><th>Model</th><th><span class="sr-only">Delete</span></th>
            </tr></thead>
            <tbody>
            <?php foreach ($stats['recent'] as $r): ?>
                <?php $label = \App\Libraries\ChatService::raceLabel(['race_date' => $r['date'], 'meeting' => $r['meeting'], 'race_title' => $r['race'], 'variant' => $r['variant']]); ?>
                <tr data-race-row="<?= esc($r['id'], 'attr') ?>">
                    <td class="an-sel"><input type="checkbox" class="an-sel-box" value="<?= esc($r['id'], 'attr') ?>" aria-label="Select <?= esc($label, 'attr') ?>"></td>
                    <td class="an-c-result"><span class="badge an-b-<?= $r['hit'] ? 'hit' : 'miss' ?>" title="<?= esc(HitRule::describe($r['score']) . '. ' . HitRule::describeMissed($r['missed']), 'attr') ?>"><?= esc(HitRule::label($r['hit'], $r['missed'])) ?></span>
                        <small class="muted-cell"><?= esc(HitRule::short($r['score'])) ?></small>
                        <?php foreach (HitRule::bets($r['exotics']) as $bet): ?><small class="badge an-b-hit"><?= esc($bet) ?></small> <?php endforeach; ?></td>
                    <td class="muted-cell an-c-date"><?= esc(date('j M', strtotime($r['date']))) ?></td>
                    <td class="an-race"><?= esc($r['meeting'] ? $r['meeting'] . ' · ' : '') ?><?= esc($r['race']) ?>
                        <?php if ($r['noOdds']): ?><span class="badge rc-b-noodds" title="Analysed without odds: the tips are the AI's own estimate">No odds</span><?php endif; ?>
                        <?php if ($r['variant'] === 'merger'): ?><span class="badge rc-b-merger" title="Merger of the analyses with and without odds">Merger</span><?php endif; ?>
                        <button type="button" class="an-ask" data-chat-race="<?= esc($r['id'], 'attr') ?>"
                            data-chat-label="<?= esc($label, 'attr') ?>"
                            title="Ask the chat about this race">Ask</button></td>
                    <td data-label="Type"><span class="rc-type rc-type-<?= esc($r['discipline']) ?>"><?= esc($disc($r['discipline'])) ?></span></td>
                    <td data-label="Winner">#<?= esc($r['winner']['number']) ?> <?= esc($r['winner']['name']) ?><?= $r['winner']['odds'] !== null ? ' <span class="muted-cell">' . $num($r['winner']['odds'], 2) . '</span>' : '' ?></td>
                    <td data-label="Named as"><?= $r['caughtBy'] ? esc(AnalysisStats::ROLES[$r['caughtBy']]) : '<span class="muted-cell">Not named</span>' ?></td>
                    <td data-label="Top pick finished"><?= $r['top'] ? '#' . esc($r['top']['number']) . ' ' . esc($r['top']['name']) . ' <span class="muted-cell">· ' . esc(AnalysisStats::BUCKETS[$r['topPos']] ?? '—') . '</span>' : '—' ?></td>
                    <td class="muted-cell an-model" data-label="Model"><?= esc($r['model']) ?></td>
                    <td class="an-c-del"><button type="button" class="an-del" data-delete-race="<?= esc($r['id'], 'attr') ?>" data-label="<?= esc($label, 'attr') ?>"
                            title="Delete this race's saved analysis permanently" aria-label="Delete <?= esc($label, 'attr') ?>">🗑</button></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    </section>
    <?php endif; ?>
</section>

<script src="<?= asset_url('public/js/analysis.js') ?>"></script>
<?= $this->endSection() ?>
