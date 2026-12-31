<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

use DateTimeImmutable;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use UnexpectedValueException;

/**
 * Class StoredInvitationGrant
 */
final class StoredInvitationGrant extends ActivationGrant
{
    /**
     * Restores the original invitation authority and its exact committed generation
     *
     * @param array<string, mixed> $row
     */
    public static function restore(array $row): self
    {
        if (!is_bool($row['bootstrap'] ?? null)) {
            throw new UnexpectedValueException('Missing or invalid bootstrap marker.');
        }

        $user = UserId::fromString((string) $row['user_id']);
        $expiry = new DateTimeImmutable((string) $row['expires_at']);

        return new self(
            ActivationOrigin::from((string) $row['origin']),
            ActivationGrantId::fromString((string) $row['id']),
            $user,
            (string) $row['credential_hash'],
            $expiry,
            StoredInvitationDelivery::restore($row, $user, $expiry),
            consumedAt: isset($row['consumed_at']) ? new DateTimeImmutable((string) $row['consumed_at']) : null,
            revokedAt: isset($row['revoked_at']) ? new DateTimeImmutable((string) $row['revoked_at']) : null,
            revision: (int) $row['revision'],
            bootstrap: $row['bootstrap']
        );
    }
}
