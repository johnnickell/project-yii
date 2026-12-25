<?php

declare(strict_types=1);

use App\Adapter\Bootstrap\ConfiguredApplicationFactory;
use OpenApi\Analysis;
use OpenApi\Annotations\OpenApi;
use OpenApi\Context;
use OpenApi\Generator;
use OpenApi\Loggers\DefaultLogger;
use OpenApi\Serializer;
use Yiisoft\Router\RouteCollection;

$root = dirname(__DIR__, 2);
$tool = $root.'/var/cache/openapi/vendor/autoload.php';
if (!is_file($tool)) {
    fwrite(STDERR, "OpenAPI tool missing. Install the locked tool with:\n");
    fwrite(STDERR, "./bin/composer --working-dir=scripts/openapi install --no-interaction --no-scripts\n");
    exit(1);
}

set_error_handler(static function (int $level): bool {
    if ((error_reporting() & $level) === 0) {
        return false;
    }

    throw new RuntimeException('Unexpected OpenAPI generation warning.');
});
$result = 0;
$temporary = null;
$stage = 'configured Yii routes and package bootstrap';
try {
    require $root.'/vendor/autoload.php';
    require __DIR__.'/account.php';
    $routes = new ConfiguredApplicationFactory($root)->createContainer()->get(RouteCollection::class);
    $carriers = $root.'/vendor/johnnickell/fight-access-control/openapi';
    $toolLoader = require $tool;
    // The app keeps its locked versions of shared libraries; only the CLI sees this second loader.
    $toolLoader->unregister();
    $toolLoader->register();
    require $carriers.'/bootstrap.php';

    $stage = 'single-pass Swagger-PHP scan and reference validation';
    $logger = new class () extends DefaultLogger {
        /**
         * Rejects unreliable output without exposing scanner diagnostics.
         */
        public function log($level, $message, array $context = []): void
        {
            if (in_array($level, ['warning', 'error', 'critical', 'alert', 'emergency'], true)) {
                throw new RuntimeException('Swagger-PHP reported a generation warning.');
            }
        }
    };
    $context = new Context(['generated' => true, 'logger' => $logger]);
    $document = new Serializer()->deserialize(
        json_encode(accountDocument($routes), JSON_THROW_ON_ERROR),
        OpenApi::class,
        new Context(['nested' => true], $context)
    );
    foreach ($document->paths as $item) {
        foreach ([$item->get, $item->post] as $operation) {
            if (!Generator::isDefault($operation)) {
                $operation->security = array_map(
                    static fn (object $requirement): array => (array) $requirement,
                    $operation->security
                );
            }
        }
    }

    $export = new Generator($logger)->setVersion('3.1.0')->setConfig(['cleanUnusedComponents.enabled' => true])
        ->generate([$carriers], new Analysis([$document], $context));
    if (!$export instanceof OpenApi) {
        throw new RuntimeException('No account OpenAPI document generated.');
    }

    $json = $export->toJson(JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    checkReferences($decoded, $decoded);

    $mode = $argv[1];
    $directory = '/output/reports';
    $artifact = $directory.'/account-openapi.json';
    $stage = 'private artifact path';
    if ($mode === 'export' && !is_dir($directory) && !mkdir($directory, 0700, true)) {
        throw new RuntimeException('Cannot create private report directory.');
    }

    if (realpath($directory) !== $directory || is_link($artifact)) {
        throw new RuntimeException('Private report path is missing or uses symlinks.');
    }

    if ($mode === 'export') {
        $stage = 'private atomic export';
        $temporary = tempnam($directory, '.account-openapi-');
        if (
            $temporary === false || dirname($temporary) !== $directory || !chmod($temporary, 0600)
            || file_put_contents($temporary, $json) !== strlen($json) || !rename($temporary, $artifact)
        ) {
            throw new RuntimeException('Cannot write the private report.');
        }

        $temporary = null;
    } else {
        $stage = 'artifact freshness (run ./bin/openapi export)';
        if (!is_file($artifact) || file_get_contents($artifact) !== $json) {
            throw new RuntimeException('OpenAPI artifact is missing or stale.');
        }
    }

    printf(
        "OpenAPI %s: reports/account-openapi.json in selected output; sha256=%s\n",
        $mode === 'export' ? 'exported' : 'current',
        hash('sha256', $json)
    );
} catch (Throwable) {
    fwrite(STDERR, 'OpenAPI failed during '.$stage."; no successful result.\n");
    $result = 1;
} finally {
    try {
        if (is_string($temporary) && is_file($temporary)) {
            unlink($temporary);
        }
    } catch (Throwable) {
        fwrite(STDERR, "OpenAPI temporary report could not be removed.\n");
        $result = 1;
    }

    restore_error_handler();
}

exit($result);
