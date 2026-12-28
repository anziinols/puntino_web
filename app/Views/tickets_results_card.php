<?php

use App\Libraries\AnalysisStats;
use App\Libraries\TicketStats;

/**
 * One saved race on the results page, drawn like its card on the Tickets page (public/js/tickets.js, card()), with every
 * pick set against the result.
 *
 * @var array $r      a row of RaceTicketModel::saved()
 * @var array $bets   'Quinella' and 'Trifecta' => the chosen ticket of each (TicketStats::TICKETS)
 * @var bool  $strong only strong bets and bankers are counted
 * @var int   $bar    the chance a ticket needs to be strong (ExoticChances::BARS)
 * @var bool  $ai     the user has a saved AI analysis for this race
 */

$result  = json_decode((string) $r['result'], true);
$saved   = json_decode($r['tickets'], true);
$score   = TicketStats::score($r, $bar); // null = no result yet, or not counted
$runners = TicketStats::runners($r); // likeliest first: every banker is among the first three
$bankers = TicketStats::bankers($r);
$link    = site_url('form-guide') . '?' . http_build_query(['source' => 'ladbrokes', 'date' => $r['race_date'], 'category' => $r['discipline'], 'race' => $r['race_id']]);

// What counts in the totals of the page, and how much of it hit
$counted = array_column($bankers, 'hit');
foreach ($score === null ? [] : $bets as $bet => $key) {
    if (! $strong || $score[$key]['strong']) {
        $counted[] = $score[$key]['hit'];
    }
}
$hits    = count(array_filter($counted));
$outcome = $score === null || $counted === [] ? '' : ($hits === count($counted) ? 'hit' : ($hits === 0 ? 'miss' : 'part'));

// Display helpers (formatting only). Chances are rounded down, as on the Tickets page
$pct     = static fn (float $chance) => floor(100 * $chance + 1e-9) . '%';
$count   = static fn (int $n, string $what) => $n . ' ' . $what . ($n === 1 ? '' : 's');
$ordinal = static fn (int $n) => $n . (in_array($n % 100, [11, 12, 13], true) ? 'th' : (['th', 'st', 'nd', 'rd'][$n % 10] ?? 'th'));
$mark    = static fn (?bool $hit) => $hit === null ? '' : '<span class="tk-mark ' . ($hit ? 'is-hit' : 'is-miss') . '"><span aria-hidden="true">' . ($hit ? '✓' : '✕') . '</span><span class="sr-only">' . ($hit ? 'Hit' : 'Miss') . '</span></span>';
$badge   = static fn (?bool $hit) => $hit === null ? '' : '<span class="badge ' . ($hit ? 'badge-success' : 'badge-error') . '">' . ($hit ? '✓ Hit' : '✕ Miss') . '</span>';
$nums    = static fn (array $numbers, array $placed) => implode('', array_map(static fn ($n) => '<b class="tk-num' . (in_array($n, $placed) ? ' is-placed' : '') . '">' . esc($n) . '</b>', $numbers));
?>
<article class="tk-race<?= $score === null ? '' : ' is-settled' ?><?= $outcome === '' ? '' : " is-{$outcome}" ?>">
    <header class="tk-head">
        <time class="countdown tk-time" data-utc="<?= gmdate('Y-m-d\TH:i:s\Z', strtotime($r['race_start'])) ?>"><?= date('H:i', strtotime($r['race_start'])) ?> UTC</time>
        <a class="tk-name" href="<?= esc($link, 'attr') ?>" title="Open the form guide"><?= esc("{$r['meeting']} {$r['race_title']}") ?></a>
        <span class="tk-info"><?= date('j M Y', strtotime($r['race_date'])) ?> · <span class="rc-type rc-type-<?= esc($r['discipline'], 'attr') ?>"><?= esc(AnalysisStats::DISCIPLINES[$r['discipline']] ?? '') ?></span> · <?= $count((int) $r['field'], 'runner') ?>
            <?php if ($ai): ?><span class="rc-ai rc-ai-on" title="You have a saved AI analysis for this race"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9z"/></svg>AI saved</span><?php endif; ?></span>
        <span class="tk-state">
            <?php if ($outcome !== ''): ?><span class="badge <?= ['hit' => 'badge-success', 'part' => 'badge-user', 'miss' => 'badge-error'][$outcome] ?>"><?= $hits ?> of <?= count($counted) ?> hit</span>
            <?php else: ?><span class="badge rc-b-closed"><?= $result ? 'Not counted' : (['abandoned' => 'Abandoned', 'unavailable' => 'No result'][$r['status']] ?? 'Waiting…') ?></span><?php endif; ?>
        </span>
    </header>

    <div class="tk-body">
        <?php if ($result): ?>
            <p class="tk-result"><span class="an-label">Result</span>
                <?php foreach (array_filter($result['places'], static fn ($p) => $p <= 3) as $number => $place): ?><span class="tk-finish"><?= $ordinal($place) ?> <b class="tk-num is-placed"><?= esc($number) ?></b></span><?php endforeach; ?>
                <?php if ($score === null): ?><span class="tk-info">Scratched after the tickets were saved: <?= esc(implode(', ', $result['scratched'])) ?>. Bets on it are refunded, so this race is not counted.</span><?php endif; ?></p>
        <?php endif; ?>

        <div class="tk-bets">
            <section class="tk-bet">
                <h3 class="an-label">First 3
                    <?php if ($bankers): ?><span class="badge badge-pending">Banker<?= count($bankers) > 1 ? 's' : '' ?></span><?php endif; ?>
                    <?php if ($score !== null && count($bankers) > 1): $in = count(array_filter(array_column($bankers, 'hit'))); ?><span class="badge <?= $in === 0 ? 'badge-error' : ($in === count($bankers) ? 'badge-success' : 'badge-user') ?>"><?= $in ?> of <?= count($bankers) ?> hit</span>
                    <?php elseif ($bankers): ?><?= $badge($bankers[0]['hit']) ?><?php endif; ?></h3>
                <ul class="tk-lines">
                    <?php foreach (array_slice($runners, 0, 3) as $x): ?>
                        <li<?= $x['banker'] ? ' class="is-gold"' : '' ?>><?= $nums([$x['number']], $x['hit'] ? [$x['number']] : []) ?><span class="tk-pct"><?= $pct($x['first3']) ?></span><?= $mark($x['hit']) ?>
                            <?php if ($x['hit'] !== null): ?><span class="tk-place"><?= $x['place'] === null ? 'Unplaced' : $ordinal($x['place']) ?></span><?php endif; ?></li>
                    <?php endforeach; ?>
                </ul>
                <?php if ($score !== null && ! $bankers): ?><p class="tk-sum">No banker, so not counted</p><?php endif; ?>
            </section>

            <?php foreach ($bets as $name => $key): $ticket = TicketStats::ticket($saved, $key); $s = $score[$key] ?? null; $isStrong = TicketStats::strong($saved, $key, $bar); ?>
                <section class="tk-bet">
                    <h3 class="an-label"><?= $name ?>
                        <?php if ($isStrong): ?><span class="badge badge-pending">Strong</span><?php endif; ?>
                        <?= $badge($s['hit'] ?? null) ?></h3>
                    <ul class="tk-lines<?= $isStrong ? ' is-gold' : '' ?>">
                        <?php foreach (TicketStats::lines($r, $key) as $line): ?>
                            <?php if ($line['label'] !== ''): ?><li><span class="tk-place"><?= $line['label'] ?></span><?= $mark($line['hit']) ?><span class="tk-set"><?= $nums($line['runners'], $line['placed']) ?></span></li>
                            <?php else: ?><li><?= $nums($line['runners'], $line['placed']) ?><span class="tk-pct"><?= $pct($line['chance']) ?></span><?= $mark($line['hit']) ?></li><?php endif; ?>
                        <?php endforeach; ?>
                    </ul>
                    <p class="tk-sum"><b><?= $pct($ticket['chance']) ?></b> with <?= $count($ticket['bets'], 'bet') ?><?= ! empty($s['hit']) && $s['back'] !== null ? ', paid&nbsp;$' . number_format($s['back'], 2) : '' ?><?php if ($strong && ! $isStrong): ?><br>Not strong, so not counted<?php endif; ?></p>
                </section>
            <?php endforeach; ?>
        </div>
    </div>

    <details class="tk-runners"><summary>Runners and chances</summary>
        <table class="table"><thead><tr><th class="num">#</th><th class="num">Odds</th><th class="num">To win</th><th class="num">First 3</th><th class="num">Finished</th></tr></thead>
            <tbody><?php foreach ($runners as $x): ?><tr><td class="num"><?= esc($x['number']) ?></td><td class="num">$<?= number_format($x['odds'], 2) ?></td><td class="num"><?= number_format(100 * $x['chance'], 1) ?>%</td><td class="num"><?= $pct($x['first3']) ?></td><td class="num"><?= $x['place'] === null ? '—' : $ordinal($x['place']) ?></td></tr><?php endforeach; ?></tbody></table></details>
</article>
