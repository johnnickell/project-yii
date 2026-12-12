<?php

declare(strict_types=1);

namespace App\Adapter\Account;

use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\RefreshCredentialGenerator;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;
use Override;

/**
 * Class RandomRefreshCredentials
 */
final readonly class RandomRefreshCredentials implements RefreshCredentialGenerator
{
    /** @inheritDoc */
    #[Override]
    public function generate(): RefreshCredential
    {
        return RefreshCredential::fromString(bin2hex(random_bytes(32)));
    }
}
