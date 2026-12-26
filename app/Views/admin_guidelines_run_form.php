<?php
/**
 * One "run on the reviews" form of the Guidelines page: which reviews to read, and the button.
 * The page's script fills in the start time and sends it as UTC.
 *
 * @var string $action, $button, $busy, $title
 * @var bool   $ready   reviews and a model are there
 * @var string $default start time offered first (UTC ISO), or ''
 * @var int    $max     most reviews read, 0 = all of them, step by step (public/js/guidelines.js)
 */
?>
<form action="<?= site_url($action) ?>" method="post" class="insights-run"
      <?php if (! $max): ?>data-no-ajax data-analyse-all<?php else: ?>onsubmit="this.querySelector('button').disabled = true; this.querySelector('button').textContent = '<?= esc($busy, 'js') ?>';"<?php endif; ?>>
    <?= csrf_field() ?>
    <input type="hidden" name="from_utc" value="">
    <div class="insights-run-fields">
        <label class="block-label">Reviews written from <small class="muted-cell">(your local time)</small>
            <input type="datetime-local" class="sys-input" data-insights-from data-default-utc="<?= esc($default, 'attr') ?>">
        </label>
        <span class="insights-run-to">to now</span>
        <label class="insights-run-check"><input type="checkbox" name="market_only" value="1"<?= $max ? ' checked' : '' // reading all of them: nothing left out unless asked ?>>
            Only analyses made with the market baseline</label>
    </div>
    <p class="note">
        The start time is filled in with when the market baseline began<?= $default !== '' ? '' : ' (no such analyses yet)' ?>.
        Clear it to read reviews from any time.
        <?= $max ? 'The newest ' . (int) $max . ' matching reviews are read.' : 'Every matching review is read, in parts of ' . (int) config('Ai')->reviewAnalysisBatch . ', each one AI call. Keep this page open until it is done.' ?>
    </p>
    <button type="submit" class="btn-gold btn-inline" <?= $ready ? '' : 'disabled' ?> title="<?= esc($title, 'attr') ?>"><?= esc($button) ?></button>
    <?php if (! $max): ?>
        <div class="insights-progress" data-progress role="status" hidden>
            <progress max="1" value="0" aria-label="Reviews read"></progress>
            <p class="note" data-progress-text></p>
        </div>
    <?php endif; ?>
</form>
