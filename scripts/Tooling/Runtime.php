<?php

declare(strict_types=1);

namespace YiiTooling;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Class Runtime
 */
final readonly class Runtime
{
    public const array KINDS = ['containers', 'networks', 'volumes'];

    private array $config;

    /**
     * Constructs Runtime
     */
    public function __construct(private string $root)
    {
        $this->config = self::configuration($root);
    }

    /**
     * Reads the checkout's runtime and build contract
     */
    public static function configuration(string $root): array
    {
        $config = json_decode(Native::read($root.'/etc/local-tooling.json'), true, flags: JSON_THROW_ON_ERROR);
        Native::require(is_array($config), 'Invalid local tooling configuration');

        return $config;
    }

    /**
     * Resolves a registered checkout or its exact retired locator
     */
    public static function resolve(string $root, ?string $selector = null, bool $removed = false): array
    {
        $entries = self::registrations($root);
        $safe = $entries[0]['path'];
        if ($selector === null || $selector === $safe) {
            return [$safe, $safe, basename($safe), $entries[0]];
        }
        $matches = array_values(array_filter(
            $entries,
            static fn (array $entry): bool => in_array(
                $selector,
                [$entry['path'], $entry['branch'], basename($entry['path'])],
                true
            )
        ));
        Native::require(count($matches) <= 1, 'Ambiguous worktree; use the exact registered path');
        $entry = $matches[0] ?? null;
        $checkout = $entry['path'] ?? $selector;
        $project = 'fight-wt-'.substr(hash('sha256', $safe."\0".$checkout), 0, 12);
        Native::require(
            $entry !== null || ($removed && str_starts_with($selector, '/')),
            'Expected a registered worktree or exact retired absolute path'
        );
        self::checkDirectory($checkout);
        $locator = self::locator($safe, $checkout, $project);
        if ($entry === null) {
            Native::require(!Native::exists($checkout), 'Unregistered source remains at the selected path');
            $entry = $locator === null ? null : ['path' => $locator['path'], 'branch' => $locator['branch']];
        } else {
            Native::require(
                self::gitTop($checkout) === $checkout && self::gitCommon($checkout) === self::gitCommon($safe),
                'Selected checkout does not match its Git registration'
            );
        }

        return [$safe, $checkout, $project, $entry];
    }

    /**
     * Reads exact Git registrations without resolving or inspecting runtime state
     *
     * @return list<array{path: string, branch: string}>
     */
    public static function registrations(string $root): array
    {
        $entries = Native::registrations($root, canonical: false);
        $safe = $entries[0]['path'];
        self::checkDirectory($safe);
        $common = self::gitCommon($root);
        Native::require(
            self::gitCommon($safe) === $common && self::gitTop($safe) === $safe
                && Native::canonical($common) === $common,
            'Canonical checkout and Git common directory disagree'
        );

        return $entries;
    }

    /**
     * Returns the repository-scoped sibling workspace
     */
    public static function external(string $safe): string
    {
        return dirname($safe).'/.worktrees/'.basename($safe);
    }

    /**
     * Resolves path ownership independently of the allocation default
     */
    public static function state(string $safe, string $checkout, string $project): string
    {
        $external = self::external($safe);
        $sibling = dirname($checkout) === $external.'/source';
        Native::require(
            $sibling || !Native::beneath($checkout, dirname($external)),
            'Checkout is not an exact source slot in this repository workspace'
        );
        $old = $safe.'/var/worktrees/'.$project;
        $cache = $safe.'/.runs/compose/'.$project;
        $new = $external.'/runtime/'.$project;
        foreach ([$old, $cache, $new] as $path) {
            self::checkDirectory($path);
        }
        Native::require(
            $sibling ? !Native::exists($old) && !Native::exists($cache) : !Native::exists($new),
            'Competing or foreign runtime state; reconcile with its owner'
        );

        return $sibling ? $new : $old;
    }

    /**
     * Rejects checkout-local runtime that would compete with an external app-runtime mount
     */
    public static function requireEmptyLocalRuntime(
        string $safe,
        string $checkout,
        string $reason = 'Checkout-local runtime would be shadowed'
    ): void {
        if (dirname($checkout) !== self::external($safe).'/source') {
            return;
        }
        $local = $checkout.'/var/runtime';
        self::checkDirectory($local);
        Native::require(!Native::exists($local) || !(new FilesystemIterator($local))->valid(), $reason);
    }

    /**
     * Reads only the exact checkout's generated runtime locator
     */
    public static function locator(string $safe, string $checkout, string $project): ?array
    {
        $state = self::state($safe, $checkout, $project);
        $locator = $state.'/locator.json';
        if (!Native::exists($locator)) {
            return null;
        }
        Native::require(
            is_file($locator) && !is_link($locator) && Native::canonical($locator) === $locator,
            'Invalid or aliased runtime locator refused'
        );
        $entry = json_decode(Native::read($locator), true, flags: JSON_THROW_ON_ERROR);
        Native::require(
            is_array($entry) && ($entry['path'] ?? null) === $checkout
            && ($entry['project'] ?? null) === $project && is_string($entry['branch'] ?? null),
            'Locator identity mismatch'
        );
        $selection = ['path' => $entry['path'], 'branch' => $entry['branch']];
        if (count($entry) !== 3 || $state !== $safe.'/var/worktrees/'.$project) {
            Native::require(
                ($entry['main'] ?? null) === $safe && ($entry['runtime'] ?? null) === $state
                    && ($entry['identity'] ?? null) === self::identity($state),
                'Replaced or moved runtime directory'
            );
            $selection['identity'] = $entry['identity'];
        }

        return $selection;
    }

    /**
     * Returns the minimal teardown model, also used to recognize old generated files
     */
    public static function downModel(string $project): string
    {
        return Native::json(['services' => (object) [], 'name' => $project])."\n";
    }

    /**
     * Resolves the primary or isolated Compose project
     */
    public function selected(?string $selector, bool $main = false, bool $removed = false): array
    {
        [
            $safe,
            $checkout,
            $project,
            $entry
        ] = self::resolve($this->root, $selector ?? ($main ? null : self::gitTop($this->root)), $removed);
        $isolated = $checkout !== $safe;

        return [$safe, $checkout, $isolated ? $project : $this->config['project'], $entry, $isolated];
    }

    /**
     * Dispatches the requested runtime operation
     */
    public function command(string $action, array $options, array $args): int
    {
        $selector = $options['worktree'] ?? null;
        switch ($action) {
            case 'image-name':
                Native::require(
                    count($args) === 1 && preg_match(
                        '/^[A-Za-z0-9-]+$/D',
                        $args[0]
                    ) === 1 && trim($args[0], '-') !== '',
                    'Expected one image role'
                );
                echo $this->selected($selector)[2].'-'.$args[0]."\n";

                return 0;
            case 'down':
                return $this->down($selector);
            case 'finish':
                foreach (['worktree', 'outcome', 'published-oid', 'pr'] as $key) {
                    Native::require(
                        isset($options[$key]),
                        'finish requires --worktree, --outcome, --published-oid and --pr'
                    );
                }

                return WorktreeRemoval::remove($this->root, $selector, $options['published-oid'], static function (
                    string $safe,
                    string $checkout,
                    ?string $ref,
                    string $state
                ) use ($options): void {
                    WorktreeRemoval::published($safe, $ref, $options['published-oid'], $options['pr']);
                    $outcome = realpath($options['outcome']);
                    Native::require(
                        $outcome !== false && is_file($outcome)
                        && !Native::beneath($outcome, $checkout) && !Native::beneath($outcome, $state),
                        'Record final outcomes outside disposable source and runtime first'
                    );
                });
            case 'finish-qa':
                Native::require(isset($selector, $options['oid']), 'finish-qa requires --worktree and --oid');

                return WorktreeRemoval::remove($this->root, $selector, $options['oid'], qaRevision: true);
            case 'docker':
                return $this->docker($selector, $args);
            case 'inspect':
                [$safe, $checkout, $project, $entry] = $this->selected($selector, removed: true);
                $state = self::state($safe, $checkout, $project);
                self::guard($safe, $checkout, $project);
                echo Native::json([
                    'checkout'  => $checkout,
                    'project'   => $project,
                    'runtime'   => $state,
                    'locator'   => Native::exists($state.'/locator.json') ? $state.'/locator.json' : null,
                    'branch'    => $entry['branch'] ?? null,
                    'head'      => is_dir($checkout) ? Native::text(['git', 'rev-parse', 'HEAD'], $checkout) : null,
                    'resources' => self::inventory($safe, $project)
                ])."\n";

                return 0;
            case 'up':
                return $this->up($selector, $options['task'] ?? null, isset($options['build-only']));
            default:
                throw new RuntimeException('Unknown runtime action: '.$action);
        }
    }

    /**
     * Checks for aliases and non-directory ancestors, including dangling links
     */
    private static function checkDirectory(string $path): void
    {
        Native::require(Native::canonical($path) === $path, 'Aliased checkout or runtime path: '.$path);
        for ($current = $path; $current !== dirname($current); $current = dirname($current)) {
            Native::require(
                !is_link($current) && (!Native::exists($current) || is_dir($current)),
                'Aliased or non-directory checkout or runtime path: '.$current
            );
        }
    }

    /**
     * Identifies a runtime directory independently of its name (also read by the ingress supplier)
     */
    private static function identity(string $state): array
    {
        clearstatcache(true, $state);
        $info = lstat($state);
        Native::require(
            is_array($info) && ($info['mode'] & 0170000) === 0040000 && ($info['mode'] & 0077) === 0
                && $info['uid'] === posix_getuid(),
            'Runtime directory must be private to its owner'
        );

        return [$info['dev'], $info['ino']];
    }

    /**
     * Removes ambient Compose selection variables
     */
    private static function environment(): array
    {
        return array_filter(
            getenv(),
            static fn (string $key): bool => !str_starts_with($key, 'COMPOSE_'),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * Resolves the Git checkout even when invoked from a linked subdirectory
     */
    private static function gitTop(string $path): string
    {
        return Native::text(['git', 'rev-parse', '--show-toplevel'], $path);
    }

    /**
     * Reads the native Git path for the read-only app mount
     */
    private static function gitCommon(string $checkout): string
    {
        return Native::text(['git', 'rev-parse', '--path-format=absolute', '--git-common-dir'], $checkout);
    }

    /**
     * Reads the live and stopped inventory, allowing only proven list races
     */
    private static function containers(string $root): array
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $ids = Native::lines(Native::text(['docker', 'ps', '-aq'], $root));
            if ($ids === []) {
                return [];
            }
            try {
                $containers = Native::queryList(['docker', 'inspect', ...$ids], $root);
                Native::require(count($containers) === count($ids), 'Incomplete container inventory');

                return $containers;
            } catch (RuntimeException) {
                $current = Native::lines(Native::text(['docker', 'ps', '-aq'], $root));
                Native::require(
                    array_diff($ids, $current) !== [] || array_diff($current, $ids) !== [],
                    'Docker container inventory unavailable'
                );
            }
        }

        throw new RuntimeException('Docker container inventory changed repeatedly; retry after concurrent jobs finish');
    }

    /**
     * Checks ownership and foreign resource consumers
     */
    private static function guard(string $root, string $checkout, string $project): void
    {
        $containers = self::containers($root);
        $owned = [];
        foreach ($containers as $container) {
            $labels = $container['Config']['Labels'] ?? [];
            if (($labels['com.docker.compose.project'] ?? null) !== $project) {
                continue;
            }
            Native::require(
                ($labels['io.fight.checkout'] ?? null) === $checkout,
                'Unknown/foreign project container; retain it'
            );
            foreach ($container['Mounts'] as $mount) {
                if ($mount['Type'] === 'bind' && $mount['Destination'] === '/app') {
                    Native::require(
                        Native::canonical($mount['Source']) === $checkout,
                        'Project container mounts another checkout'
                    );
                }
            }
            $owned[$container['Id']] = true;
        }
        foreach (['volumes' => 'volume', 'networks' => 'network'] as $kind => $noun) {
            foreach (Native::ids($root, $kind, $project) as $resource) {
                $items = Native::queryList(['docker', $noun, 'inspect', $resource], $root);
                Native::require(count($items) === 1, 'Incomplete '.$noun.' inventory');
                [$value] = $items;
                Native::require(
                    ($value['Labels']['io.fight.checkout'] ?? null) === $checkout,
                    'Unknown/foreign project '.$kind.'; retain it'
                );
                foreach ($containers as $container) {
                    if (isset($owned[$container['Id']])) {
                        continue;
                    }
                    if ($kind === 'volumes') {
                        foreach ($container['Mounts'] as $mount) {
                            Native::require(
                                ($mount['Name'] ?? null) !== $value['Name'],
                                'Volume has a foreign/stopped consumer'
                            );
                        }
                    } else {
                        foreach ($container['NetworkSettings']['Networks'] ?? [] as $network) {
                            Native::require(
                                ($network['NetworkID'] ?? null) !== $value['Id'],
                                'Network has a foreign/stopped consumer'
                            );
                        }
                    }
                }
            }
        }
    }

    /**
     * Lists all resource types for the exact project
     */
    private static function inventory(string $safe, string $project): array
    {
        $result = [];
        foreach (self::KINDS as $kind) {
            $result[$kind] = Native::ids($safe, $kind, $project);
        }

        return $result;
    }

    /**
     * Qualifies the source model and writes the scoped Compose override
     */
    private function compose(array $selection): array
    {
        [$safe, $checkout, $project, $entry, $isolated] = $selection;
        Native::require(is_dir($checkout), 'Selected source is absent');
        foreach (['vendor', 'var', 'client/node_modules'] as $relative) {
            $base = $checkout.'/'.$relative;
            Native::require(
                Native::canonical($base) === $base && !is_link($base) && (!file_exists($base) || is_dir($base)),
                'Mutable tree must belong to this checkout: '.$relative
            );
            if (is_dir($base)) {
                $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::SELF_FIRST
                );
                foreach ($iterator as $path) {
                    Native::require(
                        !$path->isLink() || Native::beneath(Native::canonical($path->getPathname()), $checkout),
                        'Mutable-tree symlink escapes this checkout'
                    );
                }
            }
        }
        $env = self::environment();
        $replace = [
            '{project}'  => $project,
            '{checkout}' => $checkout,
            '{uid}'      => (string) posix_getuid(),
            '{gid}'      => (string) posix_getgid()
        ];
        foreach ($this->config['environment'] ?? [] as $key => $value) {
            $env[$key] = strtr($value, $replace);
        }
        $env['FIGHT_CHECKOUT'] = $checkout;
        $env['FIGHT_PROJECT'] = $project;
        $env['FIGHT_UID'] = $replace['{uid}'];
        $env['FIGHT_GID'] = $replace['{gid}'];
        $command = ['docker', 'compose', '--project-directory', $checkout, '--project-name', $project,
            '--env-file', !$isolated
                && is_file($checkout.'/.env') ? $checkout.'/.env' : '/dev/null', '--file', $checkout.'/compose.yaml'];
        $model = Native::query([...$command, '--profile', '*', 'config', '--format=json'], $checkout, $env);
        $common = self::gitCommon($checkout);
        $state = self::state($safe, $checkout, $project);
        $sibling = dirname($state) === self::external($safe).'/runtime';
        $output = $state.'/app-runtime';
        $yaml = ['services:'];
        foreach ($model['services'] as $name => $service) {
            $settings = ['labels' => ['io.fight.checkout' => $checkout]];
            if (!empty($service['build'])) {
                $settings['image'] = $project.'-'.$name;
            }
            if ($isolated && !empty($service['ports'])) {
                $settings['ports'] = '!override '.Native::json(array_map(static fn (array $port): array => [
                    'target'    => $port['target'],
                    'published' => '0',
                    'host_ip'   => '127.0.0.1',
                    'protocol'  => $port['protocol'] ?? 'tcp'
                ], $service['ports']));
            }
            foreach ($service['volumes'] ?? [] as $mount) {
                if ($mount['type'] === 'bind') {
                    Native::require(
                        Native::beneath(Native::canonical($mount['source']), $checkout),
                        'Source configuration references storage outside this checkout'
                    );
                }
            }
            if ($name === 'app' && ($this->config['mount_git'] ?? true) && is_file($checkout.'/.git')) {
                $settings['volumes'] = [[
                    'type'      => 'bind',
                    'source'    => $common,
                    'target'    => $common,
                    'read_only' => true
                ]];
            }
            if ($name === 'app' && $sibling) {
                $settings['volumes'][] = [
                    'type'   => 'bind',
                    'source' => $output,
                    'target' => '/app/var/runtime',
                    'bind'   => ['create_host_path' => false]
                ];
            }
            $yaml[] = '  '.Native::json($name).':';
            foreach ($settings as $key => $value) {
                $yaml[] = '    '.$key.': '.($key === 'ports' ? $value : Native::json($value));
            }
        }
        foreach (['volumes', 'networks'] as $group) {
            if (empty($model[$group])) {
                continue;
            }
            $yaml[] = $group.':';
            foreach ($model[$group] as $name => $resource) {
                Native::require(empty($resource['external']), 'Shared external resources require a separate operator');
                $yaml[] = '  '.Native::json($name).':';
                $yaml[] = '    name: '.Native::json($project.'_'.$name);
                $yaml[] = '    labels: '.Native::json(['io.fight.checkout' => $checkout]);
            }
        }
        $locator = $this->requireComposeState($selection);
        Native::mkdir($state);
        if ($sibling) {
            Native::mkdir($output);
            self::identity($output);
        }
        if ($locator === null) {
            $locator = [...$entry, 'project' => $project];
            if ($sibling) {
                $locator += ['main' => $safe, 'runtime' => $state, 'identity' => self::identity($state)];
            }
            Native::writePrivate($state.'/locator.json', Native::json($locator)."\n");
        }
        Native::writePrivate($state.'/override.yaml', implode("\n", $yaml)."\n");

        return [[...$command, '--file', $state.'/override.yaml'], $env];
    }

    /**
     * Qualifies existing isolated state before Compose writes or supplier setup
     */
    private function requireComposeState(array $selection): ?array
    {
        [$safe, $checkout, $project, $entry, $isolated] = $selection;
        if (!$isolated) {
            return null;
        }
        Native::require($this->selected($checkout) === $selection, 'Source registration changed before preparation');
        $state = self::state($safe, $checkout, $project);
        $sibling = dirname($state) === self::external($safe).'/runtime';
        self::requireEmptyLocalRuntime($safe, $checkout);
        if ($sibling) {
            $output = $state.'/app-runtime';
            self::checkDirectory($output);
            if (Native::exists($output)) {
                self::identity($output);
            }
        }
        $locator = self::locator($safe, $checkout, $project);
        if ($locator !== null) {
            Native::require(
                $locator['branch'] === $entry['branch'],
                'Runtime locator does not name the exact source ref; retain runtime'
            );

            return $locator;
        }
        Native::require(!Native::exists($state), 'Unlocated runtime state; preserve it and reconcile with its owner');
        if ($sibling) {
            Native::require(
                array_filter(self::inventory($safe, $project)) === [] && $this->imageTags($project) === [],
                'Unlocated runtime resources; reconcile exact project ownership before preparation'
            );
        }

        return null;
    }

    /**
     * Identifies only the checkout's reserved image tags
     */
    private function imageTags(string $project): array
    {
        $expected = array_map(
            static fn (string $role): string => $project.'-'.$role.':latest',
            $this->config['images'] ?? []
        );
        $tags = Native::lines(Native::text(
            ['docker', 'image', 'ls', '--format', '{{.Repository}}:{{.Tag}}'],
            $this->root
        ));

        return array_values(array_intersect($expected, $tags));
    }

    /**
     * Removes qualified resources without pruning shared state
     */
    private function down(?string $selector): int
    {
        [$safe, $checkout, $project, $entry, $isolated] = $this->selected($selector, main: true, removed: true);
        Native::require(
            $selector === null || ($isolated && $selector === $checkout),
            'Down requires the exact absolute linked worktree path'
        );
        self::guard($safe, $checkout, $project);
        $state = self::state($safe, $checkout, $project);
        $resources = array_filter(self::inventory($safe, $project));
        $absent = $resources === [] && (!$isolated || $this->imageTags($project) === []);
        if ($isolated && ($entry === null || dirname($state) === self::external($safe).'/runtime')) {
            $locator = self::locator($safe, $checkout, $project);
            if ($locator !== null) {
                Native::require(
                    $locator['branch'] === ($entry['branch'] ?? null),
                    'Runtime locator does not name the exact source ref; retain runtime'
                );
            } else {
                Native::require(
                    $absent && !Native::exists($state) && !Native::exists($safe.'/.runs/compose/'.$project),
                    'Unlocated runtime remains; reconcile exact project ownership before teardown'
                );
            }
        }
        if ($absent) {
            echo "Runtime already absent; shared images and caches retained\n";

            return 0;
        }
        if (!empty($this->config['legacy_down'])) {
            Native::run([...$this->config['legacy_down'], $checkout], $this->root);
            self::guard($safe, $checkout, $project);
        }
        $command = ['docker', 'compose', '--project-directory', $safe, '--project-name', $project,
            '--env-file', '/dev/null', '--file', '-', 'down', '--remove-orphans'];
        if ($isolated) {
            $command[] = '--volumes';
        }
        Native::run($command, $safe, self::environment(), input: self::downModel($project));
        // Empty Compose models do not include labeled plain-run jobs or all named resources.
        self::guard($safe, $checkout, $project);
        $remaining = Native::ids($safe, 'containers', $project);
        if ($remaining !== []) {
            Native::run(['docker', 'container', 'stop', ...$remaining], $safe);
            self::guard($safe, $checkout, $project);
            $remaining = Native::ids($safe, 'containers', $project);
            if ($remaining !== []) {
                Native::run(['docker', 'container', 'rm', ...$remaining], $safe);
            }
        }
        foreach (['networks' => 'network', 'volumes' => 'volume'] as $kind => $noun) {
            if ($kind === 'volumes' && !$isolated) {
                continue;
            }
            foreach (Native::ids($safe, $kind, $project) as $resource) {
                self::guard($safe, $checkout, $project);
                Native::run(['docker', $noun, 'rm', $resource], $safe);
            }
        }
        foreach (self::inventory($safe, $project) as $kind => $ids) {
            Native::require($ids === [] || ($kind === 'volumes' && !$isolated), 'Remaining project resources: '.$kind);
        }
        if ($isolated) {
            $tags = $this->imageTags($project);
            sort($tags, SORT_STRING);
            foreach ($tags as $tag) {
                Native::run(['docker', 'image', 'rm', $tag], $safe);
            }
            Native::require($this->imageTags($project) === [], 'Remaining task image tags');
        }
        echo "Runtime retired; shared images and build caches retained\n";

        return 0;
    }

    /**
     * Starts the selected stack and any enrolled preview
     */
    private function up(?string $selector, ?string $task, bool $buildOnly): int
    {
        $selection = $this->selected($selector, main: true);
        [$safe, $checkout, $project, $entry, $isolated] = $selection;
        if ($selector === null) {
            $top = self::gitTop($this->root);
            Native::require($top === $safe, 'Linked checkout startup requires --worktree '.$top);
        } else {
            Native::require($isolated && $checkout === $selector, 'Select an exact registered --worktree path');
        }
        if ($task !== null) {
            Native::require(
                $isolated && preg_match('/^TASK-[0-9]{5}$/D', $task) === 1,
                '--task TASK-NNNNN requires an isolated worktree'
            );
            if (preg_match('~^feature/(task-[0-9]{5})(?:-|$)~', $entry['branch'], $match)) {
                Native::require(strtoupper($match[1]) === $task, '--task conflicts with the selected worktree branch');
            }
        }
        $provider = null;
        if (!empty($this->config['https_preview'])) {
            $provider = Ingress::supplier();
            if ($provider === null) {
                Ingress::requireUnbound($safe, $checkout, $project, false);
            }
        }
        self::guard($safe, $checkout, $project);
        $binding = null;
        if ($provider !== null) {
            $this->requireComposeState($selection);
            $binding = Ingress::ensure($provider, $safe, $checkout, $task);
            if ($binding === null) {
                Ingress::requireUnbound($safe, $checkout, $project);
            }
        }
        [$command, $env] = $this->compose($selection);
        foreach ($this->config['directories'] ?? [] as $directory) {
            Native::mkdir($checkout.'/'.$directory);
        }
        if (!empty($this->config['startup'])) {
            Native::run($this->config['startup'], $checkout, $env);
        }
        Native::run([...$command, 'build', '--pull'], $checkout, [...$env, 'BUILDX_NO_DEFAULT_ATTESTATIONS' => '1']);
        if (!empty($this->config['setup'])) {
            Native::run($this->config['setup'], $checkout, $env);
        }
        if (!$buildOnly) {
            Native::run(
                [...$command, 'up', '--detach', '--no-build', '--wait', '--wait-timeout', '120'],
                $checkout,
                $env
            );
            if ($binding !== null) {
                Ingress::preview($provider, $safe, $checkout, $project, $binding);
            }
            echo 'Compose ready: '.$project."; inspect published ports with ./bin/runtime docker compose ps\n";
        }

        return 0;
    }

    /**
     * Runs native Docker arguments in the wrapper's selection context
     */
    private function docker(?string $selector, array $args): int
    {
        if (($args[0] ?? null) === 'compose') {
            $selection = $this->selected($selector);
            [$safe, $checkout, $project] = $selection;
            self::guard($safe, $checkout, $project);
            [$command, $env] = $this->compose($selection);

            return Native::process([...$command, ...array_slice($args, 1)], $checkout, $env, timeout: null)[0];
        }
        if (in_array($args[0] ?? '', ['ps', 'run'], true)) {
            [$safe, $checkout, $project] = $this->selected($selector);
            self::guard($safe, $checkout, $project);
            $label = 'com.docker.compose.project='.$project;
            $options = ['--filter', 'label='.$label];
            if ($args[0] === 'run') {
                $options = ['--label', $label, '--label', 'io.fight.checkout='.$checkout];
                if (($this->config['mount_git'] ?? true) && is_file($checkout.'/.git')) {
                    $common = self::gitCommon($checkout);
                    array_push($options, '--mount', 'type=bind,source='.$common.',target='.$common.',readonly');
                }
            }
            array_splice($args, 1, 0, $options);
        }

        return Native::process(['docker', ...$args], $this->root, timeout: null)[0];
    }
}
