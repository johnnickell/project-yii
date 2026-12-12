<?php

declare(strict_types=1);

namespace App\Adapter\Account;

/**
 * Class AccountOrigin
 *
 * The configured direct HTTPS origin shared by web admission and invitation links.
 */
final class AccountOrigin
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
