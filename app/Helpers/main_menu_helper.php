<?php

/**
 * Main Menu Helper
 * Top navigation for signed-in users. Items with 'roles' are shown only to those roles.
 */

function getMainMenu(): array
{
    return [
        ['label' => 'Dashboard', 'url' => 'dashboard'],
        ['label' => 'Form guide', 'url' => 'form-guide'],
        ['label' => 'Users',     'url' => 'admin/users', 'roles' => ['admin']],
    ];
}

function renderMainMenu(): string
{
    $role    = session()->get('role');
    $current = trim(uri_string(), '/');
    $html    = '<nav class="mainnav">';

    foreach (getMainMenu() as $item) {
        if (isset($item['roles']) && ! in_array($role, $item['roles'], true)) {
            continue;
        }

        $active = ($current === $item['url'] || str_starts_with($current, $item['url'] . '/')) ? ' class="active"' : '';
        $html  .= '<a href="' . esc(site_url($item['url'])) . '"' . $active . '>' . esc($item['label']) . '</a>';
    }

    return $html . '</nav>';
}
