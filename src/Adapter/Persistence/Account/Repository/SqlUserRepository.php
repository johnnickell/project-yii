<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account\Repository;

use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\PendingAccountUser;
use DateTimeImmutable;
use DateTimeZone;
use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\Service\PasswordResetRevocationService;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSession;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\User\Exception\DuplicateEmailException;
use Fight\AccessControl\Domain\AccessControl\User\PasswordHash;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;

/**
 * Class SqlUserRepository
 *
 * Persists bootstrap Role assignments and guarded activation or sign-in authority.
 */
final readonly class SqlUserRepository extends SqlManagedPolicyUserRepository
{
    /**
     * Constructs SqlUserRepository
     *
     * Initial Role assignments require the same-writer catalog.
     */
    public function __construct(AccountSql $sql, private ?SqlRoleRepository $catalog = null)
    {
        parent::__construct($sql);
    }

    /** @inheritDoc */
    public function getByEmail(EmailAddress $email): ?User
    {
        return $this->find('email', $email->canonical());
    }

    /** @inheritDoc */
    public function getById(UserId $id): ?User
    {
        return $this->find('id', $id->toString());
    }

    /** @inheritDoc */
    public function add(User $user): void
    {
        $this->sql->fence();
        if (!$this->pending($user) || $user->getRoleIds() !== [] || $user->getAuthorizationAssignmentRevision() !== 0) {
            throw new LogicException('Expected a new pending account.');
        }

        $this->insertPending($user);
    }

    /** @inheritDoc */
    public function addWithRoleAssignments(User $user, array $expectedRoles): bool
    {
        $this->sql->fence();
        $roles = $this->roles($user);
        $expected = array_map(static fn (Role $role): string => $role->getId()->toString(), $expectedRoles);
        sort($expected, SORT_STRING);
        if (
            !$this->pending($user) || $roles === [] || $roles !== $expected
            || $user->getAuthorizationAssignmentRevision() !== count($roles)
        ) {
            return false;
        }

        foreach ($expectedRoles as $role) {
            if ($this->catalog?->validateCurrent($role) !== true) {
                return false;
            }
        }

        $this->insertPending($user);
        foreach ($roles as $roleId) {
            $this->sql->insert('account_user_role', ['role_id' => $roleId, 'user_id' => $user->getId()->toString()]);
        }

        return true;
    }

    /** @inheritDoc */
    public function validateRoleAssignmentReference(RoleId $roleId): bool
    {
        $this->sql->fence();

        return $this->sql->hasReference('account_role', 'id', $roleId->toString());
    }

    /** @inheritDoc */
    public function replaceRoleAssignments(User $expected, User $replacement): bool
    {
        $this->sql->fence();
        $current = $this->getById($expected->getId());
        $nextRevision = $expected->getAuthorizationAssignmentRevision() + 1;
        if (
            $current === null || !$this->pending($expected) || !$this->pending($replacement)
            || $this->record($current) !== $this->record($expected)
            || $this->roles($current) !== $this->roles($expected)
            || $replacement->getAuthorizationAssignmentRevision() !== $nextRevision
            || !$replacement->getId()->equals($expected->getId())
            || $replacement->getCreatedAt() != $expected->getCreatedAt()
            || $replacement->getEmail()->canonical() !== $expected->getEmail()->canonical()
        ) {
            return false;
        }

        $roles = $this->roles($replacement);
        $original = $this->roles($expected);
        $added = array_diff($roles, $original);
        if (count($added) !== 1 || array_diff($original, $roles) !== []) {
            return false;
        }

        foreach ($replacement->getRoleIds() as $roleId) {
            if (!$this->validateRoleAssignmentReference($roleId)) {
                return false;
            }
        }

        $userId = $expected->getId()->toString();
        $this->sql->update('account_user', $userId, $this->record($replacement));
        $this->sql->insert('account_user_role', ['role_id' => reset($added), 'user_id' => $userId]);

        return true;
    }

    /** @inheritDoc */
    public function validateRecoveryAuthority(User $expected): bool
    {
        $this->sql->fence();
        $current = $this->getById($expected->getId());

        return $current !== null && $current->getState() === UserState::ACTIVE
            && $current->getPasswordHash() !== null && $this->sameRecoveryUser($current, $expected);
    }

    /** @inheritDoc */
    public function replaceAuthenticationAuthority(User $expected, User $replacement): bool
    {
        $this->sql->fence();
        $hash = $replacement->getPasswordHash();
        if ($hash === null || !$this->validateRecoveryAuthority($expected)) {
            return false;
        }

        $next = clone $expected;
        $next->changePassword($hash, $replacement->getUpdatedAt());
        if (!$this->sameRecoveryUser($next, $replacement)) {
            return false;
        }

        new PasswordResetRevocationService(new SqlPasswordResetGrantRepository($this->sql))->revokeFor(
            $next->getId(),
            $next->getUpdatedAt()
        );
        $this->sql->update('account_user', $next->getId()->toString(), $this->record($next));

        return true;
    }

    /** @inheritDoc */
    public function replaceAuthenticationAuthorityAndAddRefreshSession(
        User $expected,
        User $replacement,
        RefreshSession $refreshSession
    ): bool {
        $this->sql->fence();
        $current = $this->getById($expected->getId());
        $hash = $replacement->getPasswordHash();
        if (
            $current === null || $hash === null || $this->record($current) !== $this->record($expected)
            || $this->roles($current) !== $this->roles($expected)
            || $current->getPendingEmailChange() !== $replacement->getPendingEmailChange()
            || $replacement->getEmailChangeReservationRevision() !== 0
            || $replacement->getCanonicalEmailRevision() !== 0
            || !$refreshSession->getUserId()->equals($current->getId())
            || $refreshSession->getAuthenticationVersion() !== $current->getAuthenticationVersion()
        ) {
            return false;
        }

        $next = clone $current;
        $at = $refreshSession->getCreatedAt();
        if ($current->getState() === UserState::PENDING_ACTIVATION) {
            $next->activate($hash, $at);
        } elseif ($current->getState() === UserState::ACTIVE && $current->getPasswordHash() !== null) {
            $rehash = $current->getPasswordHash()->toString() === $hash->toString() ? null : $hash;
            $next->recordSuccessfulLogin($at, $rehash);
        } else {
            return false;
        }

        if (
            $this->record($next) !== $this->record($replacement) || $this->roles($next) !== $this->roles($replacement)
        ) {
            return false;
        }

        $this->sql->update('account_user', $current->getId()->toString(), $this->record($next));
        new SqlRefreshSessionRepository($this->sql)->add($refreshSession);

        return true;
    }

    /**
     * Applies the same canonical email uniqueness check to either pending User write
     */
    private function insertPending(User $user): void
    {
        if ($this->getByEmail($user->getEmail()) !== null) {
            throw new DuplicateEmailException('The invitation mailbox is already claimed.');
        }

        $this->sql->insert('account_user', $this->record($user));
    }

    /**
     * Checks all persisted authority and refuses unconfigured email changes
     */
    private function sameRecoveryUser(User $left, User $right): bool
    {
        return $this->record($left) === $this->record($right) && $this->roles($left) === $this->roles($right)
            && $right->getPendingEmailChange() === null && $right->getEmailChangeReservationRevision() === 0
            && $right->getCanonicalEmailRevision() === 0;
    }

    /**
     * Reads the User from the same connection and assignment table used by the writers
     */
    private function find(string $column, string $value): ?User
    {
        $row = $this->sql->all("SELECT * FROM account_user WHERE $column = :value", ['value' => $value])[0] ?? null;
        if ($row === null) {
            return null;
        }

        $id = UserId::fromString((string) $row['id']);
        $roles = $this->sql->all(
            'SELECT role_id FROM account_user_role WHERE user_id = :id ORDER BY role_id',
            ['id' => $id->toString()]
        );

        return PendingAccountUser::hydrate(
            $id,
            EmailAddress::fromString((string) $row['email']),
            new DateTimeImmutable((string) $row['created_at']),
            new DateTimeImmutable((string) $row['updated_at']),
            array_map(static fn (array $record): RoleId => RoleId::fromString((string) $record['role_id']), $roles),
            (int) $row['assignment_revision'],
            UserState::from((string) $row['state']),
            isset($row['password_hash']) ? PasswordHash::fromString((string) $row['password_hash']) : null,
            (int) $row['authentication_version'],
            (int) $row['authentication_revision']
        );
    }

    /**
     * Checks the unpersisted authority fields cannot differ from the only supported state
     */
    private function pending(User $user): bool
    {
        return $user->getState() === UserState::PENDING_ACTIVATION
            && $user->getPendingEmailChange() === null && $user->getPasswordHash() === null
            && $user->getAuthenticationVersion() === 1 && $user->getAuthenticationAuthorityRevision() === 0
            && $user->getEmailChangeReservationRevision() === 0 && $user->getCanonicalEmailRevision() === 0;
    }

    /**
     * Returns the canonical SQL record and its complete revision
     *
     * @return array<string, scalar|null>
     */
    private function record(User $user): array
    {
        $utc = new DateTimeZone('UTC');

        return [
            'id'                      => $user->getId()->toString(),
            'email'                   => $user->getEmail()->canonical(),
            'created_at'              => $user->getCreatedAt()->setTimezone($utc)->format('Y-m-d H:i:s.uP'),
            'updated_at'              => $user->getUpdatedAt()->setTimezone($utc)->format('Y-m-d H:i:s.uP'),
            'assignment_revision'     => $user->getAuthorizationAssignmentRevision(),
            'state'                   => $user->getState()->value,
            'password_hash'           => $user->getPasswordHash()?->toString(),
            'authentication_version'  => $user->getAuthenticationVersion(),
            'authentication_revision' => $user->getAuthenticationAuthorityRevision()
        ];
    }

    /**
     * Returns sorted Role identity strings for complete-state comparison
     *
     * @return list<string>
     */
    private function roles(User $user): array
    {
        $roles = array_map(static fn (RoleId $role): string => $role->toString(), $user->getRoleIds());
        sort($roles, SORT_STRING);

        return $roles;
    }
}
