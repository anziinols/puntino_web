<?php

/**
 * Main Menu Helper
 * Sidebar navigation for signed-in users, grouped into sections.
 * Items with 'roles' are shown only to those roles (others to every signed-in user); a section with no visible items is hidden.
 * 'icon' is the inner markup of a 24×24 stroke SVG.
 */

function getMainMenu(): array
{
    return [
        [
            'label' => 'Racing',
            'items' => [
                ['label' => 'Dashboard',  'url' => 'dashboard',  'icon' => '<rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/>'],
                ['label' => 'Form guide', 'url' => 'form-guide', 'icon' => '<path d="M6 3h9l4 4v14H6z"/><path d="M15 3v4h4"/><path d="M9 12h7M9 16h7"/>'],
                // Quinella and trifecta chances from the odds alone (ExoticChances)
                ['label' => 'Tickets',    'url' => 'tickets',    'icon' => '<path d="M3 6h18v3.5a2.5 2.5 0 0 0 0 5V18H3v-3.5a2.5 2.5 0 0 0 0-5z"/><path d="M14 6v2.5M14 10.8v2.4M14 15.5V18"/>'],
                ['label' => 'Analysis',   'url' => 'analysis',   'icon' => '<path d="M3 21h18"/><rect x="5" y="11" width="3" height="7" rx="1"/><rect x="10.5" y="6" width="3" height="12" rx="1"/><rect x="16" y="3" width="3" height="15" rx="1"/>'],
                ['label' => 'Winner profiles', 'url' => 'winner-profiles', 'icon' => '<circle cx="12" cy="8" r="4.5"/><path d="M9 12.5 7.5 21l4.5-2.5 4.5 2.5-1.5-8.5"/>'],
                ['label' => 'Guidelines', 'url' => 'admin/guidelines', 'roles' => ['admin'], 'icon' => '<path d="M12 6.5C10 5 7 4.5 3.5 5v13.5c3.5-.5 6.5 0 8.5 1.5 2-1.5 5-2 8.5-1.5V5C17 4.5 14 5 12 6.5z"/><path d="M12 6.5V20"/>'],
                // Conditional checklist experiment (ChecklistService)
                ['label' => 'Checklist', 'url' => 'checklist', 'icon' => '<rect x="4" y="3" width="16" height="18" rx="2"/><path d="m8 8 1.5 1.5L12 7M8 14l1.5 1.5L12 13M14.5 8.5H17M14.5 14.5H17"/>'],
            ],
        ],
        [
            'label' => 'System',
            'items' => [
                // Every signed-in user: their own saved analyses
                ['label' => 'Saved races', 'url' => 'saved-races', 'icon' => '<path d="M6 3h12a1 1 0 0 1 1 1v17l-7-4-7 4V4a1 1 0 0 1 1-1z"/><path d="M9 8h6M9 11.5h6"/>'],
                ['label' => 'Users',      'url' => 'admin/users',      'roles' => ['admin'], 'icon' => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.6-3.6 3.2-5.5 6.5-5.5s5.9 1.9 6.5 5.5"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M18.5 14.8c1.7.8 2.8 2.6 3 5.2"/>'],
                ['label' => 'Migrations', 'url' => 'admin/migrations', 'roles' => ['admin'], 'icon' => '<ellipse cx="12" cy="5.5" rx="7.5" ry="2.5"/><path d="M4.5 5.5v13c0 1.4 3.4 2.5 7.5 2.5s7.5-1.1 7.5-2.5v-13"/><path d="M4.5 12c0 1.4 3.4 2.5 7.5 2.5s7.5-1.1 7.5-2.5"/>'],
                ['label' => 'AI',         'url' => 'admin/ai',         'roles' => ['admin'], 'icon' => '<path d="M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9z"/><path d="M19 15l.8 2.2L22 18l-2.2.8L19 21l-.8-2.2L16 18l2.2-.8z"/>'],
                ['label' => 'Updates',    'url' => 'admin/updates',    'roles' => ['admin'], 'icon' => '<path d="M20 12a8 8 0 1 1-2.3-5.7"/><path d="M20 4v5h-5"/><path d="M12 8v5l3 2"/>'],
            ],
        ],
    ];
}

function renderMainMenu(): string
{
    $role    = session()->get('role');
    $current = trim(uri_string(), '/');
    $html    = '<nav class="sidenav" aria-label="Main">';

    foreach (getMainMenu() as $section) {
        $links = '';

        foreach ($section['items'] as $item) {
            if (isset($item['roles']) && ! in_array($role, $item['roles'], true)) {
                continue;
            }

            $isActive = $current === $item['url'] || str_starts_with($current, $item['url'] . '/');
            $links   .= '<a href="' . esc(site_url($item['url'])) . '"' . ($isActive ? ' class="active" aria-current="page"' : '') . '>'
                . '<svg viewBox="0 0 24 24" aria-hidden="true">' . $item['icon'] . '</svg>'
                . '<span>' . esc($item['label']) . '</span></a>';
        }

        if ($links !== '') {
            $html .= '<p class="sidenav-label">' . esc($section['label']) . '</p>' . $links;
        }
    }

    return $html . '</nav>';
}
