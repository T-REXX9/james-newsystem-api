<?php

declare(strict_types=1);

// Pre-push gate: every `$router->get|post|patch|delete|add(...)` route written in
// src/bootstrap.php must actually be registered when app_router() builds the router.
// A route that ends up inside another route's handler closure (bad partial stage of a
// shared bootstrap.php — case 59, 2026-12-10) still boots and passes /health, but is
// never registered, so production answers 404. This catches that.
//
// Usage: php scripts/check-routes-registered.php [path/to/api]   (default: this repo)

$root = rtrim($argv[1] ?? dirname(__DIR__), '/');
require $root . '/src/bootstrap.php';

$source = (string) file_get_contents($root . '/src/bootstrap.php');
preg_match_all(
    "/\\\$router->(get|post|patch|delete)\\(\\s*'([^']+)'/i",
    $source,
    $matches,
    PREG_SET_ORDER
);
$expected = [];
foreach ($matches as $match) {
    $expected[strtoupper($match[1]) . ' ' . $match[2]] = true;
}

$router = app_router();
$property = new ReflectionProperty($router, 'routes');
$registered = [];
foreach ((array) $property->getValue($router) as $method => $routes) {
    foreach ($routes as $route) {
        $registered[strtoupper((string) $method) . ' ' . $route['path']] = true;
    }
}

$missing = array_keys(array_diff_key($expected, $registered));
if ($missing !== []) {
    fwrite(STDERR, "BLOCKED: routes written in src/bootstrap.php are not registered by app_router()\n");
    fwrite(STDERR, "(usually a route line placed inside another route's handler):\n");
    foreach ($missing as $route) {
        fwrite(STDERR, "  - {$route}\n");
    }
    exit(1);
}

echo 'Route registration check passed (' . count($expected) . " routes).\n";
