<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence;

use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\PendingAccountUser;
use App\Adapter\Persistence\Account\Repository\SqlPermissionRepository;
use App\Adapter\Persistence\Account\Repository\SqlRoleRepository;
use App\Adapter\Persistence\Account\Repository\SqlUserRepository;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\AccessControl\Domain\AccessControl\User\Exception\DuplicateEmailException;
use Fight\AccessControl\Domain\AccessControl\User\PasswordHash;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Class SqlUserRepositoryTest
 */
#[CoversClass(SqlUserRepository::class)]
#[CoversClass(PendingAccountUser::class)]
final class SqlUserRepositoryTest extends AccountDatabaseTestCase
{
    /**
     * Does not replace an existing mailbox claim or adopt an already privileged pending User
     */
    #[DataProvider('unsupportedAdds')]
    public function testRefusesUntrustedAdd(bool $existing): void
    {
        [$db, $sql] = $this->database();
        $user = $this->pendingUser();
        if ($existing) {
            $sql->method('queryAll')->willReturnOnConsecutiveCalls([$this->row($user)], []);
        } else {
            $user->assignRole(RoleId::fromString(self::ROLE), self::time());
        }

        $sql->expects(self::never())->method('insert');
        $this->expectException($existing ? DuplicateEmailException::class : LogicException::class);
        new SqlUserRepository(new AccountSql($db))->add($user);
    }

    /**
     * Returns a duplicate mailbox claim or an incoming User who already has privileges
     *
     * @return iterable<string, array{bool}>
     */
    public static function unsupportedAdds(): iterable
    {
        yield 'duplicate mailbox' => [true];
        yield 'not a new pending User' => [false];
    }

    /**
     * Checks the full initial assignment before inserting the User and Role references
     */
    #[DataProvider('initialRoles')]
    public function testRequiresCurrentInitialRoles(string $case, bool $result): void
    {
        [$db, $sql] = $this->database();
        $user = $this->pendingUser();
        $role = Role::defineManaged(
            RoleId::fromString(self::ROLE),
            RoleName::fromString('ROLE_FIXTURE'),
            [self::permissionId()],
            self::time()
        );
        if ($case !== 'wrong assignment set') {
            $user->assignRole($role->getId(), self::time());
        }

        $current = self::roleRow();
        [$current['incarnation']] = explode(':', $role->getRevision()->toString());
        $current['revision'] = $case === 'stale' ? 2 : 1;
        $sql->method('queryAll')->willReturnOnConsecutiveCalls([$current], []);
        $sql->expects($result ? self::exactly(2) : self::never())->method('insert')->willReturnSelf();

        $writer = new AccountSql($db);
        $catalog = $case === 'no catalog' ? null : new SqlRoleRepository($writer, new SqlPermissionRepository($writer));
        $users = new SqlUserRepository($writer, $catalog);

        self::assertSame($result, $users->addWithRoleAssignments($user, [$role]));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function initialRoles(): iterable
    {
        yield 'valid assignment' => ['valid', true];
        yield 'stale Role' => ['stale', false];
        yield 'wrong assignments' => ['wrong assignment set', false];
        yield 'no writer catalog' => ['no catalog', false];
    }

    /**
     * Writes a single ordinary Role change without re-creating the pending User
     */
    public function testPersistsOrdinaryRoleAssignment(): void
    {
        [$db, $sql] = $this->database();
        $user = $this->pendingUser();
        $replacement = clone $user;
        $replacement->assignRole(RoleId::fromString(self::ROLE), self::time());
        $sql->method('queryAll')->willReturnOnConsecutiveCalls([$this->row($user)], []);
        $sql->method('queryScalar')->willReturn(true);
        $sql->expects(self::once())->method('insert')->with('account_user_role', [
            'role_id' => self::ROLE, 'user_id' => $user->getId()->toString()
        ])->willReturnSelf();
        $sql->expects(self::once())->method('update')->willReturnSelf();

        self::assertTrue(new SqlUserRepository(new AccountSql($db))->replaceRoleAssignments($user, $replacement));
    }

    /**
     * Refuses stale, missing and unsupported Role changes without writing assignments
     */
    #[DataProvider('unsupportedChanges')]
    public function testRefusesRoleChange(string $case): void
    {
        [$db, $sql] = $this->database();
        $user = $this->pendingUser();
        $role = RoleId::fromString(self::ROLE);
        $originalRoles = [];
        if ($case === 'remove') {
            $user->assignRole($role, self::time());
            $originalRoles = [['role_id' => self::ROLE]];
        }

        $sql->method('queryAll')->willReturnOnConsecutiveCalls([$this->row($user)], $originalRoles);
        $replacement = clone $user;
        match ($case) {
            'remove' => $replacement->removeRole($role, self::time()),
            'no-op' => null,
            default => $replacement->assignRole($role, self::time())
        };
        $sql->method('queryScalar')->willReturn(false);
        $sql->expects(self::never())->method('insert');
        $sql->expects(self::never())->method('update');

        self::assertFalse(new SqlUserRepository(new AccountSql($db))->replaceRoleAssignments($user, $replacement));
    }

    /**
     * Returns unsupported Role transitions at this scoped entry point
     *
     * @return iterable<string, array{string}>
     */
    public static function unsupportedChanges(): iterable
    {
        yield 'does not advance' => ['no-op'];
        yield 'removal not composed' => ['remove'];
        yield 'Role lost authority' => ['unknown'];
    }

    /**
     * Stores only a valid next password revision for the current active User
     */
    #[DataProvider('passwordChanges')]
    public function testPasswordReplacementRequiresCurrentAuthority(string $case, bool $accepted): void
    {
        [$db, $sql] = $this->database();
        $user = $this->pendingUser();
        $password = PasswordHash::fromString(password_hash('synthetic-fixture', PASSWORD_BCRYPT, ['cost' => 4]));
        $user->activate($password, self::time());
        $replacement = clone $user;
        if ($case !== 'no version advance') {
            $replacement->changePassword($password, self::time()->modify('+1 second'));
        }

        $row = $this->row($user);
        if ($case === 'stale original') {
            ++$row['authentication_revision'];
        }

        $sql->method('queryAll')->willReturnOnConsecutiveCalls([$row], [], []);
        $update = $sql->expects($accepted ? self::once() : self::never())->method('update');
        if ($accepted) {
            $expected = $this->row($replacement);
            $expected['updated_at'] = self::time()->modify('+1 second')->format('Y-m-d H:i:s.uP');
            $update->with('account_user', $expected, ['id' => $user->getId()->toString()])->willReturnSelf();
        }

        $users = new SqlUserRepository(new AccountSql($db));
        self::assertSame($accepted, $users->replaceAuthenticationAuthority($user, $replacement));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function passwordChanges(): iterable
    {
        yield 'next version' => ['advance', true];
        yield 'stale original' => ['stale original', false];
        yield 'no version advance' => ['no version advance', false];
    }

    /**
     * Starts the initial session with the write that activated or authenticated its owner
     */
    #[DataProvider('authorityTransitions')]
    public function testSessionStartUsesCurrentAuthority(string $case, bool $accepted): void
    {
        [$db, $sql] = $this->database();
        $user = $this->pendingUser();
        $password = PasswordHash::fromString(password_hash('synthetic-fixture', PASSWORD_BCRYPT, ['cost' => 4]));
        $at = self::time();
        if ($case !== 'activate') {
            $user->activate($password, $at);
        }

        $before = clone $user;
        $after = clone $user;
        match ($case) {
            'activate' => $after->activate($password, $at),
            'disabled' => $before->disable($at),
            'noop' => null,
            default => $after->recordSuccessfulLogin($at)
        };
        $sessionUser = $case === 'unrelated' ? UserId::generate() : $user->getId();
        $session = RefreshSession::start(
            RefreshSessionId::generate(),
            $sessionUser,
            RefreshCredential::fromString(str_repeat('a', 64)),
            $at,
            $at->modify('+1 day'),
            $at->modify('+2 days'),
            $before->getAuthenticationVersion(),
            false
        );
        $sql->method('queryAll')->willReturnOnConsecutiveCalls([$this->row($before)], []);
        $update = $sql->expects($accepted ? self::once() : self::never())->method('update');
        if ($accepted) {
            $update->with('account_user', $this->row($after), ['id' => $user->getId()->toString()])->willReturnSelf();
        }

        $sql->expects($accepted ? self::exactly(2) : self::never())->method('insert')->willReturnSelf();
        self::assertSame($accepted, new SqlUserRepository(new AccountSql($db))
            ->replaceAuthenticationAuthorityAndAddRefreshSession($before, $after, $session));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function authorityTransitions(): iterable
    {
        yield 'enable invited User' => ['activate', true];
        yield 'login at current revision' => ['login', true];
        yield 'disabled User' => ['disabled', false];
        yield 'replacement must advance' => ['noop', false];
        yield 'session owner differs' => ['unrelated', false];
    }

    /**
     * Creates a pending fixture independently of SQL hydration
     */
    private function pendingUser(): User
    {
        return User::invite(UserId::generate(), EmailAddress::fromString('admin@example.test'), self::time());
    }

    /**
     * Returns the fixture's authoritative row shape
     *
     * @return array<string, scalar|null>
     */
    private function row(User $user): array
    {
        $at = '2026-01-01 10:10:10.123456+00:00';

        return [
            'id'                      => $user->getId()->toString(),
            'email'                   => 'admin@example.test',
            'created_at'              => $at,
            'updated_at'              => $at,
            'assignment_revision'     => $user->getAuthorizationAssignmentRevision(),
            'state'                   => $user->getState()->value,
            'password_hash'           => $user->getPasswordHash()?->toString(),
            'authentication_version'  => $user->getAuthenticationVersion(),
            'authentication_revision' => $user->getAuthenticationAuthorityRevision()
        ];
    }
}
