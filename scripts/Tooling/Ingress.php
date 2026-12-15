<?php

declare(strict_types=1);

namespace YiiTooling;

use RuntimeException;
use stdClass;

/**
 * Class Ingress
 */
final class Ingress
{
    /**
     * Discovers the explicitly selected or installed supplier
     */
    public static function supplier(): ?string
    {
        $value = getenv('FIGHT_INGRESS_SUPPLIER');
        if ($value === false) {
            $account = posix_getpwuid(posix_getuid());
            $home = getenv('HOME') ?: ($account['dir'] ?? '');
            $xdg = getenv('XDG_CONFIG_HOME');
            $base = $xdg === false ? $home.'/.config' : $xdg;
            Native::require(str_starts_with($base, '/'), 'XDG_CONFIG_HOME must be absolute');
            $path = rtrim($base, '/').'/fight/local-ingress.json';
            Native::require(Native::canonical($path) === $path, 'Aliased local ingress discovery refused');
            if (!Native::exists($path)) {
                return null;
            }
            $discovery = json_decode(Native::read($path), flags: JSON_THROW_ON_ERROR);
            $value = $discovery->supplier ?? null;
        }
        Native::require(
            is_string($value) && $value !== '',
            'Invalid Fight ingress discovery pointer; set a supplier checkout path'
        );

        return $value;
    }

    /**
     * Validates the supplier command's exact executable path
     */
    public static function executable(string $root, string $name): string
    {
        $path = rtrim($root, '/').'/bin/'.$name;
        Native::require(
            str_starts_with($root, '/') && Native::canonical($path) === $path && is_file($path) && is_executable($path),
            'Fight ingress supplier unavailable: select an exact checkout with executable bin/'.$name
        );

        return $path;
    }

    /**
     * Resolves enrollment for an exact checkout during startup
     */
    public static function ensure(string $provider, string $root, string $checkout, ?string $task): ?array
    {
        self::executable($provider, 'ingress');
        $command = ['--project-root', $root];
        if ($checkout !== $root) {
            array_push($command, '--worktree', $checkout);
        }
        if ($task !== null) {
            array_push($command, '--task', $task);
        }
        $binding = self::localDomain($provider, 'ensure', $command);

        return $binding === null ? null : self::binding($binding);
    }

    /**
     * Rejects unbound startup or preview with competing runtime or retained enrollment evidence
     */
    public static function requireUnbound(
        string $root,
        string $checkout,
        string $project,
        bool $supplierDiscovered = true
    ): void {
        Runtime::requireEmptyLocalRuntime($root, $checkout);
        $origin = self::origin($root, $checkout, $project);
        if (Native::exists($origin) && trim(Native::read($origin)) !== 'null') {
            $evidence = 'saved HTTPS origin';
        } elseif (Native::exists(self::gitAdmin($checkout).'/fight-local-checkout-id')) {
            $evidence = 'a Fight checkout marker';
        } else {
            return;
        }
        if (!$supplierDiscovered) {
            $discovery = 'set FIGHT_INGRESS_SUPPLIER or restore local-domain discovery';
            throw new RuntimeException('Fight ingress supplier not discovered for this enrolled checkout; '.$discovery);
        }
        $recovery = 'run bin/local-domain status for the selected supplier and reconcile enrollment before retrying';
        throw new RuntimeException("Fight returned no binding for a checkout with $evidence; $recovery");
    }

    /**
     * Starts the preview and requires proof of the exact selected URL
     */
    public static function preview(
        string $provider,
        string $root,
        string $checkout,
        string $project,
        ?array $binding
    ): void {
        $command = [self::executable($provider, 'ingress'), 'preview', '--consumer-root', $root];
        if ($checkout !== $root) {
            array_push($command, '--worktree', $checkout);
        }
        if ($binding === null) {
            self::requireUnbound($root, $checkout, $project);
        } else {
            Runtime::requireEmptyLocalRuntime($root, $checkout);
            array_push($command, '--expect-binding', $binding['id'].':'.$binding['host']);
        }
        [$status, $output, $error] = Native::process($command, getcwd(), capture: true, timeout: null);
        Native::require($status === 0, trim($error) ?: 'Fight ingress preview failed');
        if ($error !== '') {
            fwrite(STDERR, rtrim($error)."\n");
        }
        $url = 'https://'.($binding['host'] ?? $project.'.localhost');
        $ready = 'Project preview ready: '.$url;
        Native::require(
            in_array($ready, preg_split('/\r?\n/', $output), true),
            'Fight ingress did not confirm the selected HTTPS URL; check for an enrollment change before retrying'
        );
        self::requireReady($url, $checkout);
        if ($binding !== null) {
            self::qualifyOrigin($root, $checkout, $project, $binding);
        }
        echo $ready."\n";
    }

    /**
     * Runs the requested HTTPS operation for the selected checkout
     */
    public static function command(string $root, string $action, array $options): int
    {
        $supplier = $options['supplier'] ?? self::supplier();
        Native::require($supplier !== null, 'Select --supplier or install a local ingress supplier first');
        $ingress = self::executable($supplier, 'ingress');
        $selector = $options['worktree'] ?? null;
        [
            $safe,
            $checkout,
            $project,
            ,
            $isolated
        ] = (new Runtime($root))->selected($selector, main: $action === 'herd-config');
        $command = [$ingress, $action, '--consumer-root', $safe];
        if ($action === 'herd-config') {
            Native::require($selector === null, 'Herd config includes all registered previews for this framework');
        } else {
            Native::require(
                $selector === null || ($isolated && $checkout === $selector),
                'Select an exact isolated worktree path'
            );
            if ($isolated) {
                array_push($command, '--worktree', $checkout);
            }
        }
        if (isset($options['certificate-action'])) {
            Native::require(
                $action === 'certificate' && in_array(
                    $options['certificate-action'],
                    ['setup', 'renew', 'restore', 'status', 'remove'],
                    true
                ),
                'Expected a valid action for the certificate command'
            );
            array_push($command, '--certificate-action', $options['certificate-action']);
        }
        if ($action === 'preview') {
            self::preview($supplier, $safe, $checkout, $project, self::currentBinding($supplier, $safe, $checkout));

            return 0;
        }

        return Native::process($command, $supplier, timeout: null)[0];
    }

    /**
     * Rejects source removal when enrollment evidence survives but retirement cannot be proven
     */
    public static function requireRetired(string $root, string $checkout, string $project): void
    {
        Runtime::requireEmptyLocalRuntime($root, $checkout, 'Competing checkout-local runtime; source retained');
        $origin = self::origin($root, $checkout, $project);
        if (
            !Native::exists(self::gitAdmin($checkout).'/fight-local-checkout-id')
            && (!Native::exists($origin) || trim(Native::read($origin)) === 'null')
        ) {
            return;
        }
        throw new RuntimeException(
            'Cannot verify enrolled HTTPS retirement with the original supplier; source and evidence retained.'
        );
    }

    /**
     * Resolves the exact non-aliased preview settings path
     */
    public static function origin(string $root, string $checkout, string $project): string
    {
        $state = Runtime::state($root, $checkout, $project);
        $external = dirname($state) === Runtime::external($root).'/runtime';
        $directory = $external ? $state.'/app-runtime' : $checkout.'/var/runtime';
        $file = $directory.'/enrolled-preview.json';
        Native::require(
            Native::canonical($file) === $file && !is_link($file),
            'Aliased enrolled preview settings refused'
        );

        return $file;
    }

    /**
     * Verifies HTTP 200 at the selected origin through the local HTTPS front door
     */
    private static function requireReady(string $url, string $checkout): void
    {
        [$exit, $status, $error] = Native::process([
            'curl', '--disable', '--proto', '=https', '--noproxy', '*', '--silent', '--show-error',
            '--connect-timeout', '3', '--max-time', '10', '--output', '/dev/null', '--write-out', '%{http_code}',
            $url.'/'
        ], $checkout, capture: true, timeout: 12);
        Native::require($exit === 0, 'Cannot verify '.$url.' through the HTTPS front door: '.trim($error));
        Native::require($status === '200', 'Expected HTTP 200 from '.$url.'/; got HTTP '.$status);
    }

    /**
     * Reads the supplier's structured enrollment response
     */
    private static function localDomain(string $provider, string $action, array $options = []): mixed
    {
        [
            $status,
            $output,
            $error
        ] = Native::process(
            [self::executable($provider, 'local-domain'), $action, ...$options],
            getcwd(),
            capture: true,
            timeout: null
        );
        Native::require($status === 0, trim($error) ?: 'Fight local-domain '.$action.' failed');

        return json_decode($output, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Validates binding identity and DNS name
     */
    private static function binding(mixed $binding): array
    {
        $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
        Native::require(
            $binding instanceof stdClass
            && is_string($binding->id ?? null) && preg_match(
                '/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',
                $binding->id
            ) === 1
            && is_string($binding->host ?? null) && strlen($binding->host) <= 253 && preg_match(
                '/^'.$label.'(?:\.'.$label.')+$/D',
                $binding->host
            ) === 1,
            'Invalid enrolled binding from Fight local-domain'
        );

        return ['id' => $binding->id, 'host' => $binding->host];
    }

    /**
     * Resolves the native checkout administration directory
     */
    private static function gitAdmin(string $checkout): string
    {
        return Native::canonical(Native::text(['git', 'rev-parse', '--absolute-git-dir'], $checkout));
    }

    /**
     * Reads an existing selection without registering a name
     */
    private static function currentBinding(string $provider, string $root, string $checkout): ?array
    {
        $status = self::localDomain($provider, 'status');
        Native::require(
            $status instanceof stdClass && in_array(
                $status->version ?? null,
                [1, 2],
                true
            ) && ($status->projects ?? null) instanceof stdClass,
            'Invalid Fight local-domain status inventory'
        );
        if (!property_exists($status->projects, $root)) {
            return null;
        }
        $project = $status->projects->{$root};
        Native::require(
            $project instanceof stdClass && ($project->bindings ?? null) instanceof stdClass,
            'Invalid project bindings in Fight local-domain status'
        );
        $admin = self::gitAdmin($checkout);
        $main = self::gitAdmin($root);
        Native::require(
            Native::beneath($admin, $main),
            'Checkout git directory is outside the canonical Git directory'
        );
        $key = Native::relative($admin, $main);

        return property_exists($project->bindings, $key) ? self::binding($project->bindings->{$key}) : null;
    }

    /**
     * Identifies the running checkout-owned service by exact labels
     */
    private static function ownedContainer(string $checkout, string $project, string $service): array
    {
        $labels = [
            'io.fight.checkout'          => $checkout,
            'com.docker.compose.project' => $project,
            'com.docker.compose.service' => $service
        ];
        $command = ['docker', 'ps', '-q'];
        foreach ($labels as $key => $value) {
            array_push($command, '--filter', 'label='.$key.'='.$value);
        }
        $ids = Native::lines(Native::text($command, $checkout));
        Native::require(count($ids) === 1, 'Expected one running checkout-owned '.$service);
        $items = Native::query(['docker', 'inspect', '--type', 'container', $ids[0]], $checkout);
        Native::require(count($items) === 1, 'Checkout container inventory changed: '.$service);
        [$item] = $items;
        Native::require(
            ($item['State']['Running'] ?? null) === true && array_diff_assoc(
                $labels,
                $item['Config']['Labels'] ?? []
            ) === [],
            'Checkout container changed: '.$service
        );

        return $item;
    }

    /**
     * Qualifies the native relay and gateway before recording the enrolled origin
     */
    private static function qualifyOrigin(string $root, string $checkout, string $project, array $binding): void
    {
        $gateway = self::ownedContainer($checkout, $project, 'fight-https-preview');
        $relay = self::ownedContainer($checkout, $project, 'fight-preview-relay');
        $app = self::ownedContainer($checkout, $project, 'app');
        $web = self::ownedContainer($checkout, $project, 'web');
        $runtime = Runtime::state($root, $checkout, $project);
        $state = $runtime.'/ingress-preview';
        if (Native::beneath($runtime, Runtime::external($root).'/runtime')) {
            Native::require(
                in_array([$runtime.'/app-runtime', '/app/var/runtime', true], array_map(
                    static fn (array $mount): array => [$mount['Source'] ?? '', $mount['Destination'], $mount['RW']],
                    array_filter($app['Mounts'], static fn (array $mount): bool => $mount['Type'] === 'bind')
                ), true),
                'App cannot read the exact external preview state'
            );
        }
        $private = $project.'_default';
        $endpoint = $relay['NetworkSettings']['Networks'][$private] ?? [];
        $networks = Native::query(['docker', 'network', 'inspect', $private], $checkout);
        Native::require(count($networks) === 1, 'Expected one private checkout network');
        [$network] = $networks;
        $labels = $network['Labels'] ?? [];
        Native::require(
            $network['Driver'] === 'bridge' && $network['Scope'] === 'local'
            && ($labels['com.docker.compose.project'] ?? null) === $project
            && ($labels['io.fight.checkout'] ?? null) === $checkout
            && $network['Id'] === ($endpoint['NetworkID'] ?? null)
            && array_keys($relay['NetworkSettings']['Networks']) === [$private]
            && array_keys($gateway['NetworkSettings']['Networks']) === ['fight-local-ingress']
            && ($app['NetworkSettings']['Networks'][$private]['NetworkID'] ?? null) === $network['Id']
            && ($web['NetworkSettings']['Networks'][$private]['NetworkID'] ?? null) === $network['Id'],
            'Preview is not connected through the selected checkout bridge'
        );
        foreach ([[$gateway, false], [$relay, true]] as [$item, $writable]) {
            $mounts = [];
            foreach ($item['Mounts'] as $mount) {
                if ($mount['Type'] === 'bind') {
                    $mounts[$mount['Destination']] = [$mount['Source'], $mount['RW']];
                }
            }
            Native::require(
                array_key_exists('PortBindings', $item['HostConfig']) && !$item['HostConfig']['PortBindings']
                && ($mounts['/etc/fight-preview'] ?? null) === [$state.'/config', false]
                && ($mounts['/run/fight-preview'] ?? null) === [$state.'/socket', $writable],
                'Preview gateway and relay do not share the owned private socket'
            );
        }
        $expected = [
            'FIGHT_LOCAL_INGRESS=1',
            'FIGHT_LOCAL_CHECKOUT='.$binding['id'],
            'VIRTUAL_HOST='.$binding['host'],
            'VIRTUAL_PROTO=https',
            'VIRTUAL_PORT=8443'
        ];
        Native::require(
            array_diff($expected, $gateway['Config']['Env']) === [],
            'Running preview does not match the enrolled binding'
        );
        $peer = $endpoint['IPAddress'] ?? '';
        $alias = substr($relay['Id'], 0, 12);
        Native::require(preg_match(
            '/^[a-f0-9]{64}$/D',
            $relay['Id']
        ) === 1 && filter_var($peer, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            && !str_starts_with(
                $peer,
                '127.'
            ) && in_array($alias, $endpoint['DNSNames'] ?? [], true), 'Missing native IPv4 relay endpoint identity');
        $addresses = Native::query(
            ['docker', 'exec', $app['Id'], 'php', '-r', 'echo json_encode(gethostbynamel($argv[1]));', $alias],
            $checkout
        );
        Native::require($addresses === [$peer], 'The checkout app cannot resolve one owned relay address');
        Native::writePrivate(
            self::origin($root, $checkout, $project),
            Native::json(['host' => $binding['host'], 'peer' => $peer, 'alias' => $alias])."\n"
        );
    }
}
