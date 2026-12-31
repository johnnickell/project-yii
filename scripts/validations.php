<?php

declare(strict_types=1);

use App\Adapter\Bootstrap\ConfiguredApplicationFactory;
use Fight\Common\Adapter\Validation\ValidationExporter;
use Yiisoft\Router\RouteCollection;

$mode = $argv[1] ?? '';
if (!in_array($mode, ['export', 'check'], true)) {
    fwrite(STDERR, "Usage: ./bin/exec php scripts/validations.php export|check\n");
    exit(64);
}

$root = dirname(__DIR__);
require $root.'/vendor/autoload.php';
$routes = new ConfiguredApplicationFactory($root)->createContainer()->get(RouteCollection::class);
$actions = [];
foreach ($routes->getRoutes() as $route) {
    $middlewares = $route->getData('enabledMiddlewares');
    $action = $middlewares[array_key_last($middlewares)] ?? null;
    $class = is_array($action) ? ($action[0] ?? null) : $action;
    if (is_string($class) && class_exists($class)) {
        $actions[$class] = $class;
    }
}

$directory = require $root.'/config/validations.php';
try {
    if ($mode === 'export') {
        ValidationExporter::export($actions, $directory);
    } else {
        ValidationExporter::check($actions, $directory);
    }
} catch (RuntimeException $error) {
    fwrite(STDERR, $error->getMessage()."\n");
    fwrite(STDERR, "Run ./bin/exec php scripts/validations.php export after updating the rules.\n");
    exit(1);
}
