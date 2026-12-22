<?php
/**
 * One "run on the reviews" form of the Guidelines page: which reviews to read, and the button.
 * The page's script fills in the start time and sends it as UTC.
 *
 * @var string $action, $button, $busy, $title
 * @var bool   $ready   reviews and a model are there
 * @var string $default start time offered first (UTC ISO), or ''
 * @var int    $max     most reviews read
 */
?>
<form action="<?= site_url($action) ?>" method="post" class="insights-run"
      onsubmit="this.querySelector('button').disabled = true; this.querySelector('button').textContent = '<?= esc($busy, 'js') ?>';">
    <?= csrf_field() ?>
    <input type="hidden" name="from_utc" value="">
    <div class="insights-run-fields">
        <label class="block-label">Reviews written from <small class="muted-cell">(your local time)</small>
            <input type="datetime-local" class="sys-input" data-insights-from data-default-utc="<?= esc($default, 'attr') ?>">
        </label>
        <span class="insights-run-to">to now</span>
        <label class="insights-run-check"><input type="checkbox" name="market_only" value="1" checked>
            Only analyses made with the market baseline</label>
    </div>
    <p class="note">
        The start time is filled in with when the market baseline began<?= $default !== '' ? '' : ' (no such analyses yet)' ?>.
        Clear it to read reviews from any time. The newest <?= (int) $max ?> matching reviews are read.
    </p>
    <button type="submit" class="btn-gold btn-inline" <?= $ready ? '' : 'disabled' ?> title="<?= esc($title, 'attr') ?>"><?= esc($button) ?></button>
</form>
