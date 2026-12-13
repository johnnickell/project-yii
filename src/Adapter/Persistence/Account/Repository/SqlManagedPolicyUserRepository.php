<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account\Repository;

use App\Adapter\Persistence\Account\AccountSql;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSession;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Domain\Repository\Pagination;
use Fight\Common\Domain\Repository\ResultSet;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;

/**
 * Class SqlManagedPolicyUserRepository
 *
 * Private planner dependency: authoritative Role references before User workflows are composed.
 */
readonly class SqlManagedPolicyUserRepository implements UserRepository
{
    /**
     * Constructs SqlManagedPolicyUserRepository
     */
    public function __construct(protected AccountSql $sql)
    {
    }

    /** @inheritDoc */
    public function hasRoleAssignment(RoleId $roleId): bool
    {
        return $this->sql->hasReference('account_user_role', 'role_id', $roleId->toString());
    }

    /** @inheritDoc */
    public function getByEmail(EmailAddress $email): ?User
    {
        $this->unavailable();
    }

    /** @inheritDoc */
    public function getById(UserId $id): ?User
    {
        $this->unavailable();
    }

    /** @inheritDoc */
    public function validateRecoveryAuthority(User $expected): bool
    {
        $this->unavailable();
    }

    /** @inheritDoc */
    public function replaceAuthenticationAuthority(User $expected, User $replacement): bool
    {
        $this->unavailable();
    }

    /** @inheritDoc */
    public function replaceAuthenticationAuthorityAndAddRefreshSession(
        User $expected,
        User $replacement,
        RefreshSession $refreshSession
    ): bool {
        $this->unavailable();
    }

    /** @inheritDoc */
    public function validateRoleAssignmentReference(RoleId $roleId): bool
    {
        $this->unavailable();
    }

    /** @inheritDoc */
    public function replaceRoleAssignments(User $expected, User $replacement): bool
    {
        $this->unavailable();
    }

    /** @inheritDoc */
    public function replaceEmailChangeReservation(User $expected, User $replacement): bool
    {
        $this->unavailable();
    }

    /** @inheritDoc */
    public function replaceEmailChangeConfirmation(User $expected, User $replacement): bool
    {
        $this->unavailable();
    }

    /** @inheritDoc */
    public function replacePendingInvitationEmail(User $expected, User $replacement): bool
    {
        $this->unavailable();
    }

    /** @inheritDoc */
    public function replacePendingRegistration(User $expected, User $replacement): bool
    {
        $this->unavailable();
    }

    /** @inheritDoc */
    public function replaceLifecycleState(User $expected, User $replacement): bool
    {
        $this->unavailable();
    }

    /** @inheritDoc */
    public function getAll(Pagination $pagination): ResultSet
    {
        $this->unavailable();
    }

    /** @inheritDoc */
    public function add(User $user): void
    {
        $this->unavailable();
    }

    /** @inheritDoc */
    public function addWithRoleAssignments(User $user, array $expectedRoles): bool
    {
        $this->unavailable();
    }

    /**
     * Rejects every User operation outside the planner's reference read
     */
    private function unavailable(): never
    {
        throw new LogicException('User operations are not configured.');
    }
}
