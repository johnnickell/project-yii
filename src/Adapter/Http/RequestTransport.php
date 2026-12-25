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
     * @phpstan-param array<array-key, mixed>|null $identity
     * @phpstan-param Closure(string): (list<string>|false) $resolveRelay
     */
    public static function isSecure(array $server, ?array $identity, Closure $resolveRelay): bool
    {
        if (in_array($server['HTTPS'] ?? null, ['on', '1'], true)) {
            return true;
        }

        $host = $identity['host'] ?? null;
        $peer = $identity['relay_ip'] ?? null;
        $dns = $identity['relay_dns'] ?? null;

        // Nginx passes the TCP peer as REMOTE_ADDR. The final dot disables DNS suffix search.
        return is_string($host) && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            && is_string($peer) && filter_var($peer, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            && is_string($dns) && preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/iD', $dns) === 1
            && ($server['HTTP_HOST'] ?? null) === $host
            && ($server['REMOTE_ADDR'] ?? null) === $peer
            && $resolveRelay($dns.'.') === [$peer];
    }
}
