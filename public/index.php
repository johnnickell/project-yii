<?php

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

use App\Adapter\Bootstrap\ConfiguredApplicationFactory;
use App\Adapter\Http\RequestTransport;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use Nyholm\Psr7\Uri;

require dirname(__DIR__).'/vendor/autoload.php';

$root = dirname(__DIR__);
$application = (new ConfiguredApplicationFactory($root))->createApplication();
$previewFile = $root.'/var/runtime/enrolled-preview.json';
$preview = is_file($previewFile) ? json_decode(file_get_contents($previewFile) ?: 'null', true) : null;
$server = $_SERVER;
$secure = RequestTransport::isSecure($server, is_array($preview) ? $preview : null, gethostbynamel(...));
if ($secure) {
    $server['HTTPS'] = 'on';
}
$scheme = $secure ? 'https' : 'http';
$uri = new Uri($scheme.'://'.($server['HTTP_HOST'] ?? 'localhost').($server['REQUEST_URI'] ?? '/'));
$request = new ServerRequest(
    $server['REQUEST_METHOD'] ?? 'GET',
    $uri,
    getallheaders() ?: [],
    Stream::create(fopen('php://input', 'rb')),
    serverParams: array_intersect_key($server, ['HTTPS' => true, 'REMOTE_ADDR' => true])
);
$response = $application->handle($request);

http_response_code($response->getStatusCode());
foreach ($response->getHeaders() as $name => $values) {
    foreach ($values as $value) {
        header($name.': '.$value, false);
    }
}

echo $response->getBody();
