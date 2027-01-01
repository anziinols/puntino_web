<?php

use App\Libraries\TicketStats;

/**
 * The AI's own top 3 beside our first 3 in the same races, on the analysis page (tickets_analysis_index.php).
 *
 * @var array    $ai     TicketStats::againstAi()
 * @var bool     $strong only strong races are counted
 * @var callable $count
 */

$all      = $ai['all'];
$verdicts = [
    'few'    => ['rc-b-closed', 'Too few yet'],
    'same'   => ['badge-user', 'No clear difference'],
    'better' => ['badge-success', 'The AI does better'],
    'worse'  => ['badge-error', 'Our first 3 do better'],
];
[$cls, $verdict] = $verdicts[TicketStats::aiVerdict($ai)];

// Display helpers (formatting only)
$whose  = ['ai' => 'AI picks', 'ours' => 'Our first 3'];
$share  = static fn (array $t, string $who, string $what) => $t['races'] === 0 ? '—' : round(100 * $t[$who][$what] / $t['races']) . '% <small class="muted-cell">' . number_format($t[$who][$what]) . ' of ' . number_format($t['races']) . '</small>';
$placed = static fn (array $t, string $who) => $t['races'] === 0 ? '—' : number_format($t[$who]['placed'] / $t['races'], 2);
$others = static fn (array $t) => $t['given'] === 0 ? '—' : round(100 * $t['in'] / $t['given']) . '% <small class="muted-cell">' . number_format($t['in']) . ' of ' . number_format($t['given']) . '</small>';
$nums   = static fn (array $three, array $places) => implode('', array_map(static fn ($n) => '<b class="tk-num' . (isset($places[$n]) ? ' is-placed' : '') . '">' . esc($n) . '</b>', $three));
$before = static fn (int $minutes) => $minutes < 1 ? 'at the start' : ($minutes < 120 ? "{$minutes} min before" : round($minutes / 60) . ' hours before');
?>
<section class="an-card" id="aiPicks">
    <h2 class="an-h">AI picks against our first 3 <span class="rc-count"><?= $count($all['races'], 'race') ?></span></h2>
    <p class="an-sub">In the chat of the form guide the AI gives its own top 3, dangers and roughies until the race is closed. Here its last picks are set beside our first 3, in the same races, so that easy or hard races count for both alike.
        Ours are from the odds of the last two minutes, the AI's from whenever it was asked: asked early, it knew older odds.<?php if ($strong): ?> Now only strong races count: choose “All races” above to count them all.<?php endif; ?></p>

    <?php if ($all['races'] === 0): ?>
        <p class="muted-cell">No race with AI picks has a result here yet. Open a race from the dashboard and choose “Ask the AI for its picks”.<?= $ai['waiting'] ? ' ' . $count($ai['waiting'], 'race') . ' waiting for a result.' : '' ?></p>
    <?php else: ?>
        <div class="table-wrap"><table class="table an-group an-stack">
            <thead><tr><th></th><?php foreach ($whose as $label): ?><th><?= $label ?></th><?php endforeach; ?></tr></thead>
            <tbody>
            <?php foreach ([['All 3 came in', $all, 'hits'], ['All 3 came in, where the two differ', $ai['changed'], 'hits'], ['Winning quinella among the 3', $all, 'quinella'], ['Winner among the 3', $all, 'winner'], ['The first pick won', $all, 'first']] as [$name, $t, $what]): ?>
                <tr>
                    <th scope="row" class="an-name"><?= $name ?></th>
                    <?php foreach ($whose as $who => $label): ?><td data-label="<?= $label ?>"><?= $share($t, $who, $what) ?></td><?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
                <tr>
                    <th scope="row" class="an-name">Of the 3, came in</th>
                    <?php foreach ($whose as $who => $label): ?><td data-label="<?= $label ?>"><?= $placed($all, $who) ?></td><?php endforeach; ?>
                </tr>
                <?php foreach (['dangers' => 'Dangers that came in', 'roughies' => 'Roughies that came in'] as $what => $name): if ($ai[$what]['ai']['given'] === 0) { continue; } ?>
                    <tr>
                        <th scope="row" class="an-name"><?= $name ?></th>
                        <?php foreach ($whose as $who => $label): ?><td data-label="<?= $label ?>"><?= $others($ai[$what][$who]) ?></td><?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php if ($ai['dangers']['ai']['given'] + $ai['roughies']['ai']['given'] > 0): ?>
            <p class="an-sub tk-change">Dangers and roughies are counted one by one, each that finished in the first three, in the races where the AI named any. Its roughies are runners at long odds, ours the two likeliest after our first 3 at any price, so ours should come in more often. We name no dangers.</p>
        <?php endif; ?>
        <p class="an-sub tk-change"><span class="badge <?= $cls ?>"><?= $verdict ?></span>
            Judged by how many of each three came in, from <?= TicketStats::MIN_RACES ?> races on, and only when the gap is too big for luck. The two had the same three in <?= number_format($all['races'] - $ai['changed']['races']) ?> of <?= $count($all['races'], 'race') ?>: only the others can tell them apart.
            <?= $ai['waiting'] ? $count($ai['waiting'], 'race') . ' waiting for a result.' : '' ?>
            <?= $ai['left'] ? $count($ai['left'], 'race') . ' not counted: abandoned, or a runner was scratched.' : '' ?></p>

        <h3 class="an-label tk-own-h">By AI model</h3>
        <p class="an-sub">Each model beside our first 3 in the races it gave picks for. An admin chooses the model under System → AI.</p>
        <div class="table-wrap"><table class="table an-group an-stack">
            <thead><tr><th>Model</th><th class="num">Races</th><th>All 3 came in</th><th>Ours</th><th class="num">Of the 3, came in</th><th class="num">Ours</th></tr></thead>
            <tbody>
            <?php foreach ($ai['models'] as $model => $t): ?>
                <tr>
                    <th scope="row" class="an-name"><?= esc($model) ?></th>
                    <td class="num" data-label="Races"><?= number_format($t['races']) ?></td>
                    <td data-label="All 3 came in"><?= $share($t, 'ai', 'hits') ?></td>
                    <td data-label="Ours"><?= $share($t, 'ours', 'hits') ?></td>
                    <td class="num" data-label="Of the 3"><?= $placed($t, 'ai') ?></td>
                    <td class="num" data-label="Ours, of the 3"><?= $placed($t, 'ours') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>

        <details class="ai-races">
            <summary>Race by race<?= count($ai['races']) > 50 ? ', the last 50' : '' ?></summary>
            <div class="table-wrap"><table class="table an-group an-stack">
                <thead><tr><th>Race</th><th>AI picks</th><th>Our first 3</th><th>Result</th><th>AI asked</th></tr></thead>
                <tbody>
                <?php foreach (array_slice($ai['races'], 0, 50) as $x): $r = $x['row']; ?>
                    <tr>
                        <th scope="row" class="an-name"><a class="link" href="<?= esc(site_url('form-guide') . '?' . http_build_query(['date' => $r['race_date'], 'category' => $r['discipline'], 'race' => $r['race_id']]), 'attr') ?>"><?= esc("{$r['meeting']} {$r['race_title']}") ?></a>
                            <small class="muted-cell tk-of"><?= date('j M Y', strtotime($r['race_date'])) ?></small></th>
                        <?php foreach ($whose as $who => $label): ?><td data-label="<?= $label ?>"><span class="ai-three"><?= $nums($x[$who], $x['places']) ?></span> <small class="muted-cell"><?= $x['placed'][$who] ?> of 3</small></td><?php endforeach; ?>
                        <td data-label="Result"><span class="ai-three"><?= $nums(array_keys($x['places']), $x['places']) ?></span></td>
                        <td class="muted-cell" data-label="AI asked"><?= $before($x['before']) ?><small class="tk-of"><?= esc($x['model']) ?></small></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        </details>
    <?php endif; ?>
</section>
