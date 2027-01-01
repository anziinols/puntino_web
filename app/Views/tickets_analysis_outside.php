<?php

use App\Libraries\TicketStats;

/**
 * First, second and third place going to none of our five (the first 3 and the roughies), and how the runners outside our first 3 did
 * by the signs on their race card, on the analysis page (tickets_analysis_index.php).
 *
 * @var array    $outside  TicketStats::build()['outside']
 * @var int      $races    the races counted here
 * @var bool     $strong   only strong races are counted
 * @var array    $verdicts verdict => [class of its badge, its words]
 * @var callable $cell     a total as a bar with its numbers
 * @var callable $pct
 * @var callable $count
 */

// Display helpers (formatting only)
$share = static fn (int $n, int $of) => $of === 0 ? '<span class="muted-cell">—</span>' : $pct(100 * $n / $of) . ' <small class="muted-cell tk-of">' . number_format($n) . '&nbsp;of&nbsp;' . number_format($of) . '</small>';
$past  = static fn (array $p) => $pct(100 * $p[0] / $p[1]);
$rows  = array_map(static fn ($name, $t, $p) => [$name, $t, $p], ['1st place', '2nd place', '3rd place'], $outside['places'], TicketStats::OUTSIDE_PAST['places']);

// A sign works when the runners it speaks for come in more often than their odds said, and those it speaks against less often
$sides = [
    'for'     => ['Speaks for a runner', ['better' => ['badge-success', 'More than said'], 'worse' => ['badge-error', 'Less than said']]],
    'against' => ['Speaks against it', ['better' => ['badge-error', 'More than said'], 'worse' => ['badge-success', 'Less than said']]],
];
?>
<section class="an-card" id="outside">
    <h2 class="an-h">Outside our five <span class="rc-count"><?= $count($races, 'race') ?></span></h2>
    <p class="an-sub">Our five are our first 3 and the two roughies. Here is who took first, second and third place, and how often it was a runner that we had nowhere.
        Gold bar: how often it was. White line: how often the chances said it would be. One we named: how many of those were one of the two the card called most likely.<?php if ($strong): ?> Now only strong races count: choose “All races” above to count them all.<?php endif; ?></p>
    <?php if ($races === 0): ?>
        <p class="muted-cell">No race with roughies has a result here yet.</p>
    <?php else: ?>
        <div class="table-wrap"><table class="table an-group an-stack">
            <thead><tr><th></th><th>Outside our five</th><th>Verdict</th><th>One we named</th><th>A roughie</th><th>Our first 3</th><th>Past test</th></tr></thead>
            <tbody>
            <?php foreach ([...$rows, ['At least one of the three', $outside['any'], TicketStats::OUTSIDE_PAST['any']]] as [$name, $t, $was]): [$cls, $verdict] = ['better' => ['badge-error', 'More than said'], 'worse' => ['badge-success', 'Less than said']][$key = TicketStats::verdict($t)] ?? $verdicts[$key]; ?>
                <tr>
                    <th scope="row" class="an-name"><?= $name ?></th>
                    <td data-label="Outside our five"><?= $cell($t) ?></td>
                    <td data-label="Verdict"><span class="badge <?= $cls ?>"><?= $verdict ?></span></td>
                    <?php if (isset($t['named'])): ?>
                        <td data-label="One we named"><?= $share($t['named'], $t['hits']) ?></td>
                        <td data-label="A roughie"><?= $share($t['roughie'], $t['races']) ?></td>
                        <td data-label="Our first 3"><?= $share($t['races'] - $t['hits'] - $t['roughie'], $t['races']) ?></td>
                    <?php else: ?>
                        <td class="tk-none" colspan="3"></td>
                    <?php endif; ?>
                    <td class="muted-cell" data-label="Past test"><?= $past($was) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <p class="an-sub tk-change">Past test: <?= number_format(TicketStats::OUTSIDE_PAST['any'][1]) ?> races of 11 to 28 December 2026, all types, there how often it was none of the five shortest prices. Choose a Type above to see one kind of race alone: it happens much less with greyhounds, whose fields are small.</p>

        <h3 class="an-label tk-own-h">Which signs bring a runner in</h3>
        <p class="an-sub">Every runner outside our first 3, by what its race card said for and against it: how often it finished in the first three, and how often its odds said it would.
            A sign is worth something when the runners it speaks for come in <strong>more</strong> often than said, or those it speaks against <strong>less</strong> often. That is green.
            All of them together came in <strong><?= $pct(100 * $outside['runners']['hits'] / $outside['runners']['races']) ?></strong> of the time, said <?= $pct(100 * $outside['runners']['expected'] / $outside['runners']['races']) ?> (<?= $count($outside['runners']['races'], 'runner') ?>).
            Races saved before 2 January 2027 have the signs of their roughies only.</p>
        <div class="pt-pair">
            <?php foreach ($sides as $side => [$title, $words]): ?>
                <div class="table-wrap"><table class="table an-group tk-split">
                    <thead><tr><th><?= $title ?></th><th>Came in</th><th>Verdict</th></tr></thead>
                    <tbody>
                    <?php if ($outside[$side] === []): ?><tr><td colspan="3" class="muted-cell">None yet.</td></tr><?php endif; ?>
                    <?php foreach ($outside[$side] as $sign => $t): [$cls, $verdict] = $words[$key = TicketStats::verdict($t)] ?? $verdicts[$key]; ?>
                        <tr>
                            <th scope="row"><?= esc(ucfirst($sign)) ?></th>
                            <td><?= $cell($t) ?></td>
                            <td><span class="badge <?= $cls ?>"><?= $verdict ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            <?php endforeach; ?>
        </div>
        <p class="an-sub tk-change">The sign furthest on its own side comes first. With this many signs some look good by luck alone, so wait for a green verdict and then see whether it holds in the races after it. A green sign does not change our picks by itself.</p>
    <?php endif; ?>
</section>
