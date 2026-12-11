<?php

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

use App\Adapter\Bootstrap\ConfiguredApplicationFactory;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use Nyholm\Psr7\Uri;

require dirname(__DIR__).'/vendor/autoload.php';

$root = dirname(__DIR__);
$application = (new ConfiguredApplicationFactory($root))->createApplication();
$scheme = ($_SERVER['HTTPS'] ?? null) === 'on' ? 'https' : 'http';
$uri = new Uri($scheme.'://'.($_SERVER['HTTP_HOST'] ?? 'localhost').($_SERVER['REQUEST_URI'] ?? '/'));
$request = new ServerRequest(
    $_SERVER['REQUEST_METHOD'] ?? 'GET',
    $uri,
    getallheaders() ?: [],
    Stream::create(fopen('php://input', 'rb')),
    '1.1',
    ['REMOTE_ADDR' => $_SERVER['REMOTE_ADDR'] ?? null]
);
$response = $application->handle($request);

http_response_code($response->getStatusCode());
foreach ($response->getHeaders() as $name => $values) {
    foreach ($values as $value) {
        header($name.': '.$value, false);
    }
}

echo $response->getBody();
