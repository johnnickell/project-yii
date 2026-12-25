<?php

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

use App\Adapter\Bootstrap\ConfiguredApplicationFactory;
use App\Adapter\Http\RequestTransport;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use Nyholm\Psr7\Uri;

require dirname(__DIR__).'/vendor/autoload.php';

$application = (new ConfiguredApplicationFactory(dirname(__DIR__)))->createApplication();
$identity = json_decode(@file_get_contents('/run/preview-identity/relay.json') ?: 'null', true);
$server = $_SERVER;
$secure = RequestTransport::isSecure($server, is_array($identity) ? $identity : null, gethostbynamel(...));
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
