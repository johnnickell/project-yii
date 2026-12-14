<?php

declare(strict_types=1);

namespace YiiTooling;

use FilesystemIterator;
use SplQueue;

/**
 * Class SourceProtection
 */
final class SourceProtection
{
    private const int BATCH_SIZE = 64;

    /**
     * Qualifies live consumers and source protections without mutating either
     */
    public static function check(string $checkout, string $safe, ?string $retiredSocket = null): void
    {
        self::checkConsumers($checkout, $safe);
        if (PHP_OS_FAMILY === 'Linux') {
            foreach (Native::lines(trim(Native::read('/proc/self/mountinfo'))) as $line) {
                $fields = explode(' ', $line);
                Native::require(isset($fields[4]) && str_starts_with($fields[4], '/'), 'Mount inventory unavailable');
                $mount = preg_replace_callback(
                    '/\\\\([0-7]{3})/',
                    static fn (array $match): string => chr(octdec($match[1])),
                    $fields[4]
                );
                Native::require(!Native::beneath($mount, $checkout), 'Nested mount retained: '.$mount);
            }
        }
        $parent = stat(dirname($checkout));
        Native::require(is_array($parent), 'Cannot inspect checkout parent');
        $owner = posix_getuid();
        $directories = new SplQueue();
        $qualify = static function (array $paths) use ($directories, $safe, $parent, $owner, $retiredSocket): void {
            foreach (self::batch($paths, $safe, $parent['dev'], $owner, $retiredSocket) as $directory) {
                $directories->enqueue($directory);
            }
        };
        // Only qualified directories enter the queue. Group children across directories
        // so a tree made of many small directories still gets bounded native batches.
        $qualify([$checkout]);
        $children = [];
        while (!$directories->isEmpty()) {
            $directory = $directories->dequeue();
            Native::require(
                $directory === $checkout || !Native::exists($directory.'/.git'),
                'Nested Git checkout retained: '.self::display($directory)
            );
            Native::require(
                is_dir($directory) && !is_link($directory),
                'Source directory changed before descent: '.self::display($directory)
            );
            foreach (
                new FilesystemIterator(
                    $directory,
                    FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_PATHNAME
                ) as $child
            ) {
                $children[] = $child;
                if (count($children) === self::BATCH_SIZE) {
                    $qualify($children);
                    $children = [];
                }
            }
            if ($directories->isEmpty() && $children !== []) {
                $qualify($children);
                $children = [];
            }
        }
    }

    /**
     * Qualifies Docker bind mounts and live host readers
     */
    public static function checkConsumers(string $checkout, string $safe): void
    {
        $ids = Native::lines(Native::text(['docker', 'ps', '-aq', '--no-trunc'], $safe));
        $containers = $ids === [] ? [] : Native::queryList(['docker', 'inspect', ...$ids], $safe);
        Native::require(
            array_column($containers, 'Id') === $ids,
            'Incomplete or changed source consumer inventory'
        );
        $volumes = [];
        foreach ($containers as $container) {
            Native::require(is_array($container['Mounts'] ?? null), 'Container mount inventory unavailable');
            foreach ($container['Mounts'] as $mount) {
                $source = match ($mount['Type'] ?? null) {
                    'bind'   => $mount['Source'] ?? '',
                    'volume' => self::volumeSource($safe, $mount, $volumes),
                    'tmpfs'  => null,
                    default  => '',
                };
                if ($source === null) {
                    continue;
                }
                Native::require(
                    str_starts_with($source, '/') && str_starts_with($mount['Destination'] ?? '', '/'),
                    'Container mount identity unavailable'
                );
                $source = Native::canonical($source);
                Native::require(
                    !Native::beneath($source, $checkout),
                    'Source bind dependency remains; qualify the actual consumer before source removal'
                );
                if (Native::beneath($checkout, $source)) {
                    self::parentMount(
                        $container,
                        rtrim($mount['Destination'], '/').'/'.Native::relative($checkout, $source),
                        $safe
                    );
                }
            }
        }
        [
            $status,
            $output,
            $error
        ] = Native::process(['lsof', '-nP', '-Fpuaftn', '+D', $checkout], $safe, capture: true, timeout: 60);
        Native::require(
            in_array($status, [0, 1], true) && trim($error) === '',
            'Source consumer visibility unavailable'
        );
        if (trim($output) !== '') {
            self::dockerReaders($output, $safe);
        }
    }

    /**
     * Qualifies entries before returning directories that may be opened
     */
    private static function batch(array $paths, string $safe, int $device, int $owner, ?string $retiredSocket): array
    {
        $directories = [];
        foreach ($paths as $path) {
            clearstatcache(true, $path);
            $info = @lstat($path);
            Native::require(is_array($info), 'Cannot inspect source entry: '.self::display($path));
            Native::require($info['dev'] === $device, 'Nested filesystem retained: '.self::display($path));
            Native::require(
                $info['uid'] === $owner,
                'Source filesystem entry has a foreign owner: '.self::display($path)
            );
            $type = $info['mode'] & 0170000;
            Native::require(
                $type !== 0140000 || $path === $retiredSocket,
                'Source socket remains: '.self::display($path)
            );
            if ($type === 0040000) {
                $directories[] = $path;
            }
        }
        if (PHP_OS_FAMILY === 'Darwin' && !self::unprotected($safe, $paths)) {
            foreach ($paths as $path) {
                Native::require(
                    self::unprotected($safe, [$path]),
                    'Source filesystem flags, ACL or unreadable protection; retain source: '.self::display($path)
                );
            }
        }

        return $directories;
    }

    /**
     * Checks native flags and ACLs using escaped records
     */
    private static function unprotected(string $safe, array $paths): bool
    {
        [$status, $flags, $error] = Native::process(['/usr/bin/stat', '-f', '%f', ...$paths], $safe, capture: true);
        if ($status !== 0 || $error !== '' || $flags !== str_repeat("0\n", count($paths))) {
            return false;
        }
        [$status, $listing, $error] = Native::process(['/bin/ls', '-blden', ...$paths], $safe, capture: true);
        if ($status !== 0 || $error !== '' || !str_ends_with($listing, "\n")) {
            return false;
        }
        $lines = explode("\n", substr($listing, 0, -1));
        if (count($lines) !== count($paths)) {
            return false;
        }
        foreach ($lines as $line) {
            if (preg_match('/^[bcdlps-][rwxstST-]{9}@?\s/', $line) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Formats a path for the operator without printing control bytes
     */
    private static function display(string $path): string
    {
        return '"'.addcslashes($path, "\0..\37\177..\377\"\\").'"';
    }

    /**
     * Identifies local volume backing without treating a host bind as native Docker storage
     */
    private static function volumeSource(string $safe, array $mount, array &$volumes): string
    {
        $name = $mount['Name'] ?? '';
        Native::require($name !== '', 'Docker volume mount has no name');
        if (!array_key_exists($name, $volumes)) {
            $items = Native::queryList(['docker', 'volume', 'inspect', $name], $safe);
            $item = $items[0] ?? [];
            Native::require(
                count($items) === 1 && ($item['Name'] ?? null) === $name && ($item['Driver'] ?? null) === 'local',
                'Unknown Docker volume backing; retain candidate path'
            );
            $options = $item['Options'] ?? [];
            Native::require(
                $options === [] || array_intersect(['bind', 'rbind'], explode(',', $options['o'] ?? '')) !== [],
                'Unqualified Docker volume backing; retain candidate path'
            );
            $volumes[$name] = ($options === [] ? $item['Mountpoint'] : $options['device']) ?? '';
        }

        return $volumes[$name];
    }

    /**
     * Checks parent mount consumers without changing the container
     */
    private static function parentMount(array $container, string $target, string $safe): void
    {
        Native::require(
            $container['State']['Running'] === true,
            'Parent source mount requires live consumer qualification'
        );
        $configured = array_intersect_key($container['Config'], array_flip(['WorkingDir', 'Entrypoint', 'Cmd']));
        Native::require(
            !str_contains(Native::json($configured), $target),
            'Container configuration consumes candidate source'
        );
        // Keep the configured identity and return only a disposition, not private process data.
        $script = <<<'SH'
            [ -d /proc/1 ] || exit 2
            for process in /proc/[0-9]*; do
                [ "$process" = "/proc/$$" ] && continue
                [ -d "$process" ] || continue
                [ -r "$process/cmdline" ] && [ -r "$process/maps" ] && [ -r "$process/fd" ] || exit 2
                grep -F -q -- "$1" "$process/cmdline" "$process/maps"
                status=$?
                [ "$status" -eq 0 ] && exit 3
                [ "$status" -eq 1 ] || exit 2
                for descriptor in "$process/cwd" "$process/exe" "$process"/fd/*; do
                    [ -L "$descriptor" ] || continue
                    value=$(readlink "$descriptor") || { [ ! -L "$descriptor" ] && continue; exit 2; }
                    case "$value" in "$1"|"$1"/*) exit 3 ;; esac
                done
            done
            SH;
        [$status] = Native::process(
            ['docker', 'exec', $container['Id'], 'sh', '-c', $script, 'source-consumer-check', $target],
            $safe,
            capture: true,
            timeout: 60
        );
        $id = substr($container['Id'], 0, 12);
        Native::require($status !== 3, 'Parent-mounted container consumes candidate source: '.$id);
        Native::require(
            $status === 0,
            'Parent-mounted container process visibility unavailable with configured identity: '.$id
        );
    }

    /**
     * Qualifies only positively identified Docker read-only sharing handles
     */
    private static function dockerReaders(string $output, string $safe): void
    {
        $records = [];
        $users = [];
        $pid = '';
        $index = null;
        foreach (Native::lines(trim($output)) as $line) {
            $value = substr($line, 1);
            switch ($line[0] ?? '') {
                case 'p':
                    $pid = $value;
                    $index = null;
                    break;
                case 'u':
                    $users[$pid] = $value;
                    break;
                case 'f':
                    $index = count($records);
                    $records[] = ['pid' => $pid, 'fd' => $value];
                    break;
                case 'a':
                case 't':
                    if ($index !== null) {
                        $records[$index][$line[0]] = $value;
                    }
                    break;
            }
        }
        Native::require(
            PHP_OS_FAMILY === 'Darwin' && $records !== [],
            'Source has an active or unknown consumer; retain source'
        );
        $qualified = [];
        foreach ($records as $record) {
            $pid = $record['pid'];
            Native::require(preg_match('/^[0-9]+$/D', $pid) === 1 && ($users[$pid] ?? '') === (string) posix_getuid()
                && ($record['a'] ?? '') === 'r' && in_array($record['t'] ?? '', ['REG', 'DIR'], true)
                && preg_match(
                    '/^\*?[0-9]+$/D',
                    $record['fd']
                ) === 1, 'Source has active/unknown cwd, writer or reader; retain source');
            if (isset($qualified[$pid])) {
                continue;
            }
            $vm = implode('/', [
                '/System/Library/Frameworks/Virtualization.framework/Versions/A',
                'XPCServices/com.apple.Virtualization.VirtualMachine.xpc/Contents/MacOS',
                'com.apple.Virtualization.VirtualMachine'
            ]);
            Native::require(
                Native::text(['ps', '-p', $pid, '-o', 'comm='], $safe) === $vm,
                'Source reader is not qualified Docker file sharing'
            );
            $account = posix_getpwuid(posix_getuid());
            Native::require(is_array($account), 'Native account visibility unavailable');
            $disk = $account['dir'].'/Library/Containers/com.docker.docker/Data/vms/0/data/Docker.raw';
            Native::require(
                is_file($disk) && in_array(
                    'n'.$disk,
                    Native::lines(Native::text(['lsof', '-nP', '-p', $pid, '-Fn'], $safe)),
                    true
                ),
                'Virtualization reader lacks actual Docker runtime backing evidence'
            );
            $qualified[$pid] = true;
        }
    }
}
