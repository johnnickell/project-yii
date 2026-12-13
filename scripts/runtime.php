<?php

declare(strict_types=1);

use YiiTooling\Arguments;
use YiiTooling\Native;
use YiiTooling\Runtime;

require __DIR__.'/Tooling/bootstrap.php';

umask(0077);
$args = array_slice($argv, 1);
$upValues = ['task'];
$upFlags = ['build-only'];
$finishValues = ['outcome', 'published-oid', 'pr'];
$actionIndex = Arguments::actionIndex($args, ['worktree', ...$upValues, ...$finishValues, 'oid'], $upFlags);
$prefix = array_slice($args, 0, $actionIndex);
$action = array_splice($args, $actionIndex, 1)[0] ?? null;
$usage = <<<'TEXT'
    Usage: ./bin/runtime [options] ACTION [options]
      up [--build-only] [--task TASK-NNNNN]
      down | inspect
      docker [--worktree PATH] COMMAND [ARG ...]
        --worktree also works after COMMAND, before any native -- separator
      image-name ROLE
      finish --worktree PATH --outcome FILE --published-oid OID --pr URL
      finish-qa --worktree PATH --oid FULL_OID
    TEXT;
if (in_array($action, ['--help', '-h'], true) && !in_array('--', $prefix, true)) {
    echo $usage."\n";
    exit(0);
}
if (!in_array($action, ['up', 'down', 'inspect', 'docker', 'image-name', 'finish', 'finish-qa'], true)) {
    fwrite(STDERR, $usage."\n");
    exit(2);
}
try {
    $values = match ($action) {
        'up' => $upValues,
        'finish' => $finishValues,
        'finish-qa' => ['oid'],
        default => [],
    };
    if ($action === 'docker') {
        // Only the checkout selector is a wrapper option before Docker, not a native argument.
        Arguments::options($prefix, ['worktree']);
    }
    [
        $options,
        $command
    ] = Arguments::options(
        $args,
        ['worktree', ...$values],
        $action === 'up' ? $upFlags : [],
        $action === 'docker'
    );
    if (isset($options['help'])) {
        echo $usage."\n";
        exit(0);
    }
    Native::require(
        in_array($action, ['docker', 'image-name'], true) || $command === [],
        'Unexpected '.$action.' arguments'
    );
    exit((new Runtime(dirname(__DIR__)))->command($action, $options, $command));
} catch (Throwable $error) {
    fwrite(STDERR, 'Runtime incomplete: '.$error->getMessage()."\n");
    exit(1);
}
