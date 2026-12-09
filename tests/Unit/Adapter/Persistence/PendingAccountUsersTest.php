<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence;

use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\PendingAccountUsers;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\User\Exception\DuplicateEmailException;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Class PendingAccountUsersTest
 */
#[CoversClass(PendingAccountUsers::class)]
final class PendingAccountUsersTest extends AccountDatabaseTestCase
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
        new PendingAccountUsers(new AccountSql($db))->add($user);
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

        self::assertFalse(new PendingAccountUsers(new AccountSql($db))->replaceRoleAssignments($user, $replacement));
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
     * Creates a pending fixture independently of SQL hydration
     */
    private function pendingUser(): User
    {
        return User::invite(UserId::generate(), EmailAddress::fromString('admin@example.test'), self::time());
    }

    /**
     * Returns the fixture's authoritative row shape
     *
     * @return array<string, scalar>
     */
    private function row(User $user): array
    {
        $at = '2026-01-01 10:10:10.123456+00:00';

        return [
            'id'                  => $user->getId()->toString(),
            'email'               => 'admin@example.test',
            'created_at'          => $at,
            'updated_at'          => $at,
            'assignment_revision' => $user->getAuthorizationAssignmentRevision()
        ];
    }
}
