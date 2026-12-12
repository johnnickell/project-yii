<?php

declare(strict_types=1);

use YiiTooling\Arguments;
use YiiTooling\Ingress;
use YiiTooling\Native;

require __DIR__.'/Tooling/bootstrap.php';

$args = array_slice($argv, 1);
$values = ['supplier', 'worktree', 'certificate-action'];
$actionIndex = Arguments::actionIndex($args, $values);
$action = array_splice($args, $actionIndex, 1)[0] ?? null;
$usage = <<<'TEXT'
    Usage: ./bin/ingress [options] {preview|certificate|herd-config} [options]
      --supplier PATH, --worktree PATH
      certificate [--certificate-action ACTION]
    TEXT;
$usage .= "\n";
if (in_array($action, ['--help', '-h'], true) && ($args[$actionIndex - 1] ?? null) !== '--') {
    echo $usage;
    exit(0);
}
if (!in_array($action, ['preview', 'certificate', 'herd-config'], true)) {
    fwrite(STDERR, $usage);
    exit(2);
}
try {
    [$options, $rest] = Arguments::options($args, $values);
    if (isset($options['help'])) {
        echo $usage;
        exit(0);
    }
    Native::require($rest === [], 'Unexpected ingress arguments');
    exit(Ingress::command(dirname(__DIR__), $action, $options));
} catch (Throwable $error) {
    fwrite(STDERR, 'Framework ingress incomplete: '.$error->getMessage()."\n");
    exit(1);
}
