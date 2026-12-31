<?php

use App\Libraries\TicketPatterns;
use App\Libraries\TicketStats;

/**
 * The patterns on the analysis page (tickets_analysis_index.php): in which races each ticket hits most and least, what decides
 * it, at which tracks, and how the races finish. Past races first, the saved ones beside them.
 *
 * @var array    $patterns TicketPatterns::build()
 * @var array    $filters
 * @var callable $cell     a total as a bar with its numbers
 * @var callable $rate     a total's hit rate, in percent
 * @var callable $said     the rate its chances promised
 * @var callable $pct
 */

$races = $patterns['races'];
$names = array_map(static fn ($t) => $t['name'], TicketStats::TICKETS) + ['top3' => 'First 3'];
$few   = TicketStats::MIN_RACES;

// Display helpers (formatting only)
$hits  = static fn (array $t) => $t['races'] === 0 ? '—' : number_format($t['hits']) . '&nbsp;of&nbsp;' . number_format($t['races']);
$past  = static fn (array $t) => $cell($t['races'] === 0 ? null : $t);
$yours = static fn (array $t) => $t['races'] < $few ? '<span class="pt-few">' . $hits($t) . '</span>' // a rate only when it says something
    : '<b>' . $pct($rate($t)) . '</b><small class="muted-cell tk-of">' . $hits($t) . ', said&nbsp;' . $pct($said($t)) . '</small>';
$heat  = static fn (float $value, float $top) => 'pt-heat-' . min(6, (int) floor(7 * $value / max($top, .001))); // how gold: by the highest value beside it
// How far from usual a hit rate is: by its odds, not in points, so that it means the same for a ticket that hits often and one that seldom does
$far   = static function (float $rate, float $usual): string {
    $odds = static fn (float $pct) => log(($pct + .5) / (100.5 - $pct));
    $gap  = $odds(round($rate)) - $odds(round($usual)); // as they are printed: the same number has the same colour
    $step = count(array_filter([.2, .5, .85, 1.2], static fn ($from) => abs($gap) >= $from));

    return $step === 0 ? 'pt-same' : ($gap > 0 ? 'pt-more-' : 'pt-less-') . $step;
};
$and   = static fn (array $words) => implode(' and ', array_filter([implode(', ', array_slice($words, 0, -1)), end($words)]));
$facts = static fn (array $facts) => $and(array_map(static fn ($f) => 'the ' . lcfirst($f['name']), $facts));
$share = static fn (int $n, int $of) => $of === 0 ? 0.0 : 100 * $n / $of;
$nth   = static fn (int $n) => $n . ([1 => 'st', 'nd', 'rd'][$n] ?? 'th');

// The kinds of race, or the tracks, where a ticket hits most or least
$table = static function (string $title, array $found, bool $most, bool $tracks) use ($past, $yours): void { ?>
    <div class="table-wrap"><table class="table an-group pt-list <?= $most ? 'is-most' : 'is-least' ?>">
        <thead><tr><th><?= $title ?></th><th>Past races</th><th>Yours</th></tr></thead>
        <tbody>
        <?php if ($found['list'] === []): ?>
            <tr><td colspan="3" class="muted-cell">None stands out.</td></tr>
        <?php endif; ?>
        <?php foreach ($found['list'] as $x): [$one, $two] = $x['label']; ?>
            <tr>
                <th scope="row"><?= esc($one) ?><?php if ($tracks): ?><small><?= esc($two) ?></small>
                    <?php else: ?><br><span class="pt-and">+</span> <?= esc($two) ?><small>about <?= max(1, round(TicketPatterns::aDay($x['past']))) ?> a day</small><?php endif; ?></th>
                <td><?= $past($x['past']) ?></td>
                <td><?= $yours($x['saved']) ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (count($found['list']) > 1): ?>
            <tr class="pt-any"><th scope="row">Any of these</th><td><?= $past($found['any']['past']) ?></td><td><?= $yours($found['any']['saved']) ?></td></tr>
        <?php endif; ?>
        </tbody>
    </table></div>
<?php };
?>
<section class="an-card pt-card" id="patterns">
    <h2 class="an-h">Patterns <span class="rc-count"><?= number_format($races['past']) ?> past races, <?= number_format($races['saved']) ?> of yours</span></h2>
    <p class="an-sub">What the races had in common when a ticket hit, and when it did not. A few hundred races are too few to tell a pattern from luck, so past races of 11 to 28 December 2026 stand beside yours.
        <?php if ($filters['from'] . $filters['to'] !== ''): ?>The dates chosen above are for your races only.<?php endif; ?>
        1st choice = our likeliest runner, the one with the shortest price, and so on. For UK greyhounds our own formula has a say in who the first 3 are.</p>

    <div class="rc-tabs pt-tabs" role="tablist" aria-label="Ticket">
        <?php foreach (array_keys($patterns['tickets']) as $i => $key): ?>
            <button type="button" role="tab" id="pt-tab-<?= $key ?>" aria-controls="pt-<?= $key ?>" data-ticket="<?= $key ?>" aria-selected="<?= $i === 0 ? 'true' : 'false' ?>"><?= $names[$key] ?></button>
        <?php endforeach; ?>
    </div>

    <?php foreach (array_keys($patterns['tickets']) as $i => $key): $t = $patterns['tickets'][$key]; $all = $t['all']; ?>
        <div role="tabpanel" id="pt-<?= $key ?>" aria-labelledby="pt-tab-<?= $key ?>" data-ticket="<?= $key ?>"<?= $i === 0 ? '' : ' hidden' ?>>
            <?php if ($t['facts'] === []): ?>
                <p class="pt-none">Too few past races to look for patterns: only <?= $all['past']['races'] ?> with this ticket and these choices. Choose a lower bar, all races or all types above.</p>
            <?php else: ?>

            <h3 class="pt-h">Kinds of race</h3>
            <p class="an-sub">In all races it hit <strong><?= $pct($rate($all['past'])) ?></strong> of the time<?php if ($all['saved']['races']): ?>, in yours <strong><?= $pct($rate($all['saved'])) ?></strong><?php endif; ?>.
                Here are the kinds of race, by two facts known before the start, where it hits most and least. White line: what the odds said. With fewer than <?= $few ?> of your races only the count is shown.</p>
            <div class="pt-pair">
                <?php $table('Hit most', $t['most'], true, false); ?>
                <?php $table('Hit least', $t['least'], false, false); ?>
            </div>

            <?php
            $usual  = $rate($all['past']);
            $weak   = array_filter($t['facts'], static fn ($f) => $f['decides'] < .08 * $usual);
            $strong = array_slice(array_diff_key($t['facts'], $weak), 0, 3);
            ?>
            <h3 class="pt-h">What makes the difference</h3>
            <p class="an-sub"><?php if ($strong): ?>Most of all <strong><?= esc($facts($strong)) ?></strong>.<?php endif; ?>
                <?php if ($weak): ?><?= esc(ucfirst($facts($weak))) ?> hardly matter<?= count($weak) > 1 ? '' : 's' ?>.<?php endif; ?>
                <span class="pt-key"><i class="pt-more-4"></i> hits more than usual <i class="pt-same"></i> about the same <i class="pt-less-4"></i> less.</span> Big: past races. Small: yours.</p>
            <dl class="pt-map">
                <?php foreach ($t['facts'] as $fact): ?>
                    <dt><?= esc($fact['name']) ?></dt>
                    <dd><ul style="--row: <?= [2 => 2, 4 => 4, 7 => 4, 8 => 4, 10 => 4][count($fact['groups'])] ?? 3 ?>">
                        <?php foreach ($fact['groups'] as $g): $r = $g['past']['races'] ? $rate($g['past']) : 0; ?>
                            <li class="<?= $g['past']['races'] ? $far($r, $usual) : 'pt-same' ?>" title="Past races: <?= $hits($g['past']) ?><?= $g['past']['races'] ? ', said ' . $pct($said($g['past'])) : '' ?>. Yours: <?= $hits($g['saved']) ?><?= $g['saved']['races'] ? ', said ' . $pct($said($g['saved'])) : '' ?>">
                                <span<?= $fact['fact'] === 'hour' ? ' data-utc-hour="' . 4 * $g['group'] . '"' : '' ?>><?= esc(ucfirst($g['label'])) ?></span>
                                <b><?= $g['past']['races'] ? $pct($r) : '—' ?></b>
                                <small><?= $hits($g['saved']) ?></small>
                            </li>
                        <?php endforeach; ?>
                    </ul></dd>
                <?php endforeach; ?>
            </dl>

            <h3 class="pt-h">Tracks</h3>
            <p class="an-sub">Ranked by what their odds promise as much as by the hits: at one track there are few races, and the hits alone would be mostly luck.</p>
            <div class="pt-pair">
                <?php $table('Best chances', $t['tracksMost'], true, true); ?>
                <?php $table('Weakest chances', $t['tracksLeast'], false, true); ?>
            </div>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</section>

<?php
['past' => $was, 'saved' => $mine] = $patterns['finish'];
if ($was['races'] > 0):
    $of      = static fn (int $n, int $all) => $all === 0 ? '—' : ($all < $few ? "{$n}&nbsp;of&nbsp;{$all}" : $pct($share($n, $all))); // of your races
    $missing = array_sum($was['instead']); // past races with one of the first 3 missing

    // Shares of the races: title, what it says, the rows (label, past races, yours), and how many races they are shares of
    $winning = static function (string $title, string $about, string $bet) use ($was, $mine, $pct, $share): array {
        $most = array_slice($was[$bet], 0, 6);

        return [$title, $about . ' These ' . count($most) . ' make up ' . $pct($share(array_sum($most), $was['races'])) . ' of the races.',
            array_map(static fn ($won, $n) => [str_replace('-', ' + ', $won), $n, $mine[$bet][$won] ?? 0], array_keys($most), $most), $was['races'], $mine['races']];
    };
    $shares = [
        [
            ['How many of our first 3 come in', 'In the first three, in any order. All 3 is a hit of the first 3.',
                array_map(static fn ($n, $label) => [$label, $was['ours'][$n], $mine['ours'][$n]], [3, 2, 1, 0], ['All 3', '2 of them', '1 of them', 'None']), $was['races'], $mine['races']],
            ['Who comes in when one is missing', 'The one missing is our 3rd choice ' . $pct($share($was['failed'][3], $missing)) . ' of the time, the 2nd ' . $pct($share($was['failed'][2], $missing)) . ' and the 1st ' . $pct($share($was['failed'][1], $missing)) . '.',
                array_map(static fn ($c, $label) => [$label, $was['instead'][$c], $mine['instead'][$c]], [4, 5, 6], ['4th choice', '5th choice', '6th or later']), $missing, array_sum($mine['instead'])],
        ],
        [$winning('The winning quinella', 'The first two by our choices: 1 + 2 is our 1st and 2nd choice, either way round.', 'quinellas')],
        [$winning('The winning trifecta', 'The first three by our choices, in any order.', 'trifectas')],
    ];
?>
<section class="an-card pt-card">
    <h2 class="an-h">How the races finish</h2>
    <p class="an-sub">In <strong><?= $pct($share($was['ours'][2], $was['races'])) ?></strong> of past races exactly one of our first 3 stays out of the first three. Then the 4th or 5th choice takes its place <strong><?= $pct($share($was['instead'][4] + $was['instead'][5], $missing)) ?></strong> of the time.</p>
    <div class="pt-pair">
        <div>
            <h3 class="pt-h">Where our choices finish</h3>
            <p class="an-sub">How often each one won, ran second or third, and made the first three. Big: past races. Small: yours.</p>
            <div class="table-wrap"><table class="table pt-places">
                <thead><tr><th>Choice</th><th>Won</th><th>2nd</th><th>3rd</th><th>First three</th></tr></thead>
                <tbody>
                <?php foreach ($was['places'] as $c => $p): ?>
                    <tr>
                        <th scope="row"><?= $c === 6 ? '6th or later' : $nth($c) ?></th>
                        <?php foreach ([1, 2, 3, 'in'] as $place): $v = $share($p[$place], $was['races']); ?>
                            <td class="<?= $heat($v, $place === 'in' ? 75 : 40) ?>"><b><?= $pct($v) ?></b><small><?= $of($mine['places'][$c][$place], $mine['races']) ?></small></td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        </div>
        <?php foreach ($shares as $column): ?>
            <div>
                <?php foreach ($column as [$title, $about, $rows, $ofPast, $ofMine]): $widest = max([1, ...array_column($rows, 1)]); ?>
                    <h3 class="pt-h"><?= $title ?></h3>
                    <p class="an-sub"><?= $about ?></p>
                    <ul class="pt-shares">
                        <li class="pt-heads"><span></span><span></span><b>Past</b><small>Yours</small></li>
                        <?php foreach ($rows as [$label, $n, $m]): ?>
                            <li><span><?= $label ?></span><i class="an-bar-track" aria-hidden="true"><i class="an-bar-fill" style="width:<?= number_format(100 * $n / $widest, 1, '.', '') ?>%"></i></i><b><?= $pct($share($n, $ofPast)) ?></b><small><?= $of($m, $ofMine) ?></small></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>
