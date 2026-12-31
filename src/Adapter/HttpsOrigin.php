<?php

declare(strict_types=1);

namespace App\Adapter;

/**
 * Class HttpsOrigin
 *
 * The configured direct HTTPS origin shared by web admission and generated links.
 */
final class HttpsOrigin
{
    /**
     * Checks for an explicit origin, with no path, credentials or carried URL parameters
     *
     * @phpstan-assert-if-true string $origin
     */
    public static function isValid(string|false $origin): bool
    {
        return $origin !== false
            && preg_match('/\Ahttps:\/\/[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?(?::[1-9][0-9]{0,4})?\z/D', $origin) === 1;
    }
}
