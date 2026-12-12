<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

use DateTimeImmutable;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrant;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrantId;
use Fight\AccessControl\Domain\AccessControl\User\RecoveryAuthority;
use Fight\AccessControl\Domain\AccessControl\User\UserId;

/**
 * Class StoredPasswordResetGrant
 */
final class StoredPasswordResetGrant extends PasswordResetGrant
{
    /**
     * Restores one generation including its original issuing authority
     *
     * @param array<string, mixed> $row
     */
    public static function restore(array $row): self
    {
        $user = UserId::fromString((string) $row['user_id']);
        $expiry = new DateTimeImmutable((string) $row['expires_at']);

        return new self(
            PasswordResetGrantId::fromString((string) $row['id']),
            $user,
            (string) $row['credential_hash'],
            $expiry,
            StoredPasswordResetDelivery::restore($row, $user, $expiry),
            new RecoveryAuthority((int) $row['authentication_version'], (int) $row['canonical_email_revision']),
            $row['consumed_at'] === null ? null : new DateTimeImmutable((string) $row['consumed_at']),
            $row['revoked_at'] === null ? null : new DateTimeImmutable((string) $row['revoked_at']),
            (int) $row['revision']
        );
    }
}
