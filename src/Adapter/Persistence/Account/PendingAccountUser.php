<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

use DateTimeImmutable;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Domain\Value\Internet\EmailAddress;

/**
 * Class PendingAccountUser
 *
 * Hydrates the only User state this slice persists.
 */
final class PendingAccountUser extends User
{
    /**
     * Restores a reserved pending User and its authoritative Role references
     *
     * @phpstan-param list<RoleId> $roles
     */
    public static function hydrate(
        UserId $id,
        EmailAddress $email,
        DateTimeImmutable $created,
        DateTimeImmutable $updated,
        array $roles,
        int $revision
    ): self {
        return new self(
            $id,
            $email,
            UserState::PENDING_ACTIVATION,
            $created,
            $updated,
            roleIds: $roles,
            authorizationAssignmentRevision: $revision
        );
    }
}
