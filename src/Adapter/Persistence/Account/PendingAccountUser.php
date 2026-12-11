<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

use DateTimeImmutable;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\User\PasswordHash;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Domain\Value\Internet\EmailAddress;

/**
 * Class PendingAccountUser
 *
 * Hydrates the User states stored by the account adapter.
 */
final class PendingAccountUser extends User
{
    /**
     * Restores User authority and its Role references
     *
     * @phpstan-param list<RoleId> $roles
     */
    public static function hydrate(
        UserId $id,
        EmailAddress $email,
        DateTimeImmutable $created,
        DateTimeImmutable $updated,
        array $roles,
        int $revision,
        UserState $state,
        ?PasswordHash $passwordHash,
        int $authenticationVersion,
        int $authenticationRevision
    ): self {
        return new self(
            $id,
            $email,
            $state,
            $created,
            $updated,
            $passwordHash,
            $authenticationVersion,
            $authenticationRevision,
            roleIds: $roles,
            authorizationAssignmentRevision: $revision
        );
    }
}
