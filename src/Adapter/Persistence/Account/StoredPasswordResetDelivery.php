<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

use DateTimeImmutable;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryClaimToken;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryFailure;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\EncryptedCredentialMaterial;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetDelivery;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetDeliveryId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Domain\Value\Internet\EmailAddress;

/**
 * Class StoredPasswordResetDelivery
 */
final class StoredPasswordResetDelivery extends PasswordResetDelivery
{
    /**
     * Restores the complete delivery state without creating new authority
     *
     * @param array<string, mixed> $row
     */
    public static function restore(array $row, UserId $user, DateTimeImmutable $expiry): self
    {
        $token = $row['claim_token'];

        return new self(
            PasswordResetDeliveryId::fromString((string) $row['delivery_id']),
            $user,
            EmailAddress::fromString((string) $row['email']),
            $row['ciphertext'] === null ? null : EncryptedCredentialMaterial::fromString((string) $row['ciphertext']),
            $expiry,
            new DateTimeImmutable((string) $row['due_at']),
            CredentialDeliveryStatus::from((string) $row['status']),
            $token === null ? null : CredentialDeliveryClaimToken::fromString((string) $token),
            self::instant($row['claimed_at']),
            self::instant($row['lease_until']),
            (int) $row['attempts'],
            self::instant($row['last_attempt_at']),
            self::instant($row['last_outcome_at']),
            $row['last_failure'] === null ? null : CredentialDeliveryFailure::from((string) $row['last_failure'])
        );
    }

    /**
     * Returns the optional persisted timestamp
     */
    private static function instant(mixed $value): ?DateTimeImmutable
    {
        return $value === null ? null : new DateTimeImmutable((string) $value);
    }
}
