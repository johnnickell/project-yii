<?php

declare(strict_types=1);

use YiiTooling\Planning;
use YiiTooling\PlanningArchive;

require __DIR__.'/Tooling/bootstrap.php';

$usage = "Usage: ./bin/archive-planning {tasks|tickets|epics|wayfinder} ID [...] [--apply]\n";
$args = array_slice($argv, 1);
if (array_intersect($args, ['-h', '--help']) !== []) {
    echo $usage;
    exit(0);
}
$level = array_shift($args);
$ids = array_values(array_diff($args, ['--apply']));
if (
    !in_array(
        $level,
        ['tasks', 'tickets', 'epics', 'wayfinder'],
        true
    ) || $ids === [] || preg_grep('/^-/', $ids) !== []
) {
    fwrite(STDERR, $usage);
    exit(2);
}
try {
    exit((new PlanningArchive(new Planning(dirname(__DIR__))))->run($level, $ids, in_array('--apply', $args, true)));
} catch (Throwable $error) {
    fwrite(STDERR, 'Archive incomplete: '.$error->getMessage()."\n");
    exit(1);
}
