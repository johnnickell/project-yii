<?php

declare(strict_types=1);

use YiiTooling\BuildCache;

require __DIR__.'/Tooling/bootstrap.php';

try {
    exit((new BuildCache(dirname(__DIR__)))->run(array_slice($argv, 1)));
} catch (Throwable $error) {
    fwrite(STDERR, 'Build incomplete: '.$error->getMessage()."\n");
    exit(1);
}
