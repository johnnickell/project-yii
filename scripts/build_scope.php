<?php

declare(strict_types=1);

use Fight\Tooling\VerificationSelection;

$provider = getenv('FIGHT_PHP_TOOLING');
if ($provider === false) {
    fwrite(STDERR, "Run this selector through ./bin/.host-php with verification-selection.\n");
    exit(1);
}
require $provider.'/bootstrap.php';

$args = array_slice($argv, 1);
if (count($args) > 2) {
    fwrite(STDERR, "Usage: build_scope.php [BASE [EXACT_HEAD]]\n");
    exit(2);
}
$base = $args[0] ?? 'refs/heads/develop';
$head = $args[1] ?? null;
$records = '(?:tasks|tickets|epics)/(?:archive/)?(?:README\.md|[0-9]{5}-(?:TASK|TICKET|EPIC)\.md)';
$pattern = "~^planning/(?:ROADMAP\.md|tasks/BOARD\.md|$records)$~D";
$planning = static fn (string $path): bool => preg_match($pattern, $path) === 1;
$report = VerificationSelection::report(
    $base,
    $head,
    ['planning', 'application'],
    static fn (string $path, bool $unstable): array => !$unstable && $planning($path) ? ['planning'] : [
        'planning', 'application'
    ],
    $planning
);
if (
    $report['planning_only'] && !VerificationSelection::whitespace(
        $report['comparison_base'],
        $report['candidate'],
        $head === null
    )
) {
    fwrite(STDERR, "Planning comparison failed Git whitespace validation.\n");
    exit(1);
}
echo json_encode($report, JSON_THROW_ON_ERROR)."\n";
