<?php

declare(strict_types=1);

namespace YiiTooling;

/**
 * Class Arguments
 */
final class Arguments
{
    /**
     * Parses wrapper options without taking arguments away from a delegated native command
     */
    public static function options(array $args, array $values, array $flags = [], bool $passthrough = false): array
    {
        $options = [];
        $rest = [];
        while ($args !== []) {
            $argument = array_shift($args);
            if ($argument === '--') {
                return [$options, [...$rest, ...$args]];
            }
            [$option, $value] = array_pad(explode('=', $argument, 2), 2, null);
            if (str_starts_with($option, '--')) {
                $name = substr($option, 2);
                if (in_array($name, $values, true)) {
                    $value ??= array_shift($args);
                    Native::require(
                        $value !== null && $value !== '' && !str_starts_with($value, '--'),
                        'Expected a value for '.$option
                    );
                    $options[$name] = $value;
                    continue;
                }
                if ($value === null && in_array($name, $flags, true)) {
                    $options[$name] = true;
                    continue;
                }
            }
            if ($passthrough) {
                return [$options, [$argument, ...$args]];
            }
            Native::require(!str_starts_with($argument, '-'), 'Unexpected option: '.$argument);
            $rest[] = $argument;
        }

        return [$options, $rest];
    }
}
