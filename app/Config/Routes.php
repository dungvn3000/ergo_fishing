<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->get('/', 'Pond::index', ['filter' => 'csrf']);
$routes->get('rules', 'Pond::rules');
$routes->get('about', 'Pond::about');
$routes->get('stats', 'Pond::stats');
$routes->get('robots.txt', 'Pond::robots');
$routes->get('sitemap.xml', 'Pond::sitemap');
$routes->group('api', static function ($routes) {
    $routes->get('state', 'Pond::state', ['filter' => ['csrf', 'throttle:api']]);
    $routes->get('casts', 'Pond::casts', ['filter' => ['csrf', 'throttle:api']]);
    $routes->get('box/(:segment)', 'Pond::box/$1', ['filter' => ['csrf', 'throttle:api']]);
    $routes->post('salt', 'Pond::salt', ['filter' => ['csrf', 'throttle:api']]);
});
