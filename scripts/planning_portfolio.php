<?php

declare(strict_types=1);

use YiiTooling\Planning;

require __DIR__.'/Tooling/bootstrap.php';

$args = array_slice($argv, 1);
if ($args === ['--help'] || $args === ['-h']) {
    echo "Usage: ./bin/planning-check [--write]\n";
    exit(0);
}
if (array_diff($args, ['--write']) !== []) {
    fwrite(STDERR, "Usage: ./bin/planning-check [--write]\n");
    exit(2);
}
try {
    exit((new Planning(dirname(__DIR__)))->check($args !== []));
} catch (Throwable $error) {
    fwrite(STDERR, 'Planning validation incomplete: '.$error->getMessage()."\n");
    exit(1);
}
