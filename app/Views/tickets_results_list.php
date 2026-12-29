<?php

use App\Libraries\TicketStats;

/**
 * The Results tab of the Tickets page: the saved races one by one, with their results (Tickets::saved(), put in the page by
 * public/js/tickets.js, which also turns the pages).
 *
 * @var ?int $bar the bar chosen for a strong ticket; null = none, nothing is called strong
 * @var array $filters @var int $total @var array $rows @var int $page @var int $pages
 */

$strong = $filters['races'] === 'strong';
$bets   = []; // heading => the ticket under it; its size is in the heading only when all sizes are side by side
foreach (array_diff(TicketStats::shown($filters), ['top3']) as $key) {
    ['bet' => $bet, 'name' => $name] = TicketStats::TICKETS[$key];
    $bets[$filters[$bet] === 'all' ? $name : ucfirst($bet)] = $key;
}
?>
<?php if ($total === 0): ?>
    <div class="an-empty">
        <p><strong>No saved races here yet.</strong></p>
        <p>Each race's tickets and bankers are saved two minutes before its start, and their result is added here once it has run.</p>
        <?php if ($strong || $filters['discipline'] . $filters['from'] . $filters['to'] !== ''): ?>
            <p class="muted-cell">Races that do not match the choices above are left out.</p>
        <?php endif; ?>
    </div>
<?php else: ?>
    <h2 class="an-h">Race by race <span class="rc-count"><?= number_format($total) ?> race<?= $total === 1 ? '' : 's' ?></span></h2>
    <p class="an-sub"><span class="tk-mark is-hit" aria-hidden="true">✓</span> hit, <span class="tk-mark is-miss" aria-hidden="true">✕</span> missed.
        A green number <b class="tk-num is-placed">4</b> finished where the bet needed it, a faded one did not.
        For a trifecta all three places must be ticked, and for the first 3 all three runners.
        A roughie is ticked when it finished in the first three; roughies are on trial and not counted as hits.</p>
    <div class="tk-list">
        <?php foreach ($rows as $r): ?>
            <?= view('tickets_results_card', ['r' => $r, 'bets' => $bets, 'strong' => $strong, 'bar' => $bar, 'first3' => $filters['first3']]) ?>
        <?php endforeach; ?>
    </div>

    <?php if ($pages > 1): ?>
        <nav class="sr-pager" aria-label="Pages">
            <?php if ($page > 1): ?><button type="button" data-page="<?= $page - 1 ?>">← Newer</button><?php else: ?><span></span><?php endif; ?>
            <span class="muted-cell">Page <?= $page ?> of <?= $pages ?></span>
            <?php if ($page < $pages): ?><button type="button" data-page="<?= $page + 1 ?>">Older →</button><?php else: ?><span></span><?php endif; ?>
        </nav>
    <?php endif; ?>
<?php endif; ?>
