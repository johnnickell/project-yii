<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

use DateTimeImmutable;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use UnexpectedValueException;

/**
 * Class StoredRefreshSession
 */
final class StoredRefreshSession extends RefreshSession
{
    /**
     * Restores the session and ordered digest history from one authoritative read
     *
     * @param array<string, mixed> $row
     */
    public static function restore(array $row): self
    {
        $digests = json_decode((string) $row['digests'], true, flags: JSON_THROW_ON_ERROR);
        $activity = new DateTimeImmutable((string) $row['activity_at']);
        $revoked = $row['revoked'] === true;
        $revision = (int) $row['revision'];
        if (!is_array($digests) || !array_is_list($digests) || count($digests) !== $revision + 1 - (int) $revoked) {
            throw new UnexpectedValueException('The session digest history does not match its revision.');
        }

        $current = array_pop($digests);
        if (!is_string($current)) {
            throw new UnexpectedValueException('The session has no current credential digest.');
        }

        return new self(
            RefreshSessionId::fromString((string) $row['id']),
            UserId::fromString((string) $row['user_id']),
            $current,
            $digests,
            new DateTimeImmutable((string) $row['created_at']),
            $activity,
            $digests === [] ? null : $activity,
            new DateTimeImmutable((string) $row['idle_expires_at']),
            new DateTimeImmutable((string) $row['absolute_expires_at']),
            (int) $row['authentication_version'],
            $row['remembered'] === true,
            $revision,
            $revoked
        );
    }
}
