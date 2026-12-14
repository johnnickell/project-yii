<?php

declare(strict_types=1);

namespace YiiTooling;

use Closure;

/**
 * Class WorktreeRemoval
 */
final class WorktreeRemoval
{
    private const string DOWN_HOOK = '{{ primary_worktree_path }}/bin/down --worktree {{ worktree_path }}';
    private const string RETIRED_SOCKET = 'ingress-preview/socket/backend.sock';
    private const string SAVED_ORIGIN = 'app-runtime/enrolled-preview.json';

    /**
     * Runs one guarded native removal for delivery, exact-revision QA, or runtime-free qualification
     */
    public static function remove(
        string $root,
        string $selector,
        string $oid,
        ?Closure $delivery = null,
        bool $runtimeFreeFixture = false,
        bool $qaRevision = false
    ): int {
        [$safe, $checkout, $project, $entry] = Runtime::resolve($root, $selector, removed: true);
        Native::require($root === $safe, 'Run source removal from canonical safe checkout');
        Native::require(
            $checkout === $selector && $checkout !== $safe,
            'Select the exact absolute linked checkout path for source removal'
        );
        Native::require(
            (int) $runtimeFreeFixture + (int) $qaRevision + (int) ($delivery !== null) === 1,
            'Select exactly one guarded removal purpose'
        );
        $state = Runtime::state($safe, $checkout, $project);
        $locator = Runtime::locator($safe, $checkout, $project);
        $qaBranch = $qaRevision ? self::qaIdentity($safe, $checkout, $oid) : null;
        $deliveryWithoutLocator = $delivery !== null && $locator === null;
        $checkRuntime = static function (string $effect) use (
            $safe,
            $checkout,
            $project,
            $locator,
            $deliveryWithoutLocator
        ): void {
            if ($deliveryWithoutLocator) {
                self::requireUnlocatedRuntimeAbsent(
                    $safe,
                    $checkout,
                    $project,
                    'Missing exact delivery runtime locator'
                );
            }
            Native::require(
                Runtime::locator($safe, $checkout, $project) === $locator,
                'Runtime locator changed before '.$effect
            );
        };
        $tearDown = static function () use (
            $safe,
            $checkout,
            $project,
            $runtimeFreeFixture,
            $qaBranch,
            $deliveryWithoutLocator,
            $checkRuntime
        ): void {
            $needsDown = !$deliveryWithoutLocator
                && ($qaBranch === null || self::qaRuntime($safe, $checkout, $project, $qaBranch));
            $checkRuntime('teardown');
            if ($needsDown) {
                self::requireLegacyComposeAbsent($safe, $project);
                self::tearDown($safe, $checkout, $project, $runtimeFreeFixture);
            }
        };
        if ($delivery === null) {
            $tearDown();
        }
        self::requireLegacyComposeAbsent($safe, $project);
        if ($entry === null) {
            Native::require(
                !Native::exists($state),
                'Unlocated generated configuration remains; inspect exact state, never infer retirement'
            );
            Native::require(
                !Native::exists($checkout) && self::registered($safe, $checkout) === null,
                'No locator; original source path/registration must remain absent'
            );
            if (!$qaRevision) {
                if ($deliveryWithoutLocator) {
                    $checkRuntime('absence report');
                } else {
                    self::requireProjectAbsent($safe, $project, 'Unlocated runtime');
                }
                self::report($safe, $project, ['already_absent' => true, 'branch_outcome' => 'not_observed']);

                return 0;
            }
        }
        Native::require(
            $checkout !== getcwd(),
            'Current checkout is never disposable; runtime qualification completed'
        );
        $branch = $qaBranch ?? $entry['branch'];
        Native::require(
            !$runtimeFreeFixture || !str_starts_with($branch, 'qa/'),
            'Runtime-free fixture mode cannot remove a QA-purpose ref'
        );
        $ref = $branch !== '' ? 'refs/heads/'.$branch : null;
        $present = self::registered($safe, $checkout) !== null;
        Native::require(
            $present === file_exists($checkout) && !is_link($checkout),
            'Source path/registration mismatch; inspect partial effects'
        );
        if (Native::exists($state)) {
            Native::require(
                $locator !== null && $locator['branch'] === $branch,
                'Runtime locator does not name the exact source ref; retain source'
            );
        }
        $complete = static function (string $outcome = 'already_absent') use (
            $safe,
            $checkout,
            $state,
            $project,
            $branch,
            $ref,
            $oid,
            $tearDown,
            $locator,
            $delivery
        ): int {
            $postconditions = static function () use ($safe, $checkout, $branch, $ref, $oid, $outcome): void {
                foreach (Native::registrations($safe) as $current) {
                    Native::require(
                        $current['path'] !== $checkout
                        && ($branch === '' || $current['branch'] !== $branch),
                        'Worktrunk retained/recreated source or registered owner; inspect actual outcome, never force'
                    );
                }
                Native::require(
                    !Native::exists($checkout),
                    'Worktrunk retained/recreated source; inspect actual outcome, never force'
                );
                Native::require(
                    self::refOid($safe, $ref) === ($outcome === 'retained_unmerged' ? $oid : ''),
                    'Worktrunk ref postcondition changed; source/config closeout incomplete'
                );
            };
            if ($delivery !== null) {
                $delivery($safe, $checkout, $ref, $state);
            }
            $postconditions();
            $tearDown();
            self::requireProjectAbsent($safe, $project, 'Runtime retirement');
            $postconditions();
            Native::require(Native::canonical($state) === $state && !is_link($state), 'Runtime state alias refused');
            Native::require(
                Runtime::locator($safe, $checkout, $project) === $locator,
                'Runtime locator changed; retain configuration'
            );
            if (Native::exists($state)) {
                Native::require($locator !== null, 'Runtime locator is missing; retain configuration');
                $admitted = self::checkState($state, $safe, $project);
                if ($delivery !== null) {
                    $delivery($safe, $checkout, $ref, $state);
                }
                SourceProtection::checkConsumers($state, $safe);
                $postconditions();
                Native::require(
                    Runtime::locator($safe, $checkout, $project) === $locator,
                    'Runtime locator changed before configuration removal'
                );
                self::removeState($state, $safe, $project, $admitted);
            }
            Native::require(!Native::exists($state), 'Runtime state remains after removal');
            self::report($safe, $project, [
                'ref'            => $ref,
                'branch_outcome' => $outcome,
                'retained_oid'   => $outcome === 'retained_unmerged' ? $oid : null
            ]);

            return 0;
        };
        if (!$present) {
            $actual = self::refOid($safe, $ref);
            if ($actual === '') {
                return $complete();
            }
            // Never attempt branch-only deletion of a surviving QA ref, even on a retry.
            if ($qaRevision) {
                return $complete('retained_unmerged');
            }
        }
        $sourceState = static function () use (
            $safe,
            $checkout,
            $entry,
            $present,
            $branch,
            $ref,
            $oid,
            $delivery,
            $qaRevision
        ): void {
            if ($present) {
                Native::require(
                    self::registered($safe, $checkout) === $entry,
                    'Source registration changed before removal'
                );
                Native::require(
                    Native::text(['git', 'rev-parse', 'HEAD'], $checkout) === $oid,
                    'Source OID changed; unique work retained'
                );
                Native::require(
                    Native::text(['git', 'status', '--porcelain', '--untracked-files=all'], $checkout) === '',
                    'Dirty/unique source retained'
                );
                if ($delivery === null) {
                    foreach (Native::ignoredFiles($checkout) as $path) {
                        Native::require(
                            $qaRevision && self::qaOutput($checkout, $path),
                            'Unknown ignored/private output remains; retain source'
                        );
                    }
                }
            } else {
                Native::require(
                    !Native::exists($checkout) && self::registered($safe, $checkout) === null,
                    'Absent source path/registration changed before removal'
                );
                foreach (Native::registrations($safe) as $current) {
                    Native::require(
                        $current['branch'] !== $branch,
                        'Surviving ref is checked out in a registered worktree; source/ref retained'
                    );
                }
            }
            if ($ref !== null) {
                Native::require(
                    self::refOid($safe, $ref) === $oid,
                    'Exact source ref/OID changed; unique work retained'
                );
            }
            if (!$qaRevision && $delivery === null) {
                Native::run(['git', 'merge-base', '--is-ancestor', $oid, 'HEAD'], $safe);
            }
        };
        $sourceState();
        if ($delivery !== null) {
            $delivery($safe, $checkout, $ref, $state);
            $sourceState();
            $tearDown();
        }
        $admitted = $locator !== null || Native::exists($state) ? self::checkState($state, $safe, $project) : null;
        $help = Native::text(['wt', 'remove', '--help'], $safe);
        foreach (['--yes', '--foreground', '--format'] as $option) {
            Native::require(
                str_contains($help, $option),
                'Installed Worktrunk lacks qualified noninteractive removal support'
            );
        }
        if ($present) {
            if (!$runtimeFreeFixture) {
                Ingress::requireRetired($safe, $checkout, $project);
            }
            SourceProtection::check($checkout, $safe);
        }
        $sourceState();
        self::hooks($safe, $present ? $checkout : $safe, $runtimeFreeFixture);
        if ($runtimeFreeFixture) {
            $tearDown();
        }
        if ($delivery !== null) {
            $delivery($safe, $checkout, $ref, $state);
        }
        if ($present) {
            SourceProtection::checkConsumers($checkout, $safe);
        }
        if (Native::exists($state)) {
            SourceProtection::checkConsumers($state, $safe);
        }
        $sourceState();
        if ($present && !$runtimeFreeFixture) {
            Ingress::requireRetired($safe, $checkout, $project);
        }
        if ($qaRevision && $locator === null) {
            self::requireUnlocatedRuntimeAbsent($safe, $checkout, $project, 'Missing exact QA runtime locator');
        }
        $checkRuntime('removal');
        $target = $present ? $checkout : $branch;
        Native::require($target !== '', 'No exact native removal target');
        if ($admitted !== null) {
            Native::require(
                self::stateEntries($state, $project) === $admitted,
                'Runtime output changed before removal; retain source and configuration'
            );
        }
        self::requireLegacyComposeAbsent($safe, $project);
        [
            $status,
            $output,
            $error
        ] = Native::process(
            ['wt', 'remove', '--foreground', '--format=json', '--yes', '--', $target],
            $safe,
            capture: true,
            timeout: 120,
            input: ''
        );
        if ($error !== '') {
            fwrite(STDERR, $error);
        }
        Native::require($status === 0, 'Worktrunk removal failed; inspect partial effects without force');
        $results = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        Native::require(
            is_array($results) && array_is_list($results) && count($results) === 1 && is_array($results[0]),
            'Unknown Worktrunk removal result; inspect partial effects'
        );
        $actual = $results[0];
        $outcome = $actual['branch_outcome'] ?? '';
        Native::require(
            ($actual['kind'] ?? '') === ($present ? 'worktree' : 'branch_only')
            && ($actual['branch'] ?? null) === $branch
            && array_key_exists('branch_checked_out_at', $actual) && $actual['branch_checked_out_at'] === null
            && ($present ? ($actual['path'] ?? '') === $checkout : (array_key_exists('detached_worktree', $actual)
                && $actual['detached_worktree'] === null && is_bool($actual['pruned'] ?? null)))
            && in_array($outcome, ['deleted', 'retained_unmerged'], true),
            'Unqualified Worktrunk removal outcome; inspect actual source/ref/registration, never force'
        );

        return $complete($outcome);
    }

    /**
     * Validates the exact live own publication before authorizing local ref disposal
     */
    public static function published(string $root, ?string $ref, string $oid, string $pr): void
    {
        Native::require($ref !== null && str_starts_with($ref, 'refs/heads/'), 'Exact owned full remote ref required');
        $origin = Native::text(['git', 'remote', 'get-url', 'origin'], $root);
        Native::require(
            preg_match(
                '~^(?:git@github\.com:|https://github\.com/)([^/]+/[^/]+?)(?:\.git)?$~D',
                $origin,
                $match
            ) === 1,
            'Supported exact GitHub origin required for publication proof'
        );
        Native::require(
            preg_match('~^https://github\.com/'.preg_quote($match[1], '~').'/pull/[1-9][0-9]*$~D', $pr) === 1,
            'Exact origin-owned PR required'
        );
        $proof = Native::query(
            [
                'gh',
                'pr',
                'view',
                $pr,
                '--json',
                'url,state,isDraft,isCrossRepository,headRefName,headRefOid,baseRefName,mergedAt,mergeCommit'
            ],
            $root
        );
        Native::require(
            ($proof['url'] ?? null) === $pr && ($proof['headRefOid'] ?? null) === $oid
            && ($proof['isCrossRepository'] ?? null) === false
            && ($proof['headRefName'] ?? null) === substr($ref, 11) && ($proof['baseRefName'] ?? null) === 'develop',
            'Live PR repository/base/head identity mismatch'
        );
        if (($proof['state'] ?? null) === 'OPEN') {
            Native::require(
                ($proof['isDraft'] ?? null) === false,
                'Draft evidence publication is not delivery completion'
            );
            $remote = Native::text(['git', 'ls-remote', '--exit-code', 'origin', $ref], $root);
            Native::require(preg_split('/\s+/', $remote) === [$oid, $ref], 'Published source unavailable or changed');
        } else {
            Native::require(
                ($proof['state'] ?? null) === 'MERGED'
                && !empty($proof['mergedAt'])
                && !empty($proof['mergeCommit']['oid']),
                'PR not delivered; preserve local source'
            );
            Native::run(
                [
                    'git',
                    'merge-base',
                    '--is-ancestor',
                    $proof['mergeCommit']['oid'],
                    'refs/remotes/origin/'.$proof['baseRefName']
                ],
                $root
            );
        }
    }

    /**
     * Checks the exact task path, commit and Git registration
     */
    private static function qaIdentity(string $safe, string $checkout, string $oid): string
    {
        $parent = $safe.'/.runs/worktrees';
        Native::require(
            preg_match('/^[a-f0-9]{40}$/D', $oid) === 1
                && in_array(dirname($checkout), [$parent, Runtime::external($safe).'/source'], true)
                && preg_match('/^qa-(task-[0-9]{5})-'.$oid.'$/D', basename($checkout), $match) === 1
                && Native::canonical($checkout) === $checkout && !is_link($checkout),
            'Expected the exact nonaliased QA worktree path and full commit OID'
        );
        if (dirname($checkout) === $parent) {
            Native::run(['git', 'check-ignore', '-q', '--', $checkout], $safe);
        }
        $branch = 'qa/'.$match[1].'/'.$oid;
        $registered = false;
        foreach (Native::registrations($safe, canonical: false) as $registration) {
            if (Native::canonical($registration['path']) === $checkout || $registration['branch'] === $branch) {
                Native::require(
                    $registration === ['path' => $checkout, 'branch' => $branch],
                    'QA path or ref has another registered owner'
                );
                $registered = true;
            }
        }
        Native::require($registered === Native::exists($checkout), 'QA source path/registration mismatch');
        $actual = self::refOid($safe, 'refs/heads/'.$branch);
        Native::require(
            ($actual === '' && !Native::exists($checkout)) || $actual === $oid,
            'Exact QA ref/OID changed; unique work retained'
        );

        return $branch;
    }

    /**
     * Checks the exact locator or verifies no runtime needs retirement
     */
    private static function qaRuntime(string $safe, string $checkout, string $project, string $branch): bool
    {
        $state = Runtime::state($safe, $checkout, $project);
        $legacy = $safe.'/.runs/compose/'.$project;
        Native::require(
            Native::canonical($state) === $state && !is_link($state)
                && Native::canonical($legacy) === $legacy && !Native::exists($legacy),
            'Unqualified QA runtime state; preserve it and inspect the exact project'
        );
        $locator = Runtime::locator($safe, $checkout, $project);
        if ($locator !== null) {
            Native::require($locator['branch'] === $branch, 'Exact QA-purpose ref required in runtime locator');

            return true;
        }
        self::requireUnlocatedRuntimeAbsent($safe, $checkout, $project, 'Missing exact QA runtime locator');

        return false;
    }

    /**
     * Rejects legacy Compose state outside the located runtime directory
     */
    private static function requireLegacyComposeAbsent(string $safe, string $project): void
    {
        $legacy = $safe.'/.runs/compose/'.$project;
        Native::require(
            Native::canonical($legacy) === $legacy && !Native::exists($legacy),
            'Legacy Compose state remains or is aliased; retain it for its owner to qualify and retire'
        );
    }

    /**
     * Verifies complete runtime absence when there is no exact locator
     */
    private static function requireUnlocatedRuntimeAbsent(
        string $safe,
        string $checkout,
        string $project,
        string $reason
    ): void {
        $state = Runtime::state($safe, $checkout, $project);
        Native::require(
            !Native::exists($state) && !Native::exists($safe.'/.runs/compose/'.$project),
            $reason.': generated configuration remains'
        );
        Native::require(
            !Native::exists(Ingress::origin($safe, $checkout, $project)),
            $reason.': enrolled preview output remains'
        );
        self::requireProjectAbsent($safe, $project, $reason);
    }

    /**
     * Checks for documented, disposable output in an exact QA checkout
     */
    private static function qaOutput(string $checkout, string $path): bool
    {
        foreach (['vendor', 'client/node_modules', 'public/dist', 'var/cache'] as $directory) {
            if (str_starts_with($path, $directory.'/')) {
                return true;
            }
        }

        if ($path === '.composer/.htaccess') {
            $file = $checkout.'/'.$path;
            if (Native::canonical($file) !== $file) {
                return false;
            }
            $info = @lstat($file);
            $marker = 'Deny from all';

            return is_array($info) && ($info['mode'] & 0170000) === 0100000 && $info['nlink'] === 1
                && $info['size'] === strlen($marker) && Native::read($file) === $marker;
        }

        return in_array($path, [
            'var/account.env', 'var/postgresql.password', 'var/invitation.key', 'var/password-reset.key',
            'var/runtime/enrolled-preview.json', 'config/.merge-plan.php', '.phpunit.result.cache'
        ], true) && is_file($checkout.'/'.$path) && !is_link($checkout.'/'.$path);
    }

    /**
     * Qualifies config separately from source, including stopped Docker bind consumers
     */
    private static function checkState(string $state, string $safe, string $project): array
    {
        $admitted = self::stateEntries($state, $project);
        SourceProtection::check($state, $safe, $state.'/'.self::RETIRED_SOCKET);

        return $admitted;
    }

    /**
     * Lists only documented runtime entries, with children ordered before their parents
     */
    private static function stateEntries(string $state, string $project): array
    {
        $directories = ['app-runtime', 'app-runtime/scheduler', 'ingress-preview',
            'ingress-preview/config', 'ingress-preview/socket'];
        $files = ['locator.json', 'override.yaml', self::SAVED_ORIGIN, 'ingress-preview/compose.json',
            'ingress-preview/config/nginx.conf', 'ingress-preview/config/relay.conf'];
        $model = Runtime::downModel($project);
        $root = self::stateIdentity($state);
        Native::require(
            Native::canonical($state) === $state && ($root['mode'] & 0170000) === 0040000,
            'Runtime state directory changed'
        );
        $found = ['' => $root];
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($state, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($entries as $member) {
            $path = $member->getPathname();
            $name = Native::relative($path, $state);
            $identity = self::stateIdentity($path);
            $type = $identity['mode'] & 0170000;
            Native::require(
                $identity['dev'] === $root['dev'] && $identity['uid'] === posix_getuid(),
                'Runtime output has a foreign filesystem or owner; retain configuration'
            );
            Native::require(match ($type) {
                0040000 => in_array($name, $directories, true),
                0100000 => in_array($name, $files, true)
                    || $name === 'down.json' && $identity['size'] === strlen($model) && Native::read($path) === $model,
                0140000 => $name === self::RETIRED_SOCKET,
                default => false
            }, 'Unknown runtime output; retain configuration');
            if ($name === self::SAVED_ORIGIN) {
                Native::require($identity['nlink'] === 1, 'Unqualified saved HTTPS origin; retain configuration');
                self::requireStandaloneOrigin($path);
            }
            $found[$name] = $identity;
        }
        krsort($found, SORT_STRING);

        return $found;
    }

    /**
     * Rejects disposal of saved enrollment evidence even after source removal
     */
    private static function requireStandaloneOrigin(string $path): void
    {
        Native::require(
            trim(Native::read($path), " \t\n\r") === 'null',
            'Cannot verify enrolled HTTPS retirement; configuration retained. Ask the original supplier.'
        );
    }

    /**
     * Identifies an entry without following links; child removal legitimately changes directory timestamps
     */
    private static function stateIdentity(string $path): array
    {
        clearstatcache(true, $path);
        $info = @lstat($path);
        Native::require(is_array($info), 'Runtime output changed; retain configuration');
        $keys = ['dev', 'ino', 'mode', 'uid', 'gid'];
        if (($info['mode'] & 0170000) !== 0040000) {
            array_push($keys, 'nlink', 'size', 'mtime', 'ctime');
        }

        return array_intersect_key($info, array_flip($keys));
    }

    /**
     * Removes only admitted entries and keeps the retry locator until the directory is otherwise empty
     */
    private static function removeState(string $state, string $safe, string $project, array $admitted): void
    {
        self::requireLegacyComposeAbsent($safe, $project);
        Native::require(
            self::stateEntries($state, $project) === $admitted && isset($admitted['locator.json']),
            'Runtime output changed; retain configuration'
        );
        $recheck = static function (string $name) use ($state, $admitted): void {
            Native::require(
                Native::canonical($state) === $state && self::stateIdentity($state) === $admitted[''],
                'Runtime state directory changed'
            );
            $relative = '';
            foreach ($name === '' ? [] : explode('/', $name) as $component) {
                $relative .= $relative === '' ? $component : '/'.$component;
                Native::require(
                    self::stateIdentity($state.'/'.$relative) === $admitted[$relative],
                    'Runtime output changed; retain configuration'
                );
            }
        };
        foreach ($admitted as $name => $identity) {
            if ($name === '' || $name === 'locator.json') {
                continue;
            }
            $recheck($name);
            $path = $state.'/'.$name;
            if ($name === 'down.json') {
                Native::require(Native::read($path) === Runtime::downModel($project), 'Teardown model changed');
            } elseif ($name === self::SAVED_ORIGIN) {
                self::requireStandaloneOrigin($path);
            }
            $removed = ($identity['mode'] & 0170000) === 0040000 ? @rmdir($path) : @unlink($path);
            Native::require($removed, 'Cannot remove admitted runtime output; retain locator');
        }
        $recheck('locator.json');
        $file = $state.'/locator.json';
        $record = Native::read($file);
        Native::require(scandir($state) === ['.', '..', 'locator.json'], 'Unexpected runtime residue; retain locator');
        $recheck('locator.json');
        self::requireLegacyComposeAbsent($safe, $project);
        Native::require(@unlink($file), 'Cannot remove final runtime locator');
        if (!@rmdir($state)) {
            // A late writer can defeat rmdir, but cannot make us remove its output or overwrite a new locator.
            $recheck('');
            $stream = @fopen($file, 'xb');
            Native::require(is_resource($stream), 'Cannot restore runtime locator; inspect state before retry');
            try {
                Native::require(
                    chmod($file, 0600) && fwrite($stream, $record) === strlen($record) && fflush($stream),
                    'Cannot restore runtime locator; inspect state before retry'
                );
            } finally {
                fclose($stream);
            }
            Native::require(false, 'Runtime directory removal held; locator restored');
        }
    }

    /**
     * Checks effective pre- and post-remove hooks in each context
     */
    private static function hooks(string $safe, string $checkout, bool $runtimeFreeFixture): void
    {
        foreach (array_unique([$safe, $checkout]) as $directory) {
            foreach (['pre-remove', 'post-remove'] as $phase) {
                $hooks = Native::queryList(['wt', 'hook', 'show', $phase, '--format=json'], $directory);
                foreach ($hooks as $hook) {
                    $context = $directory === $safe ? 'canonical' : 'target';
                    $outcome = $runtimeFreeFixture ? 'runtime absence qualified' : 'Docker teardown completed';
                    Native::require(
                        !$runtimeFreeFixture && is_array($hook) && $phase === 'pre-remove'
                        && ($hook['type'] ?? null) === $phase && ($hook['source'] ?? null) === 'project'
                        && ($hook['name'] ?? null) === 'runtime' && ($hook['template'] ?? null) === self::DOWN_HOOK,
                        "Unqualified Worktrunk $phase hook in $context context; source retained, $outcome"
                    );
                }
            }
        }
    }

    /**
     * Runs public Docker teardown or qualifies a runtime-free fixture
     */
    private static function tearDown(string $safe, string $checkout, string $project, bool $runtimeFreeFixture): void
    {
        if (!$runtimeFreeFixture) {
            // The public down command remains available independently of delivery finish.
            Native::run([$safe.'/bin/down', '--worktree', $checkout], $safe);

            return;
        }
        Native::require(
            Native::text(['git', 'remote'], $safe) === '',
            'Runtime-free fixture must be a local generated repository without remotes'
        );
        foreach (array_unique([$safe, $checkout]) as $directory) {
            foreach (
                [
                'bin/down',
                'compose.yaml',
                'compose.yml',
                'docker-compose.yaml',
                'docker-compose.yml'
                ] as $name
            ) {
                Native::require(
                    !Native::exists($directory.'/'.$name),
                    'Runtime-free fixture has an application lifecycle declaration; use its owning teardown'
                );
            }
        }
        Native::require(
            !Native::exists(Runtime::state($safe, $checkout, $project))
                && !Native::exists($safe.'/.runs/compose/'.$project),
            'Runtime-free fixture has generated runtime state; use its owning teardown'
        );
        self::requireProjectAbsent($safe, $project, 'Runtime-free fixture');
    }

    /**
     * Checks native scoped resource absence without modifying Docker or configuration
     */
    private static function requireProjectAbsent(string $safe, string $project, string $reason): void
    {
        foreach (Runtime::KINDS as $kind) {
            Native::require(
                Native::ids($safe, $kind, $project) === [],
                $reason.': native project '.$kind.' remain; preserve them for their owner'
            );
        }
        foreach (
            Native::lines(Native::text(
                ['docker', 'image', 'ls', '--format', '{{.Repository}}:{{.Tag}}'],
                $safe
            )) as $tag
        ) {
            Native::require(
                !str_starts_with($tag, $project.'-'),
                $reason.': task image tags remain; preserve them for their owner'
            );
        }
        $builders = Native::lines(Native::text(['docker', 'buildx', 'ls', '--format', '{{.Name}}'], $safe));
        $cache = Native::text(
            ['docker', 'volume', 'ls', '-q', '--filter', 'name=^buildx_buildkit_'.$project.'0_state$'],
            $safe
        );
        Native::require(
            !in_array($project, $builders, true) && $cache === '',
            $reason.': task builder/cache remains; preserve it for its owner'
        );
    }

    /**
     * Finds the registration for the original exact path
     */
    private static function registered(string $safe, string $checkout): ?array
    {
        foreach (Native::registrations($safe) as $current) {
            if ($current['path'] === $checkout) {
                return $current;
            }
        }

        return null;
    }

    /**
     * Reads only the resolved local full ref
     */
    private static function refOid(string $safe, ?string $ref): string
    {
        if ($ref === null) {
            return '';
        }
        foreach (
            Native::lines(Native::text(
                ['git', 'for-each-ref', '--format=%(refname) %(objectname)', $ref],
                $safe
            )) as $row
        ) {
            [$name, $oid] = explode(' ', $row, 2);
            if ($name === $ref) {
                return $oid;
            }
        }

        return '';
    }

    /**
     * Reports verified removal postconditions and the observed ref outcome
     */
    private static function report(string $safe, string $project, array $refOutcome): void
    {
        self::requireLegacyComposeAbsent($safe, $project);
        $result = [
            'project'             => $project,
            'eligible_closeout'   => true,
            'source_absent'       => true,
            'registration_absent' => true,
            'runtime_absent'      => true,
            'config_absent'       => true,
            ...$refOutcome
        ];
        echo Native::json($result)."\n";
    }
}
