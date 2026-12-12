<?php

declare(strict_types=1);

namespace App\Adapter\Http;

use Closure;

/**
 * Class RequestTransport
 */
final class RequestTransport
{
    /**
     * Checks for native TLS or the exact HTTPS origin delivered by the owned preview relay
     *
     * @param array<string, mixed> $server
     *
     * @phpstan-param array<array-key, mixed>|null $preview
     * @phpstan-param Closure(string): (list<string>|false) $resolveRelay
     */
    public static function isSecure(array $server, ?array $preview, Closure $resolveRelay): bool
    {
        if (in_array($server['HTTPS'] ?? null, ['on', '1'], true)) {
            return true;
        }

        // Nginx passes the TCP peer as REMOTE_ADDR. HTTP forwarding headers are never authority.
        return isset($preview['host'], $preview['peer'], $preview['alias'])
            && is_string($preview['alias'])
            && ($server['HTTP_HOST'] ?? null) === $preview['host']
            && ($server['REMOTE_ADDR'] ?? null) === $preview['peer']
            && $resolveRelay($preview['alias']) === [$preview['peer']];
    }
}
