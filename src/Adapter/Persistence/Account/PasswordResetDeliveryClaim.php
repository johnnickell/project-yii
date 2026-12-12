<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryClaimToken;

/**
 * Class PasswordResetDeliveryClaim
 *
 * Transfers the worker's written token to the mail provider, which must recheck the committed claim.
 */
final class PasswordResetDeliveryClaim
{
    private ?CredentialDeliveryClaimToken $writtenClaim = null;

    /**
     * Records the token written by the last replacement on this repository
     */
    public function record(?CredentialDeliveryClaimToken $token): void
    {
        $this->writtenClaim = $token;
    }

    /**
     * Returns and clears the token so a second delivery cannot reuse it
     *
     * @phpstan-impure
     */
    public function take(): ?CredentialDeliveryClaimToken
    {
        $token = $this->writtenClaim;
        $this->writtenClaim = null;

        return $token;
    }
}
