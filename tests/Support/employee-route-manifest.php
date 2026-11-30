<?php

use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || getenv('GITHUB_ACTIONS') !== 'true'
    || getenv('EMPLOYEE_PREFLIGHT_ISOLATED_JOB') !== '1') {
    throw new RuntimeException('Route manifest requires isolated Employees CI.');
}

$mode = $argv[1] ?? '';
if (! in_array($mode, ['before', 'after'], true)
    || $app->routesAreCached() !== ($mode === 'after')) {
    throw new RuntimeException('Unexpected route-cache state.');
}

$router = $app->make('router');
$manifest = [];
foreach ($router->getRoutes() as $route) {
    $methods = $route->methods();
    sort($methods, SORT_STRING);
    $key = implode('|', $methods).' '.$route->getDomain().' '.$route->uri();
    if (isset($manifest[$key])) {
        throw new RuntimeException('Duplicate route signature.');
    }
    $name = $route->getName();
    // Laravel assigns a generated name when compiling otherwise unnamed routes.
    if ($name === null || $name === '' || str_starts_with($name, 'generated::')) {
        $name = null;
    }
    $where = $route->wheres;
    ksort($where, SORT_STRING);
    $action = $route->getActionName();
    // RouteListCommand uses reflection to display a closure source location
    // before caching, but a generated name after serialization. The actual
    // route action type is Closure in both cases.
    $manifest[$key] = [
        'name' => $name,
        'action' => $action,
        'constraints' => $where,
        'middleware' => array_values($router->gatherRouteMiddleware($route)),
    ];
}
ksort($manifest, SORT_STRING);
echo json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
