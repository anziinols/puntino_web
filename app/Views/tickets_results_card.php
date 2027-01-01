<?php

use App\Libraries\ExoticChances;
use App\Libraries\TicketStats;

/**
 * One saved race under the Results tab, its tickets drawn as in the form guide (public/js/race_tickets.js), with every pick set
 * against the result; and, once a race is closed, the tickets in its form guide.
 *
 * @var array $r      a row of RaceTicketModel::saved()
 * @var array $bets   heading => ticket (TicketStats::TICKETS): the chosen quinella and trifecta, or every size of them
 * @var bool  $strong only strong bets and a strong first 3 are counted
 * @var ?int  $bar    the chance a ticket needs to be strong (ExoticChances::BARS); null = no bar chosen, nothing is called strong
 * @var int   $first3 the chance the first 3 need for that (ExoticChances::TOP3_BARS)
 * @var bool  $inForm in the form guide, which has the race, its result and its runners itself
 */

$result  = json_decode((string) $r['result'], true);
$saved   = json_decode($r['tickets'], true);
$growTo  = $bar ?? ExoticChances::BAR;
$score   = TicketStats::score($r, $growTo, $first3); // null = no result yet, or not counted
$runners = TicketStats::runners($r); // likeliest first: every banker is among the first three
$bankers = count($saved['bankers']);
$all3    = TicketStats::race($r)['top3'];
$strong3 = $bar !== null && TicketStats::reaches($all3, $first3);
$fit     = $saved['fit']['mark'] ?? null; // null = saved before fits were
$places  = array_column($runners, 'place', 'number');
$utc     = static fn (string $time) => '<time data-utc="' . gmdate('Y-m-d\TH:i:s\Z', strtotime($time)) . '">' . date('H:i', strtotime($time)) . ' UTC</time>'; // the scripts put it in the browser's own time

// What counts in the totals of the page, and how much of it hit
$counted = [];
foreach ($score === null ? [] : [...array_values($bets), 'top3'] as $key) {
    if (! $strong || $score[$key]['strong']) {
        $counted[] = $score[$key]['hit'];
    }
}
$hits    = count(array_filter($counted));
$outcome = $score === null || $counted === [] ? '' : ($hits === count($counted) ? 'hit' : ($hits === 0 ? 'miss' : 'part'));

// Display helpers (formatting only). Chances are rounded down, as in public/js/race_tickets.js
$pct     = static fn (float $chance) => floor(100 * $chance + 1e-9) . '%';
$count   = static fn (int $n, string $what) => $n . ' ' . $what . ($n === 1 ? '' : 's');
$ordinal = static fn (int $n) => $n . (in_array($n % 100, [11, 12, 13], true) ? 'th' : (['th', 'st', 'nd', 'rd'][$n % 10] ?? 'th'));
$mark    = static fn (?bool $hit) => $hit === null ? '' : '<span class="tk-mark ' . ($hit ? 'is-hit' : 'is-miss') . '"><span aria-hidden="true">' . ($hit ? '✓' : '✕') . '</span><span class="sr-only">' . ($hit ? 'Hit' : 'Miss') . '</span></span>';
$badge   = static fn (?bool $hit) => $hit === null ? '' : '<span class="badge ' . ($hit ? 'badge-success' : 'badge-error') . '">' . ($hit ? '✓ Hit' : '✕ Miss') . '</span>';
$marked  = static fn (string $mark, array $names) => '<span class="badge ' . ['good' => 'badge-success', 'normal' => 'badge-user', 'poor' => 'badge-error'][$mark] . '">' . $names[$mark]['name'] . '</span>';
$nums    = static fn (array $numbers, array $placed) => implode('', array_map(static fn ($n) => '<b class="tk-num' . (in_array($n, $placed) ? ' is-placed' : '') . '">' . esc($n) . '</b>', $numbers));
$settled = $score !== null;

// A runner with its chance, set against the result, and what speaks for and against it: one of our own 3, a roughie, or one outside our five
$weighed = static function (array $x, string $label, string $without) use ($places, $settled, $nums, $pct, $mark, $ordinal): string {
    $place = $places[$x['number']] ?? null;
    $in    = $settled ? ($place ?? 99) <= 3 : null;
    $why   = implode(' ', array_filter([$x['for'] ? 'For: ' . implode(', ', $x['for']) . '.' : '', $x['against'] ? 'Against: ' . implode(', ', $x['against']) . '.' : '']));

    return '<li>' . $nums([$x['number']], $in ? [$x['number']] : []) . '<span class="tk-pct" title="' . $pct($x['said']) . ' ' . $without . '">' . $pct($x['chance']) . '</span>' . $mark($in)
        . ($in === null ? '' : '<span class="tk-place">' . ($place === null ? 'Unplaced' : $ordinal($place)) . '</span>') . " {$label} "
        . ($why === '' ? '' : '<span class="tk-why">' . esc($why) . '</span>') . '</li>';
};
?>
<article class="tk-race<?= $inForm ? ' fg-tickets' : '' ?><?= $score === null ? '' : ' is-settled' ?><?= $outcome === '' ? '' : " is-{$outcome}" ?>">
    <header class="tk-head">
        <?php if ($inForm): ?>
            <h2>Tickets</h2>
        <?php else: ?>
            <span class="countdown tk-time"><?= $utc($r['race_start']) ?></span>
            <a class="tk-name" href="<?= esc(site_url('form-guide') . '?' . http_build_query(['date' => $r['race_date'], 'category' => $r['discipline'], 'race' => $r['race_id']]), 'attr') ?>" title="Open the form guide"><?= esc("{$r['meeting']} {$r['race_title']}") ?></a>
            <span class="tk-info"><?= date('j M Y', strtotime($r['race_date'])) ?> · <span class="rc-type rc-type-<?= esc($r['discipline'], 'attr') ?>"><?= esc(TicketStats::DISCIPLINES[$r['discipline']] ?? '') ?></span> · <?= $count((int) $r['field'], 'runner') ?></span>
        <?php endif; ?>
        <span class="tk-state">
            <?php if ($outcome !== ''): ?><span class="badge <?= ['hit' => 'badge-success', 'part' => 'badge-user', 'miss' => 'badge-error'][$outcome] ?>"><?= $hits ?> of <?= count($counted) ?> hit</span>
            <?php else: ?><span class="badge rc-b-closed"><?= $result ? 'Not counted' : (['abandoned' => 'Abandoned', 'unavailable' => 'No result'][$r['status']] ?? 'Waiting…') ?></span><?php endif; ?>
            <?php if ($inForm): ?><span class="tk-info">saved with the odds of <?= $utc($r['odds_at']) ?></span><?php endif; ?>
        </span>
    </header>

    <div class="tk-body">
        <?php if ($result && ! $inForm): ?>
            <p class="tk-result"><span class="an-label">Result</span>
                <?php foreach (array_filter($result['places'], static fn ($p) => $p <= 3) as $number => $place): ?><span class="tk-finish"><?= $ordinal($place) ?> <b class="tk-num is-placed"><?= esc($number) ?></b></span><?php endforeach; ?></p>
        <?php endif; ?>
        <?php if ($result && $score === null): ?>
            <p class="tk-info">Scratched after the tickets were saved: <?= esc(implode(', ', $result['scratched'])) ?>. Bets on it are refunded, so this race is not counted.</p>
        <?php endif; ?>

        <div class="tk-bets">
            <section class="tk-bet tk-first3">
                <h3 class="an-label">First 3
                    <?php if ($strong3): ?><span class="badge badge-pending">Strong</span><?php endif; ?>
                    <?php if ($bankers): ?><span class="badge badge-pending">Banker<?= $bankers > 1 ? 's' : '' ?></span><?php endif; ?>
                    <?= $badge($score['top3']['hit'] ?? null) ?></h3>
                <ul class="tk-lines<?= $strong3 ? ' is-gold' : '' ?>">
                    <?php foreach (array_slice($runners, 0, 3) as $x): ?>
                        <li<?= $x['banker'] ? ' class="is-gold"' : '' ?>><?= $nums([$x['number']], $x['hit'] ? [$x['number']] : []) ?><span class="tk-pct"><?= $pct($x['first3']) ?></span><?= $mark($x['hit']) ?>
                            <?php if ($x['hit'] !== null): ?><span class="tk-place"><?= $x['place'] === null ? 'Unplaced' : $ordinal($x['place']) ?></span><?php endif; ?></li>
                    <?php endforeach; ?>
                </ul>
                <p class="tk-sum"><b><?= $pct($all3) ?></b> for all 3<?= $fit === null ? '' : ' ' . $marked($fit, TicketStats::FITS) ?><?php if ($strong && ! $strong3): ?><br>Not strong, so not counted<?php endif; ?></p>
            </section>

            <?php foreach ($bets as $name => $key): $ticket = TicketStats::ticket($saved, $key, $growTo); $s = $score[$key] ?? null; $isStrong = $bar !== null && TicketStats::strong($saved, $key, $bar); ?>
                <section class="tk-bet<?= $key[0] === 't' ? ' tk-trifecta' : '' ?>">
                    <h3 class="an-label"><?= $name ?>
                        <?php if ($isStrong): ?><span class="badge badge-pending">Strong</span><?php endif; ?>
                        <?= $badge($s['hit'] ?? null) ?></h3>
                    <ul class="tk-lines<?= $isStrong ? ' is-gold' : '' ?><?= $key[0] === 'q' && $ticket['bets'] > 3 ? ' is-pairs' : '' ?>">
                        <?php foreach (TicketStats::lines($r, $key, $growTo) as $line): ?>
                            <?php if ($line['label'] !== ''): ?><li><span class="tk-place"><?= $line['label'] ?></span><?= $mark($line['hit']) ?><span class="tk-set"><?= $nums($line['runners'], $line['placed']) ?></span></li>
                            <?php else: ?><li><?= $nums($line['runners'], $line['placed']) ?><span class="tk-pct"><?= $pct($line['chance']) ?></span><?= $mark($line['hit']) ?></li><?php endif; ?>
                        <?php endforeach; ?>
                    </ul>
                    <p class="tk-sum"><b><?= $pct($ticket['chance']) ?></b> with <?= $count($ticket['bets'], 'bet') ?><?= ! empty($s['hit']) && $s['back'] !== null ? ', paid&nbsp;$' . number_format($s['back'], 2) : '' ?><?php if ($strong && ! $isStrong): ?><br>Not strong, so not counted<?php endif; ?></p>
                </section>
            <?php endforeach; ?>

            <?php if (isset($saved['own'])): /* UK greyhounds */
                ['runners' => $ours, 'out' => $out, 'chance' => $all] = $saved['own'];
                $picks = ! empty($saved['own']['picks']); // the first 3 above are these, else those of the odds alone
                $green = $settled ? array_keys(array_filter($places, static fn ($p) => $p !== null && $p <= 3)) : [];
                $new   = array_column(array_filter($ours, static fn ($x) => $x['new']), 'number'); ?>
                <section class="tk-bet tk-own">
                    <h3 class="an-label"><?= $picks ? 'Why these 3 <span class="badge badge-user">Odds + our own formula</span>' : 'Our own 3 <span class="badge badge-user">On trial</span>' ?> <?= $picks ? '' : $badge($settled ? array_diff(array_column($ours, 'number'), $green) === [] : null) ?></h3>
                    <ul class="tk-lines"><?php foreach ($ours as $x): ?><?= $weighed($x, $x['new'] ? '<span class="badge badge-pending">New</span>' : '', 'by the odds alone') ?><?php endforeach; ?></ul>
                    <?php $theirs = implode(' and ', array_map(static fn ($x) => $nums([$x['number']], $green) . ($x['against'] ? ' (' . esc(implode(', ', $x['against'])) . ')' : ''), $out)); ?>
                    <p class="tk-sum"><?php if ($picks): ?><?= $out === [] ? 'The odds alone give the same three' : "The odds alone have {$theirs} instead of " . $nums($new, $green) ?>
                        <?php else: ?><b><?= $pct($all) ?></b> for all 3, <?= $out === [] ? 'the same as by the odds' : 'with ' . $nums($new, $green) . " instead of {$theirs}" ?><?php endif; ?></p>
                </section>
            <?php endif; ?>

            <?php if (! empty($saved['roughies'])): ?>
                <section class="tk-bet tk-roughies">
                    <h3 class="an-label">Roughies</h3>
                    <ul class="tk-lines"><?php foreach ($saved['roughies'] as $x): ?><?= $weighed($x, $marked($x['mark'], TicketStats::SIGNS), 'without these signs') ?><?php endforeach; ?></ul>
                </section>
            <?php endif; ?>

            <?php if (! empty($saved['outside']['places'][0]['runners'])): /* a race of five has none */
                ['any' => $any, 'places' => $spots] = $saved['outside'];
                $went  = $score['top3']['outside'] ?? null; // who took each place from outside our five; null = no result yet, or not counted
                $named = array_merge(...array_map(static fn ($p) => array_column($p['runners'], 'number'), $spots)); ?>
                <section class="tk-bet tk-outside">
                    <h3 class="an-label">Outside our five</h3>
                    <ul class="tk-lines tk-out"><?php foreach ($spots as $i => $p): ?>
                        <li><span class="tk-place"><?= $ordinal($i + 1) ?></span><b><?= $pct($p['chance']) ?></b><span>most likely <?= implode(' or ', array_map(static fn ($x) => $nums([$x['number']], $went[$i] ?? []) . ' ' . $pct($x['chance']), $p['runners'])) ?></span>
                            <?php if ($went !== null): ?><span class="tk-went"><?= $went[$i] === [] ? 'Stayed with our five.' : 'Went to ' . $nums($went[$i], $went[$i]) . '.' ?></span><?php endif; ?></li>
                    <?php endforeach; ?></ul>
                    <p class="tk-sum"><b><?= $pct($any) ?></b> that at least one of the first three is none of our five: our first 3 and the roughies</p>
                    <?php if (! empty($saved['outside']['runners'])): /* saved since 2 January 2027 */ ?>
                        <ul class="tk-lines"><?php foreach ($saved['outside']['runners'] as $x): ?><?= in_array($x['number'], $named, true) ? $weighed($x, $marked($x['mark'], TicketStats::SIGNS), 'without these signs') : '' ?><?php endforeach; ?></ul>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
        </div>
    </div>

    <?php if (! $inForm): ?>
    <details class="tk-runners"><summary>Runners and chances</summary>
        <table class="table"><thead><tr><th class="num">#</th><th class="num">Odds</th><th class="num">To win</th><th class="num">First 3</th><th class="num">Finished</th></tr></thead>
            <tbody><?php foreach ($runners as $x): ?><tr><td class="num"><?= esc($x['number']) ?></td><td class="num">$<?= number_format($x['odds'], 2) ?></td><td class="num"><?= number_format(100 * $x['chance'], 1) ?>%</td><td class="num"><?= $pct($x['first3']) ?></td><td class="num"><?= $x['place'] === null ? '—' : $ordinal($x['place']) ?></td></tr><?php endforeach; ?></tbody></table></details>
    <?php endif; ?>
</article>
