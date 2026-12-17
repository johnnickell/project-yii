<?php

declare(strict_types=1);

namespace YiiTooling;

use Closure;
use JsonException;
use RuntimeException;

/**
 * Class BuildCache
 */
final readonly class BuildCache
{
    private const int SCHEMA = 4;

    private array $config;

    /**
     * Constructs BuildCache
     */
    public function __construct(private string $root)
    {
        $this->config = Runtime::configuration($root);
    }

    /**
     * Runs validation, execution and receipt publication under the checkout lock
     */
    public function run(array $args): int
    {
        Native::require(
            array_diff($args, ['--force', ...($this->config['build_options'] ?? [])]) === [],
            'Usage: ./bin/build [--force]'
        );
        $entries = Runtime::registrations($this->root);
        Native::require(
            in_array($this->root, array_column($entries, 'path'), true),
            'Build checkout is not registered'
        );
        $base = $entries[0]['path'];
        $evidenceRoot = $base.'/.runs/build/gates/'.hash('sha256', $this->root);
        $cache = $this->root.'/var/build.json';
        $legacy = $this->root.'/var/build.lock';
        $lockPath = $evidenceRoot.'/build.lock';
        foreach ([$cache, $legacy, $lockPath, $evidenceRoot.'/runs'] as $path) {
            Native::require(
                Native::canonical($path) === $path && !is_link($path),
                'Refusing aliased build state: '.$path
            );
        }
        Native::require(!Native::exists($cache) || is_file($cache), 'Invalid build pointer: '.$cache);
        Native::mkdir($evidenceRoot);
        $lock = self::lock($lockPath, true);
        $oldLock = null;
        try {
            // Protect already-started local gates without moving or creating their legacy locks.
            if (Native::exists($legacy)) {
                $oldLock = self::lock($legacy, false);
            }
            $force = in_array('--force', $args, true);
            if ($force) {
                self::invalidate($cache);
            }

            return $this->verify($cache, $evidenceRoot.'/runs', $force);
        } finally {
            if ($oldLock !== null) {
                fclose($oldLock);
            }
            fclose($lock);
        }
    }

    /**
     * Acquires the original inode without truncating or replacing another owner's lock
     *
     * @return resource
     */
    private static function lock(string $path, bool $create)
    {
        $lock = false;
        if ($create) {
            // An interruption after exclusive creation must leave a private inode.
            $previousMask = umask(0077);
            try {
                $lock = @fopen($path, 'xb');
            } finally {
                umask($previousMask);
            }
        }
        if (!is_resource($lock)) {
            Native::require(is_file($path) && !is_link($path), 'Invalid build lock: '.$path);
            $lock = @fopen($path, 'rb');
        }
        Native::require(is_resource($lock), 'Cannot open build lock: '.$path);
        $opened = fstat($lock);
        clearstatcache(true, $path);
        $current = lstat($path);
        Native::require(
            is_array($opened) && is_array($current) && ($current['mode'] & 0170000) === 0100000
                && $current['nlink'] === 1 && $current['uid'] === posix_getuid()
                && (!$create || ($current['mode'] & 0077) === 0)
                && $opened['dev'] === $current['dev'] && $opened['ino'] === $current['ino'],
            'Unqualified build lock: '.$path
        );
        Native::require(flock($lock, LOCK_EX | LOCK_NB), 'Another build holds this checkout lock: '.$path);

        return $lock;
    }

    /**
     * Computes deterministic hashes for file and directory records
     */
    private static function digest(array $value): string
    {
        // Paths and symlink contents are bytes, not necessarily UTF-8.
        return hash('sha256', serialize($value));
    }

    /**
     * Computes a tree fingerprint from bytes, modes and resolved symlink contents
     */
    private static function tree(string $path, ?Closure $skip = null, array $seen = []): string
    {
        clearstatcache(true, $path);
        $info = @lstat($path);
        Native::require(is_array($info), 'Input missing or unreadable: '.$path);
        Native::require(!isset($seen[$path]), 'Cyclic input link: '.$path);
        $seen[$path] = true;
        $mode = $info['mode'] & 07777;
        switch ($info['mode'] & 0170000) {
            case 0120000:
                $target = realpath($path);
                $link = readlink($path);
                Native::require($target !== false && $link !== false, 'Cannot resolve input link: '.$path);

                return self::digest(['link', $mode, $link, self::tree($target, seen: $seen)]);
            case 0040000:
                $names = @scandir($path);
                Native::require(is_array($names), 'Cannot enumerate input directory: '.$path);
                sort($names, SORT_STRING);
                $children = [];
                foreach ($names as $name) {
                    $child = $path.'/'.$name;
                    if ($name !== '.' && $name !== '..' && ($skip === null || !$skip($child))) {
                        $children[] = [$name, self::tree($child, $skip, $seen)];
                    }
                }

                return self::digest(['directory', $mode, $children]);
            case 0100000:
                $hash = @hash_file('sha256', $path);
                Native::require(is_string($hash), 'Cannot read input file: '.$path);

                return self::digest(['file', $mode, $hash]);
            default:
                throw new RuntimeException('Special input file disables caching: '.$path);
        }
    }

    /**
     * Removes only the checkout's cache pointer, never original evidence
     */
    private static function invalidate(string $path): void
    {
        Native::require(!Native::exists($path) || unlink($path), 'Cannot invalidate build pointer');
    }

    /**
     * Computes the source, instructions and installed dependencies fingerprint
     */
    private function source(): string
    {
        $excluded = [
            '.git', '.runs', 'var', '.idea', '.vscode', '.DS_Store', 'graphify-out',
            '__pycache__', '.phpcs-cache', '.phpunit.cache', '.phpunit.result.cache',
            ...($this->config['outputs'] ?? [])
        ];
        $skip = function (string $path) use ($excluded): bool {
            $relative = substr($path, strlen($this->root) + 1);
            $parts = explode('/', $relative);
            $name = basename($path);
            if (
                in_array($parts[0], $excluded, true) || in_array($relative, $this->config['outputs'] ?? [], true)
                || in_array($name, ['.DS_Store', '__pycache__'], true)
                || in_array($relative, ['client/node_modules/.cache', 'client/node_modules/.vite-temp'], true)
            ) {
                return true;
            }

            return $parts[0] === 'planning' && is_file($path) && !is_link($path) && str_ends_with($name, '.md')
                && !in_array($name, ['CONVENTIONS.md', 'AGENTS.md', 'CLAUDE.md', 'SKILL.md'], true)
                && !str_ends_with($name, '_TEMPLATE.md') && array_intersect(['agents', 'adr'], $parts) === [];
        };
        Native::require(is_file($this->root.'/vendor/autoload.php'), 'Installed dependencies are missing');
        [
            $status,
            $output
        ] = Native::process(
            ['git', 'ls-files', '-z', '--', 'var', ...($this->config['outputs'] ?? [])],
            $this->root,
            capture: true
        );
        Native::require($status === 0, 'Tracked runtime source inventory unavailable');
        $tracked = [];
        foreach (explode("\0", $output) as $name) {
            if ($name !== '') {
                $tracked[$name] = self::tree($this->root.'/'.$name);
            }
        }
        ksort($tracked, SORT_STRING);

        return self::digest([self::tree($this->root, $skip), $tracked]);
    }

    /**
     * Computes fingerprints for the expected generated outputs
     */
    private function artifacts(): array
    {
        $artifacts = [];
        foreach ($this->config['outputs'] ?? [] as $name) {
            $artifacts[$name] = self::tree($this->root.'/'.$name);
        }

        return $artifacts;
    }

    /**
     * Qualifies unchanged inputs, artifacts and original successful evidence
     */
    private function receipt(string $cache, string $evidenceRoot, string $source, string $planning): string
    {
        $pointer = json_decode(Native::read($cache), true, flags: JSON_THROW_ON_ERROR);
        Native::require(
            is_array($pointer)
                && ($pointer['schema'] ?? null) === self::SCHEMA
                && is_string($pointer['receipt'] ?? null),
            'Invalid original receipt or old cache format'
        );
        $receipt = $evidenceRoot.'/'.$pointer['receipt'];
        $log = dirname($receipt).'/build.log';
        Native::require(
            preg_match('~^[0-9a-f]{32}/receipt\\.json$~D', $pointer['receipt']) === 1
                && realpath($receipt) === $receipt && is_file($receipt) && realpath($log) === $log && is_file($log),
            'Invalid receipt or log path'
        );
        $evidence = json_decode(Native::read($receipt), true, flags: JSON_THROW_ON_ERROR);
        Native::require(is_array($evidence)
            && ($evidence['schema'] ?? null) === self::SCHEMA
            && ($evidence['checkout'] ?? null) === $this->root
            && ($evidence['exit'] ?? null) === 0
            && ($evidence['verification_exit'] ?? null) === 0
            && ($evidence['cacheable'] ?? false) === true, 'Invalid original receipt');
        Native::require(($pointer['receipt_sha256'] ?? null) === self::tree($receipt), 'Original receipt changed');
        Native::require(($evidence['source'] ?? null) === $source, 'Source/dependencies/instructions changed');
        Native::require(
            ($evidence['outputs'] ?? null) === $this->artifacts(),
            'Generated artifacts changed or missing'
        );
        Native::require(
            ($evidence['log_sha256'] ?? null) === self::tree($log),
            'Original evidence changed'
        );
        Native::require($source === $this->source(), 'Inputs changed during reuse checks');
        Native::require($planning === self::tree($this->root.'/planning'), 'Planning changed during reuse checks');

        return $receipt;
    }

    /**
     * Reports unavailable inputs without preventing a full gate
     */
    private function sourceOrMiss(string $message): ?string
    {
        try {
            return $this->source();
        } catch (RuntimeException $error) {
            echo $message.$error->getMessage()."\n";

            return null;
        }
    }

    /**
     * Runs the full gate while saving both output streams
     */
    private function gate(string $logPath): int
    {
        $log = fopen($logPath, 'xb');
        Native::require(is_resource($log), 'Cannot save gate log');
        Native::require(chmod($logPath, 0600), 'Cannot protect gate log');
        $process = proc_open($this->config['gate'], [STDIN, ['pipe', 'w'], ['redirect', 1]], $pipes, $this->root);
        Native::require(is_resource($process), 'Cannot start the full gate');
        try {
            while (($chunk = fread($pipes[1], 8192)) !== false && $chunk !== '') {
                fwrite(STDOUT, $chunk);
                Native::require(fwrite($log, $chunk) === strlen($chunk), 'Cannot save full gate output');
            }
            Native::require($chunk !== false && feof($pipes[1]) && fflush($log), 'Cannot save full gate output');
        } finally {
            fclose($pipes[1]);
            $status = proc_close($process);
            fclose($log);
        }

        return $status < 0 ? 1 : $status;
    }

    /**
     * Validates planning before deciding whether to run the application gate
     */
    private function verify(string $cache, string $evidenceRoot, bool $force): int
    {
        $planning = self::tree($this->root.'/planning');
        Native::run([$this->root.'/bin/planning-check'], $this->root);
        Native::require($planning === self::tree($this->root.'/planning'), 'Planning changed during validation');
        $rebuild = 'Run ./bin/up in the primary checkout or ./bin/up --worktree "$PWD" in a linked checkout.';
        try {
            $php = Native::text([$this->root.'/bin/exec', 'php', '-r', 'echo PHP_VERSION;'], $this->root);
        } catch (RuntimeException $error) {
            $unavailable = 'Cannot check PHP in the running Compose app. Make sure Docker is running.';
            $install = './bin/composer install --no-interaction --prefer-dist --no-progress';
            throw new RuntimeException(
                "$unavailable $rebuild If dependencies are missing, run $install before retrying ./bin/build.",
                previous: $error
            );
        }
        Native::require(
            preg_match('/^8\.5\.\d+$/D', $php) === 1 && version_compare($php, '8.5.14', '>='),
            "Build requires PHP 8.5.14 or a later stable 8.5 patch in the running app (found $php). $rebuild"
        );
        echo "Running app PHP: $php\n";
        $source = $this->sourceOrMiss('Build cache unavailable; executing full gate: ');
        $reason = $force ? 'Explicit --force' : 'No qualifying successful receipt';
        if (is_file($cache) && !$force && $source !== null) {
            try {
                $receipt = $this->receipt($cache, $evidenceRoot, $source, $planning);
                echo 'Planning validated freshly. Application gate reused: '.$receipt."\n";

                return 0;
            } catch (RuntimeException | JsonException $error) {
                $reason = $error->getMessage();
            }
        }
        self::invalidate($cache);
        echo 'Build cache miss: '.$reason."\n";
        if (!empty($this->config['build_prepare'])) {
            Native::run($this->config['build_prepare'], $this->root);
            $source = $this->sourceOrMiss('Build cache unavailable after preparation: ');
        }
        Native::mkdir($evidenceRoot);
        $run = $evidenceRoot.'/'.bin2hex(random_bytes(16));
        Native::require(mkdir($run, 0700), 'Cannot reserve unique build evidence directory');
        $receipt = $run.'/receipt.json';
        $log = $run.'/build.log';
        $evidence = [
            'schema'     => self::SCHEMA,
            'checkout'   => $this->root,
            'head'       => Native::text(['git', 'rev-parse', 'HEAD'], $this->root),
            'command'    => $this->config['gate'],
            'started'    => microtime(true),
            'exit'       => null,
            'cache_miss' => $reason
        ];
        Native::writePrivate($receipt, Native::json($evidence, JSON_PRETTY_PRINT)."\n");
        echo 'Build attempt: '.$run."\n";
        $status = $this->gate($log);
        $evidence['exit'] = $status;
        $evidence['finished'] = microtime(true);
        $cacheable = $status === 0 && $source !== null;
        if ($cacheable) {
            try {
                Native::require(
                    $source === $this->source(),
                    'Build inputs changed during execution; no cache published'
                );
                Native::require(
                    $planning === self::tree($this->root.'/planning'),
                    'Planning changed during execution; no cache published'
                );
                $evidence['source'] = $source;
                $evidence['outputs'] = $this->artifacts();
                $evidence['log_sha256'] = self::tree($log);
            } catch (RuntimeException $error) {
                $evidence['verification_error'] = $error->getMessage();
                fwrite(STDERR, 'Build verification incomplete: '.$error->getMessage()."\n");
                $status = 1;
                $cacheable = false;
            }
        }
        $evidence['verification_exit'] = $status;
        $evidence['cacheable'] = $cacheable;
        Native::writePrivate($receipt, Native::json($evidence, JSON_PRETTY_PRINT)."\n");
        if ($cacheable) {
            $pointer = [
                'schema'         => self::SCHEMA,
                'receipt'        => basename($run).'/receipt.json',
                'receipt_sha256' => self::tree($receipt)
            ];
            Native::writePrivate($cache, Native::json($pointer)."\n");
        }
        echo 'Build receipt: '.$receipt."\n";

        return $status;
    }
}
