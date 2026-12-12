<?php

declare(strict_types=1);

namespace App\Adapter\Account;

use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\Service\PasswordResetCredentialGenerator;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetCredential;

/**
 * Class RandomPasswordResetCredentials
 */
final readonly class RandomPasswordResetCredentials implements PasswordResetCredentialGenerator
{
    /** @inheritDoc */
    public function generate(): PasswordResetCredential
    {
        return PasswordResetCredential::fromString(bin2hex(random_bytes(32)));
    }
}
