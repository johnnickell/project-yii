<?php

declare(strict_types=1);

namespace YiiTooling;

use Generator;
use stdClass;
use UnexpectedValueException;

const ACCOUNT_OPERATIONS = [
    'account_csrf', 'account_form_schema', 'account_activate', 'account_login', 'account_me', 'account_refresh',
    'account_logout', 'account_password_reset', 'account_password_reset_complete', 'account_password_change'
];

/**
 * Normalizes wire fields without collapsing empty JSON objects into arrays
 */
function wire(mixed $value, object $document, array $references = [], bool $named = false): mixed
{
    if (is_array($value)) {
        return array_map(static fn ($item) => wire($item, $document, $references, $named), $value);
    }
    if (!$value instanceof stdClass) {
        return $value;
    }
    if (!$named && property_exists($value, '$ref')) {
        $reference = $value->{'$ref'};
        if (
            count(get_object_vars($value)) !== 1 || !is_string($reference)
            || !str_starts_with($reference, '#/components/schemas/') || in_array($reference, $references, true)
        ) {
            throw new UnexpectedValueException('Unsupported or cyclic reference');
        }
        $key = substr($reference, strrpos($reference, '/') + 1);

        return wire($document->components->schemas->{$key}, $document, [...$references, $reference]);
    }
    $output = new stdClass();
    foreach ($value as $key => $item) {
        if (!$named && in_array($key, ['description', 'summary', 'title', 'tags'], true)) {
            continue;
        }
        if (!$named && is_array($item) && in_array($key, ['required', 'enum', 'type'], true)) {
            sort($item);
            $output->{$key} = $item;
            continue;
        }
        $output->{$key} = wire($item, $document, $references, !$named && in_array($key, [
            'properties', 'patternProperties', 'headers', 'content', 'responses', 'security'
        ], true));
    }

    return $output;
}

/**
 * Selects the exact ten Yii operations and their corresponding Symfony entries
 */
function operations(object $document, bool $baseline): object
{
    $output = new stdClass();
    foreach ($document->paths as $path => $item) {
        foreach ($item as $method => $operation) {
            if (!in_array($method, ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'], true)) {
                continue;
            }
            $name = $operation->operationId;
            if ($baseline && !in_array($name, ACCOUNT_OPERATIONS, true)) {
                continue;
            }
            if (!is_string($name) || property_exists($output, $name)) {
                throw new UnexpectedValueException('Invalid or duplicate operation ID');
            }
            $output->{$name} = (object) ['path' => $path, 'method' => $method, ...(array) wire($operation, $document)];
        }
    }
    $ids = array_keys(get_object_vars($output));
    if (count($ids) !== count(ACCOUNT_OPERATIONS) || array_diff(ACCOUNT_OPERATIONS, $ids) !== []) {
        throw new UnexpectedValueException('Missing or additional account operations');
    }

    return $output;
}

/**
 * Reports structured differences at the same keys as the retained comparison
 */
function differences(mixed $expected, mixed $actual, string $at): Generator
{
    if ($expected instanceof stdClass && $actual instanceof stdClass) {
        $left = get_object_vars($expected);
        $right = get_object_vars($actual);
        $missing = array_diff_key($left, $right);
        $unexpected = array_diff_key($right, $left);
        foreach (['missing' => $missing, 'unexpected' => $unexpected] as $label => $fields) {
            ksort($fields, SORT_STRING);
            foreach ($fields as $key => $_) {
                yield "$at/$key: $label";
            }
        }
        $common = array_intersect_key($left, $right);
        ksort($common, SORT_STRING);
        foreach ($common as $key => $value) {
            yield from differences($value, $right[$key], "$at/$key");
        }
    } elseif (is_array($expected) && is_array($actual) && count($expected) === count($actual)) {
        foreach ($expected as $key => $value) {
            if (differences($value, $actual[$key], $at)->valid()) {
                yield "$at: value differs";

                return;
            }
        }
    } elseif (
        $expected !== $actual
        && !(
            (is_int($expected) || is_float($expected)) && (is_int($actual) || is_float($actual)) && $expected == $actual
        )
    ) {
        yield "$at: value differs";
    }
}
