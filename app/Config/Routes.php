<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->get('/', 'Home::index');
$routes->post('login', 'Auth::login');
$routes->post('logout', 'Auth::logout');

// Signed-in users
$routes->group('', ['filter' => 'auth'], static function ($routes) {
    $routes->get('dashboard', 'Dashboard::index');
    $routes->get('form-guide', 'FormGuide::index');
    $routes->get('racing/feed', 'RacingFeed::index');
    $routes->get('racing/formguide-pdf', 'RacingFeed::formguidePdf');
    $routes->get('profile', 'Profile::index');
    $routes->put('profile', 'Profile::update');
    $routes->put('profile/password', 'Profile::password');
});

// Admins only
$routes->group('admin', ['filter' => ['auth', 'admin'], 'namespace' => 'App\Controllers\Admin'], static function ($routes) {
    $routes->resource('users', ['controller' => 'Users', 'only' => ['index', 'new', 'create', 'edit', 'update', 'delete'], 'placeholder' => '(:num)']);
});
