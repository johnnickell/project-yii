<?php

declare(strict_types=1);

namespace YiiTooling;

/**
 * Class Arguments
 */
final class Arguments
{
    /**
     * Finds the action without mistaking a leading option's operand for the action
     */
    public static function actionIndex(array $args, array $values, array $flags = []): int
    {
        $index = 0;
        while (isset($args[$index])) {
            if ($args[$index] === '--') {
                return $index + 1;
            }
            [$option, $value] = array_pad(explode('=', $args[$index], 2), 2, null);
            if (!str_starts_with($option, '--')) {
                break;
            }
            $name = substr($option, 2);
            if (in_array($name, $values, true)) {
                $index += $value === null ? 2 : 1;
            } elseif ($value === null && in_array($name, $flags, true)) {
                ++$index;
            } else {
                break;
            }
        }

        return $index;
    }

    /**
     * Parses wrapper options, preserving the order of native arguments and their separator
     */
    public static function options(array $args, array $values, array $flags = [], bool $passthrough = false): array
    {
        $options = [];
        $rest = [];
        while ($args !== []) {
            $argument = array_shift($args);
            if ($argument === '--') {
                if ($passthrough && $rest !== []) {
                    $rest[] = $argument;
                }

                return [$options, [...$rest, ...$args]];
            }
            if (!$passthrough && in_array($argument, ['--help', '-h'], true)) {
                return [['help' => true], []];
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
            Native::require($passthrough || !str_starts_with($argument, '-'), 'Unexpected option: '.$argument);
            $rest[] = $argument;
        }

        return [$options, $rest];
    }
}
