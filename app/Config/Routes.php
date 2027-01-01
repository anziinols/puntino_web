<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

// Primary keys are ULIDs: 26 chars of Crockford base32
$routes->addPlaceholder('ulid', '[0-9A-HJKMNP-TV-Z]{26}');

$routes->get('/', 'Home::index');
$routes->post('login', 'Auth::login');
$routes->post('logout', 'Auth::logout');

// Signed-in users
$routes->group('', ['filter' => 'auth'], static function ($routes) {
    $routes->get('dashboard', 'Tickets::index');
    $routes->get('form-guide', 'Tickets::form');
    $routes->get('analysis', 'Tickets::analysis');
    $routes->get('racing/feed', 'RacingFeed::index');
    $routes->get('tickets/race', 'Tickets::race');
    $routes->get('tickets/saved', 'Tickets::saved');
    $routes->post('tickets/settle', 'Tickets::settle');
    $routes->post('tickets/alerts', 'TicketAlerts::save');
    $routes->post('tickets/alerts/test', 'TicketAlerts::test');
    $routes->post('tickets/alerts/delete', 'TicketAlerts::delete');
    // Addresses from before: bookmarks and notifications sent earlier still lead somewhere
    $routes->addRedirect('tickets', 'dashboard');
    $routes->addRedirect('tickets/results', 'analysis');
    $routes->post('chat', 'Chat::ask');
    $routes->get('chat/race', 'Chat::race');
    $routes->get('chat/answer', 'Chat::answer');
    $routes->get('profile', 'Profile::index');
    $routes->put('profile', 'Profile::update');
    $routes->put('profile/password', 'Profile::password');
});

// Admins only
$routes->group('admin', ['filter' => ['auth', 'admin'], 'namespace' => 'App\Controllers\Admin'], static function ($routes) {
    $routes->resource('users', ['controller' => 'Users', 'only' => ['index', 'new', 'create', 'edit', 'update', 'delete'], 'placeholder' => '(:ulid)']);

    // System: database migrations and backups
    $routes->get('migrations', 'Migrations::index');
    $routes->get('migrations/view/(:segment)', 'Migrations::show/$1');
    $routes->get('migrations/backups/(:segment)', 'Migrations::download/$1');
    $routes->post('migrations/backups/delete', 'Migrations::deleteBackups');
    $routes->post('migrations/migrate', 'Migrations::migrate');
    $routes->post('migrations/migrate-single', 'Migrations::migrateSingle');
    $routes->post('migrations/rollback', 'Migrations::rollback');
    $routes->post('migrations/rollback-single', 'Migrations::rollbackSingle');
    $routes->post('migrations/refresh', 'Migrations::refresh');
    $routes->post('migrations/backup', 'Migrations::backup');
    $routes->post('migrations/import', 'Migrations::import');

    // System: AI (OpenRouter)
    $routes->get('ai', 'Ai::index');
    $routes->post('ai/key', 'Ai::saveKey');
    $routes->post('ai/key/check', 'Ai::checkKey');
    $routes->post('ai/key/delete', 'Ai::forgetKey');
    $routes->post('ai/models', 'Ai::loadModels');
    $routes->post('ai/assignments', 'Ai::saveAssignments');
    $routes->post('ai/test', 'Ai::test');
    $routes->get('ai/features/(:segment)', 'Ai::feature/$1');
    $routes->post('ai/features/(:segment)', 'Ai::saveFeature/$1');
    $routes->post('ai/features/(:segment)/files', 'Ai::uploadContext/$1');
    $routes->post('ai/features/(:segment)/files/delete', 'Ai::deleteContext/$1');

    // System: self-update from Git
    $routes->get('updates', 'Updates::index');
    $routes->post('updates/check', 'Updates::check');
    $routes->post('updates/apply', 'Updates::apply');
    $routes->post('updates/credential', 'Updates::saveCredential');
    $routes->post('updates/credential/delete', 'Updates::forgetCredential');
    $routes->post('updates/branch', 'Updates::saveBranch');
    $routes->post('updates/branches', 'Updates::loadBranches');
});
