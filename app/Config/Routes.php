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
    $routes->get('dashboard', 'Dashboard::index');
    $routes->get('form-guide', 'FormGuide::index');
    $routes->get('racing/feed', 'RacingFeed::index');
    $routes->get('tickets', 'Tickets::index');
    $routes->get('tickets/race', 'Tickets::race');
    $routes->get('tickets/results', 'Tickets::results');
    $routes->post('tickets/settle', 'Tickets::settle');
    $routes->post('racing/ai-analysis', 'RaceAnalysis::create');
    $routes->get('racing/ai-analysis/saved', 'RaceAnalysis::show');
    $routes->get('racing/ai-analysis/saved-ids', 'RaceAnalysis::savedIds');
    $routes->post('racing/ai-analysis/save', 'RaceAnalysis::save');
    $routes->post('racing/ai-analysis/review', 'RaceAnalysis::review');
    $routes->get('analysis', 'Analysis::index');
    $routes->post('analysis/settle', 'Analysis::settle');
    $routes->post('analysis/delete', 'Analysis::delete');
    $routes->post('analysis/patterns', 'Analysis::patterns');
    $routes->get('winner-profiles', 'WinnerProfiles::index');
    $routes->get('checklist', 'Checklist::index');
    $routes->post('checklist/score', 'Checklist::score');
    $routes->get('saved-races', 'SavedRaces::index');
    $routes->post('saved-races/delete', 'SavedRaces::delete');
    $routes->post('chat', 'Chat::ask');
    $routes->get('chat/races', 'Chat::races');
    $routes->get('notifications', 'Notifications::index');
    $routes->post('notifications/check', 'Notifications::check');
    $routes->post('notifications/read', 'Notifications::read');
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

    // Racing: guidelines learnt from post-race reviews
    $routes->get('guidelines', 'Guidelines::index');
    $routes->post('guidelines', 'Guidelines::save');
    $routes->post('guidelines/generate', 'Guidelines::generate');
    $routes->post('guidelines/analyse', 'Guidelines::analyse');
    $routes->post('guidelines/analyse/batch', 'Guidelines::analyseBatch');
    $routes->post('guidelines/analyse/finish', 'Guidelines::analyseFinish');
    $routes->post('guidelines/context', 'Guidelines::saveContext');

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
    $routes->post('ai/checklist/draft', 'Ai::draftChecklist');
    $routes->post('ai/checklist', 'Ai::saveChecklist');

    // System: self-update from Git
    $routes->get('updates', 'Updates::index');
    $routes->post('updates/check', 'Updates::check');
    $routes->post('updates/apply', 'Updates::apply');
    $routes->post('updates/credential', 'Updates::saveCredential');
    $routes->post('updates/credential/delete', 'Updates::forgetCredential');
    $routes->post('updates/branch', 'Updates::saveBranch');
    $routes->post('updates/branches', 'Updates::loadBranches');
});
