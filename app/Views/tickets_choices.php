<?php

use App\Libraries\ExoticChances;

/**
 * Which tickets the user wants to see, and from what chance they are strong. Part of the toolbar of the dashboard and of the form
 * guide; the browser remembers the choices for both (public/js/race_tickets.js). The tickets by their keys in
 * TicketStats::TICKETS; data-sizes = the sizes the script chooses from.
 */
?>
<details class="tk-choices" id="tkChoices">
    <summary>Ticket choices <span data-choices></span></summary>
    <div class="tk-choices-row">
        <div class="rc-source">
            <label for="tkQuinella">Quinella</label>
            <select id="tkQuinella">
                <option value="qgrow" data-sizes="<?= implode(',', ExoticChances::PAIRS) ?>" selected>Grows with the race</option>
                <?php foreach (ExoticChances::PAIRS as $n): ?>
                    <option value="q<?= $n ?>" data-sizes="<?= $n ?>"><?= $n ?> pairs</option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="rc-source">
            <label for="tkTrifecta">Trifecta</label>
            <select id="tkTrifecta">
                <option value="tgrow" data-sizes="<?= implode(',', ExoticChances::TRIFECTA_BETS) ?>" selected>Grows with the race</option>
                <option value="all" data-sizes="<?= implode(',', ExoticChances::TRIFECTA_BETS) ?>">All sizes</option>
                <?php foreach (ExoticChances::TRIFECTA_BETS as $n): ?>
                    <option value="t<?= $n ?>" data-sizes="<?= $n ?>">up to <?= $n ?> bets</option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="rc-source">
            <label for="tkBar">Strong from</label>
            <select id="tkBar">
                <option value="all">All races</option>
                <?php foreach (ExoticChances::BARS as $bar): ?>
                    <option value="<?= $bar ?>" <?= $bar === ExoticChances::BAR ? 'selected' : '' ?>><?= $bar ?>%</option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="rc-source" id="tkFirst3Bar">
            <label for="tkFirst3">First 3 from</label>
            <select id="tkFirst3">
                <?php foreach (ExoticChances::TOP3_BARS as $bar): ?>
                    <option value="<?= $bar ?>" <?= $bar === ExoticChances::TOP3_BAR ? 'selected' : '' ?>><?= $bar ?>%</option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>
</details>
