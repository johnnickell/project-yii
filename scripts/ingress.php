<?php

declare(strict_types=1);

use YiiTooling\Arguments;
use YiiTooling\Ingress;
use YiiTooling\Native;

require __DIR__.'/Tooling/bootstrap.php';

$args = array_slice($argv, 1);
$action = array_shift($args);
$usage = <<<'TEXT'
    Usage: ./bin/ingress {preview|certificate|herd-config} [--supplier PATH] [--worktree PATH]
      certificate [--certificate-action ACTION]
    TEXT;
$usage .= "\n";
if (in_array($action, ['--help', '-h'], true) || in_array($args, [['--help'], ['-h']], true)) {
    echo $usage;
    exit(0);
}
if (!in_array($action, ['preview', 'certificate', 'herd-config'], true)) {
    fwrite(STDERR, $usage);
    exit(2);
}
try {
    [$options, $rest] = Arguments::options($args, ['supplier', 'worktree', 'certificate-action']);
    Native::require($rest === [], 'Unexpected ingress arguments');
    exit(Ingress::command(dirname(__DIR__), $action, $options));
} catch (Throwable $error) {
    fwrite(STDERR, 'Framework ingress incomplete: '.$error->getMessage()."\n");
    exit(1);
}
