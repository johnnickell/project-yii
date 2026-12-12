<?php

declare(strict_types=1);

use YiiTooling\Arguments;
use YiiTooling\Native;
use YiiTooling\Runtime;

require __DIR__.'/Tooling/bootstrap.php';

umask(0077);
$args = array_slice($argv, 1);
$actionIndex = 0;
while (isset($args[$actionIndex])) {
    if ($args[$actionIndex] === '--worktree') {
        $actionIndex += 2;
    } elseif (str_starts_with($args[$actionIndex], '--worktree=')) {
        ++$actionIndex;
    } else {
        break;
    }
}
$action = array_splice($args, $actionIndex, 1)[0] ?? null;
$usage = <<<'TEXT'
    Usage: ./bin/runtime [--worktree PATH] ACTION [options]
      up [--build-only] [--task TASK-NNNNN]
      down | inspect
      docker [--worktree PATH] COMMAND [ARG ...]
        --worktree also works after COMMAND, before any native -- separator
      image-name ROLE
      finish --worktree PATH --outcome FILE --published-oid OID --pr URL
    TEXT;
if (
    in_array(
        $action,
        ['--help', '-h'],
        true
    ) || ($action !== 'docker' && in_array($args, [['--help'], ['-h']], true))
) {
    echo $usage."\n";
    exit(0);
}
if (!in_array($action, ['up', 'down', 'inspect', 'docker', 'image-name', 'finish'], true)) {
    fwrite(STDERR, $usage."\n");
    exit(2);
}
try {
    $values = match ($action) {
        'up' => ['task'],
        'finish' => ['outcome', 'published-oid', 'pr'],
        default => [],
    };
    [
        $options,
        $command
    ] = Arguments::options(
        $args,
        ['worktree', ...$values],
        $action === 'up' ? ['build-only'] : [],
        $action === 'docker'
    );
    Native::require(
        in_array($action, ['docker', 'image-name'], true) || $command === [],
        'Unexpected '.$action.' arguments'
    );
    exit((new Runtime(dirname(__DIR__)))->command($action, $options, $command));
} catch (Throwable $error) {
    fwrite(STDERR, 'Runtime incomplete: '.$error->getMessage()."\n");
    exit(1);
}
