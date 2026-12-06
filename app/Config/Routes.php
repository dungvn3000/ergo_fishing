<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->get('/', 'Pond::index');
$routes->get('rules', 'Pond::rules');
$routes->get('about', 'Pond::about');
$routes->get('stats', 'Pond::stats');
$routes->get('robots.txt', 'Pond::robots');
$routes->get('sitemap.xml', 'Pond::sitemap');
// no CSRF: the API has no login or session to protect (a salt only lets the server claim for its player), and a token
// in a 2-hour cookie made a page left open longer fail every salt post (403): no auto-claim
$routes->group('api', static function ($routes) {
    $routes->get('state', 'Pond::state', ['filter' => 'throttle:api']);
    $routes->get('casts', 'Pond::casts', ['filter' => 'throttle:api']);
    $routes->get('box/(:segment)', 'Pond::box/$1', ['filter' => 'throttle:api']);
    $routes->post('salt', 'Pond::salt', ['filter' => 'throttle:api']);
});
