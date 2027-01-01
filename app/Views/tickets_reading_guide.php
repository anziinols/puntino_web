<?php

use App\Libraries\ExoticChances;
use App\Libraries\TicketStats;

/** How to read the tickets of a race, and how often they hit in past races: folded in at the end of the form guide. */

// Hits in past races; no rate for a ticket that hardly ever gets that far
$past = static fn (array $p) => ($p[1] < TicketStats::MIN_RACES ? 'Too rare' : round(100 * $p[0] / $p[1]) . '%') . ' <small class="muted-cell">' . number_format($p[0]) . ' of ' . number_format($p[1]) . '</small>';
?>
<details class="rc-raw">
    <summary>How to read the tickets</summary>
    <p class="an-rule">The tickets are worked out from the win odds, for UK greyhounds from the odds and our own formula together. No AI is used for them.
        A ticket is <strong>strong</strong> when its own chance reaches the bar you choose under Ticket choices. One that <strong>grows with the race</strong> is the smallest that gets there: <?= implode(' or ', ExoticChances::PAIRS) ?> pairs for the quinella, up to <?= implode(', ', array_slice(ExoticChances::TRIFECTA_BETS, 0, -1)) ?> or <?= max(ExoticChances::TRIFECTA_BETS) ?> bets for the trifecta. If none does, you see the biggest.
        A higher bar means fewer races and more hits (table below). With <strong>All races</strong> there is no bar: tickets grow up to <?= ExoticChances::BAR ?>% and none is called strong.</p>
    <p class="an-rule">The <strong>first 3</strong> are our three likeliest runners. They are a hit when all 3 of them finish in the first three, in any order, and strong when the chance of that reaches a bar of its own.
        A <strong>banker</strong> is a runner with a chance of at least <?= round(100 * ExoticChances::BANKER) ?>% of finishing in the first three.
        Gold runner numbers mark strong bets and bankers. Use them once the race says <strong>Ready</strong>: odds from the last two minutes are as good as the final ones, earlier odds are not.
        They hit more often than the rest, but no profit is proven.</p>
    <p class="an-rule"><strong>On trial</strong>, from the race card on top of the odds: the <strong>fit</strong> says how well starts, placings, prize money, breaks, running style and draw back our first 3. Trust them more with a good fit and less with a poor one.
        The <strong>roughies</strong> are the two other runners with the best chance of finishing in the first three, by the odds and such signs together (the list of runners has the chances by the odds alone). At the same odds, trust the one with good signs more and the one with poor signs less.
        Neither changes a pick or a ticket.</p>
    <p class="an-rule"><strong>Outside our five.</strong> Our five are the first 3 and the roughies. For first, second and third place you see how likely it is that another runner takes it, and which two most likely, each with its chance of finishing exactly there.
        These chances tell well in which races it happens, but hardly which runner it will be: the two named are mostly the next two in the odds. Under them stands what the race card says for and against them.
        After the race each place says whether it happened. The <a class="link" href="<?= site_url('analysis') ?>#outside">Analysis page</a> counts it for every place, and how often runners with each sign come in, to find signs that could improve our picks.</p>
    <p class="an-rule"><strong>UK greyhounds: odds and our own formula.</strong> The odds are right about the winner, but less so about second and third place. So for those places our own formula adds how each dog ran before:
        whether it finishes better than it starts, how often it was 2nd or 3rd, how many runs it has, how steady its times are, how long ago it last ran, and how its trap does on this course.
        The first 3, the bankers, the quinella and the trifecta all go by both. <strong>Why these 3</strong> says what counted; <strong>New</strong> marks a dog that the odds alone do not have in the first 3.
        For all other races nothing we tested brings more hits than the odds, so there the odds decide.</p>
    <p class="an-rule"><strong>AI picks.</strong> Until the race is closed, the AI gives its own top 3, dangers and roughies with every answer in the chat below the runners, or when you ask for them under the tickets.
        Its <strong>dangers</strong> are other runners that could beat its top 3, its <strong>roughies</strong> runners at long odds that still have a real chance of a place. They come from its view of the race and from what was said in the chat, so they can change as you talk: the last ones count.
        They change no ticket of ours. The <a class="link" href="<?= site_url('analysis') ?>#aiPicks">Analysis page</a> sets them against our first 3 and roughies in the same races, to show which does better.</p>
</details>

<details class="rc-raw">
    <summary>How often the tickets, the first 3 and the roughies hit in past races</summary>
    <div class="table-wrap tk-past"><table class="table">
        <thead><tr><th>Hits</th><?php foreach (ExoticChances::BARS as $bar): ?><th class="num">From <?= $bar ?>%</th><?php endforeach; ?><th class="num">All races</th></tr></thead>
        <tbody>
        <?php foreach (TicketStats::TICKETS as $ticket): ?>
            <tr>
                <td><?= $ticket['name'] ?></td>
                <?php foreach ([...ExoticChances::BARS, 'all'] as $bar): ?>
                    <td class="num"><?= $past($ticket['past'][$bar]) ?></td>
                <?php endforeach; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <p class="an-sub"><?= number_format($ticket['past']['all'][1]) ?> finished races of 11 to 28 December 2026 with <?= ExoticChances::MIN_RUNNERS ?> or more runners, at their final odds.
        The best pair is counted in the races whose three pairs together were strong. In all races, tickets that grow do so up to <?= ExoticChances::BAR ?>%.</p>
    <p class="an-sub"><b>First 3</b> in the same races, all 3 of them in the first three: <?= implode(', ', array_map(static fn ($bar) => $past(TicketStats::TOP3_PAST[$bar]) . " from {$bar}%", ExoticChances::TOP3_BARS)) ?>, <?= $past(TicketStats::TOP3_PAST['all']) ?> in all races.
        About 2 races in 9 had a banker. A place bet pays only the first two when a race has 5 to 7 runners: there 76% of the bankers made that.</p>
    <p class="an-sub"><b>Fit</b> of the first 3 in the same races:
        <?= implode(', ', array_map(static fn ($f) => $past($f['past']) . ' with a ' . strtolower($f['name']) . ' (the odds said ' . round(100 * $f['past'][2]) . '%)', TicketStats::FITS)) ?>.</p>
    <?php $own = TicketStats::OWN_PAST; $hits = static fn (string $in, string $whose) => number_format(100 * $own[$in][$whose]['hits'] / $own[$in]['races'], 1) . '%'; ?>
    <p class="an-sub"><b>Odds and our own formula</b> in <?= number_format($own['all']['races']) ?> UK greyhound races of December 2025 to December 2026, all 3 of them in the first three: <?= $hits('all', 'own') ?>, the first 3 by the odds <?= $hits('all', 'odds') ?>.
        In the <?= number_format($own['changed']['races']) ?> races where the two differ: <?= $hits('changed', 'own') ?>, by the odds <?= $hits('changed', 'odds') ?>.
        With as many bets the tickets hit more often too: 3 pairs 49.8% (by the odds 49.5%), 6 pairs 71.5% (71.3%), up to 24 bets 55.4% (55.0%), up to 60 bets 73.5% (73.2%).</p>
    <p class="an-sub"><b>Roughies</b> in the same races as the tickets: one or both finished in the first three in <?= $past(TicketStats::ROUGHIES_PAST['in']) ?>. The first 3 and the roughies together held the whole first three in <?= $past(TicketStats::ROUGHIES_PAST['held']) ?>, the first 3 alone in <?= $past(TicketStats::TOP3_PAST['all']) ?>.
        Each roughie counted once: <?= implode(', ', array_map(static fn ($s) => $past($s['past']) . ' with ' . strtolower($s['name']) . ' (the odds said ' . round(100 * $s['past'][2]) . '%)', TicketStats::SIGNS)) ?>.</p>
    <p class="an-sub"><b>Third place outside our five</b> in the same races: <?= $past(TicketStats::THIRD_PAST['all']) ?>. By the chance the card gave it:
        <?= implode(', ', array_map(static fn ($chance, $p) => $past($p) . " with {$chance}", array_keys(TicketStats::THIRD_PAST['by']), TicketStats::THIRD_PAST['by'])) ?>.
        Where it happened, one of the two runners named was third in <?= $past(TicketStats::THIRD_PAST['named']) ?>.</p>
    <?php ['places' => [$first, $second], 'any' => $any] = TicketStats::OUTSIDE_PAST; ?>
    <p class="an-sub"><b>First and second place outside the five shortest prices</b> in the same races: <?= $past($first) ?> and <?= $past($second) ?>. At least one of the first three: <?= $past($any) ?>.</p>
</details>
