<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence;

use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\Repository\SqlPermissionRepository;
use App\Adapter\Persistence\Account\Repository\SqlRoleRepository;
use DateTimeImmutable;
use Fight\AccessControl\Domain\AccessControl\Permission\Permission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRevision;
use Fight\Common\Domain\Repository\Pagination;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use UnexpectedValueException;

/**
 * Class SqlRoleRepositoryTest
 */
#[CoversClass(SqlRoleRepository::class)]
#[CoversClass(AccountSql::class)]
#[CoversClass(SqlPermissionRepository::class)]
final class SqlRoleRepositoryTest extends AccountDatabaseTestCase
{
    /**
     * Reconstitutes a nonempty membership and its exact stored revision
     */
    public function testReadsStoredMembershipAndRevision(): void
    {
        $role = self::role();
        $row = self::roleRow();
        [$db, $command] = $this->database();
        $command->method('queryAll')->willReturn([$row]);
        $catalog = new SqlRoleRepository(new AccountSql($db), new SqlPermissionRepository(new AccountSql($db)));

        self::assertTrue($catalog->getByName($role->getName())?->hasSameState($role));
        self::assertTrue($catalog->getManaged()[0]->hasSameState($role));
        self::assertTrue($catalog->getContainingPermission(self::permissionId())[0]->hasSameState($role));
    }

    /**
     * Rejects a persistence result without the complete membership
     */
    public function testRejectsMalformedMembership(): void
    {
        [$db, $command] = $this->database();
        $command->method('queryAll')->willReturn([array_replace(self::roleRow(), ['permissions' => '[7]'])]);
        $catalog = new SqlRoleRepository(new AccountSql($db), new SqlPermissionRepository(new AccountSql($db)));

        $this->expectException(UnexpectedValueException::class);
        $catalog->getById(self::role()->getId());
    }

    /**
     * Persists the Role's stable identity and exact membership under the fence
     */
    public function testAddsRoleAndMembershipTogether(): void
    {
        [$db, $command] = $this->database();
        $command->method('queryAll')->willReturn([self::permissionRow()]);
        $command->expects(self::exactly(2))->method('insert')->willReturnCallback(
            static function (string $table, array $values) use ($command) {
                self::assertSame(self::ROLE, $values[$table === 'account_role' ? 'id' : 'role_id']);
                if ($table === 'account_role_permission') {
                    self::assertSame(self::PERMISSION, $values['permission_id']);
                }

                return $command;
            }
        );
        $catalog = new SqlRoleRepository(new AccountSql($db), new SqlPermissionRepository(new AccountSql($db)));

        $catalog->add(self::role());
    }

    /**
     * Refuses a Role that depends on an absent Permission
     */
    public function testDoesNotInsertMissingMembership(): void
    {
        [$db, $command] = $this->database();
        $command->method('queryAll')->willReturn([]);
        $command->expects(self::never())->method('insert');

        $this->expectException(LogicException::class);
        new SqlRoleRepository(new AccountSql($db), new SqlPermissionRepository(new AccountSql($db)))->add(self::role());
    }

    /**
     * Fences and compares complete state before accepting changed and unchanged definitions
     */
    #[DataProvider('replacements')]
    public function testValidatesReplacement(string $outcome, bool $succeeds, bool $writes): void
    {
        $role = self::role();
        $replacement = match ($outcome) {
            'name update' => $role->reconcileManaged(
                RoleName::fromString('ROLE_RENAMED'),
                $role->getPermissionIds(),
                $role->getUpdatedAt()
            ),
            'stale revision' => Role::defineManaged(
                $role->getId(),
                RoleName::fromString('ROLE_RENAMED'),
                $role->getPermissionIds(),
                $role->getCreatedAt()
            ),
            default => $role,
        };
        [$db, $command] = $this->database();
        $rows = $outcome === 'absent role' ? [] : [self::roleRow()];
        $permission = $outcome === 'missing member' ? [] : [self::permissionRow()];
        $command->method('queryAll')->willReturnOnConsecutiveCalls($rows, $permission);
        $command->expects($writes ? self::once() : self::never())->method('update')->willReturnSelf();
        $command->expects($writes ? self::once() : self::never())->method('insert')->willReturnSelf();
        $command->expects($writes ? self::once() : self::never())->method('delete')->willReturnSelf();
        $catalog = new SqlRoleRepository(new AccountSql($db), new SqlPermissionRepository(new AccountSql($db)));

        self::assertSame($succeeds, $catalog->replace($role, $replacement));
    }

    /**
     * Returns changes, no-ops, and expected-state refusals
     *
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function replacements(): iterable
    {
        yield 'rename' => ['name update', true, true];
        yield 'valid no-op' => ['no-op', true, false];
        yield 'missing member' => ['missing member', false, false];
        yield 'absent predecessor' => ['absent role', false, false];
        yield 'wrong incarnation' => ['stale revision', false, false];
    }

    /**
     * Preserves a Role still referenced by a User
     */
    #[DataProvider('references')]
    public function testOnlyRemovesUnassignedRoles(bool $referenced): void
    {
        [$db, $command] = $this->database();
        $command->method('queryAll')->willReturn([self::roleRow()]);
        $command->method('queryScalar')->willReturn($referenced);
        $command->expects($referenced ? self::never() : self::once())->method('delete')->willReturnSelf();
        $catalog = new SqlRoleRepository(new AccountSql($db), new SqlPermissionRepository(new AccountSql($db)));

        self::assertSame(!$referenced, $catalog->remove(self::role()));
    }

    /**
     * Returns both reference outcomes
     *
     * @return iterable<string, array{bool}>
     */
    public static function references(): iterable
    {
        yield 'assigned' => [true];
        yield 'unassigned' => [false];
    }

    /**
     * Validates an exact grant under the reference fence
     */
    public function testValidatesFencedPermission(): void
    {
        [$db, $command] = $this->database();
        $command->method('queryAll')->willReturn([self::permissionRow()]);
        $catalog = new SqlRoleRepository(new AccountSql($db), new SqlPermissionRepository(new AccountSql($db)));
        $permission = Permission::define(self::permissionId(), PermissionName::fromString('CUSTOM'), self::time());

        self::assertTrue($catalog->validatePermissionReference(self::permissionId()));
        self::assertTrue($catalog->validateCustomPermissionGrant($permission));
    }

    /**
     * Rejects catalog operations not registered for this policy slice
     */
    public function testDoesNotExposeListing(): void
    {
        [$db] = $this->database();
        $catalog = new SqlRoleRepository(new AccountSql($db), new SqlPermissionRepository(new AccountSql($db)));

        $this->expectException(LogicException::class);
        $catalog->getAll(Pagination::strict());
    }

    /**
     * Returns no Roles without reading storage when given no Role identities
     */
    public function testEmptyRoleBatchDoesNotReadStorage(): void
    {
        $db = $this->createMock(\Yiisoft\Db\Driver\Pdo\PdoConnectionInterface::class);
        $db->expects(self::never())->method('createCommand');
        $sql = new AccountSql($db);

        self::assertSame([], new SqlRoleRepository($sql, new SqlPermissionRepository($sql))->getByIds([]));
    }

    /**
     * Creates a Role using known fixture identifiers and times
     */
    private static function role(): Role
    {
        return Role::reconstitute(
            RoleId::fromString(self::ROLE),
            RoleName::fromString('ROLE_FIXTURE'),
            [self::permissionId()],
            true,
            self::time(),
            self::time(),
            RoleRevision::fromString(self::INCARNATION.':4')
        );
    }
}
