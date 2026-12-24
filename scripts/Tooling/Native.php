<?php

declare(strict_types=1);

namespace YiiTooling;

use RuntimeException;

/**
 * Class Native
 *
 * Runs local commands and handles private files without application dependencies
 */
final class Native
{
    /**
     * Enforces a native operation prerequisite
     *
     * @phpstan-assert true $condition
     */
    public static function require(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    /**
     * Runs a native command without shell expansion or disclosing captured diagnostics
     *
     * @phpstan-param list<string> $args
     * @phpstan-param array<string,string>|null $env
     * @return array{int, string, string}
     */
    public static function process(
        array $args,
        string $cwd,
        ?array $env = null,
        bool $capture = false,
        ?string $input = null,
        ?int $timeout = 1800
    ): array {
        $descriptors = [STDIN, STDOUT, STDERR];
        if ($input !== null) {
            $descriptors[0] = tmpfile();
            self::require(is_resource($descriptors[0]) && fwrite(
                $descriptors[0],
                $input
            ) === strlen($input), 'Cannot stage command input');
            rewind($descriptors[0]);
        }
        if ($capture) {
            // Files avoid pipe backpressure when a child writes both streams.
            $descriptors[1] = tmpfile();
            $descriptors[2] = tmpfile();
            self::require(
                is_resource($descriptors[1]) && is_resource($descriptors[2]),
                'Cannot capture native command output'
            );
        }
        try {
            $process = @proc_open($args, $descriptors, $pipes, $cwd, $env);
            self::require(is_resource($process), 'Cannot start native command: '.$args[0]);
            $status = null;
            if ($timeout !== null) {
                $deadline = hrtime(true) + $timeout * 1_000_000_000;
                while (($status = proc_get_status($process))['running']) {
                    if (hrtime(true) >= $deadline) {
                        proc_terminate($process, 9);
                        proc_close($process);
                        throw new RuntimeException('Native command timed out: '.implode(' ', array_slice($args, 0, 3)));
                    }
                    usleep(1_000);
                }
            }
            $exit = proc_close($process);
            if ($status !== null && $status['exitcode'] >= 0) {
                $exit = $status['exitcode'];
            } elseif ($status !== null && $status['signaled']) {
                $exit = 128 + $status['termsig'];
            } elseif ($exit < 0) {
                $exit = 1;
            }
            if (!$capture) {
                return [$exit, '', ''];
            }
            rewind($descriptors[1]);
            rewind($descriptors[2]);

            $output = stream_get_contents($descriptors[1]);
            $error = stream_get_contents($descriptors[2]);
            self::require(is_string($output) && is_string($error), 'Cannot read captured command output');

            return [$exit, $output, $error];
        } finally {
            foreach ($descriptors as $index => $stream) {
                if ($stream !== [STDIN, STDOUT, STDERR][$index]) {
                    fclose($stream);
                }
            }
        }
    }

    /**
     * Reads a required file without printing its contents on failure
     */
    public static function read(string $path): string
    {
        $content = @file_get_contents($path);
        self::require(is_string($content), 'Cannot read '.$path);

        return $content;
    }

    /**
     * Checks for a filesystem entry including a dangling link
     */
    public static function exists(string $path): bool
    {
        clearstatcache(true, $path);

        return file_exists($path) || is_link($path);
    }

    /**
     * Checks path containment with component boundaries
     */
    public static function beneath(string $path, string $parent): bool
    {
        return $path === $parent || str_starts_with($path, rtrim($parent, '/').'/');
    }

    /**
     * Resolves a path through its deepest existing ancestor
     */
    public static function canonical(string $path, int $links = 0): string
    {
        self::require($links <= 40, 'Cyclic path alias');
        clearstatcache(true, $path);
        $existing = realpath($path);
        if ($existing !== false) {
            return $existing;
        }
        $parent = dirname($path);
        if (is_link($path)) {
            $target = readlink($path);
            self::require(is_string($target), 'Cannot read path alias: '.$path);

            return self::canonical(str_starts_with($target, '/') ? $target : $parent.'/'.$target, $links + 1);
        }
        if ($parent === $path || $parent === '.') {
            return $path;
        }
        $name = basename($path);
        $parent = self::canonical($parent, $links);

        return match ($name) {
            '.' => $parent,
            '..' => dirname($parent),
            default => rtrim($parent, '/').'/'.$name,
        };
    }

    /**
     * Computes a relative link between two absolute paths
     */
    public static function relative(string $path, string $directory): string
    {
        $path = trim($path, '/');
        $directory = trim($directory, '/');
        $to = $path === '' ? [] : explode('/', $path);
        $from = $directory === '' ? [] : explode('/', $directory);
        while ($to !== [] && $from !== [] && $to[0] === $from[0]) {
            array_shift($to);
            array_shift($from);
        }

        return $from === [] && $to === [] ? '.' : implode('/', [...array_fill(0, count($from), '..'), ...$to]);
    }
}
