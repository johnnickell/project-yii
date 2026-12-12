<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence;

use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\Repository\SqlPermissionRepository;
use Fight\AccessControl\Domain\AccessControl\Permission\Permission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionTier;
use Fight\Common\Domain\Repository\Pagination;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Class SqlPermissionRepositoryTest
 */
#[CoversClass(SqlPermissionRepository::class)]
#[CoversClass(AccountSql::class)]
final class SqlPermissionRepositoryTest extends AccountDatabaseTestCase
{
    /**
     * Persists the typed managed definition without regenerating its identity
     */
    public function testInsertsExactDefinition(): void
    {
        [$db, $command] = $this->database();
        $command->expects(self::once())
            ->method('insert')->with('account_permission', self::managedRow())->willReturnSelf();

        new SqlPermissionRepository(new AccountSql($db))->add(self::permission());
    }

    /**
     * Reads the exact managed definition both by name and in the complete inventory
     */
    public function testReadsManagedDefinition(): void
    {
        [$db, $command] = $this->database();
        $command->method('queryAll')->willReturn([self::managedRow()]);
        $catalog = new SqlPermissionRepository(new AccountSql($db));

        $byName = $catalog->getByName(PermissionName::fromString('MANAGED'));
        self::assertSame(self::PERMISSION, $byName?->getId()->toString());
        self::assertEquals(self::time(), $catalog->getManaged()[0]->getUpdatedAt());
    }

    /**
     * Rejects stale state or live tier references without issuing an update
     */
    #[DataProvider('promotionCases')]
    public function testPromotesOnlyCurrentUnreferencedPermission(string $case, bool $expected): void
    {
        [$db, $command] = $this->database();
        $previous = self::permission();
        $next = $previous->reconcileManaged($previous->getName(), PermissionTier::SUPER_ADMIN_ONLY, self::time());
        $rows = $case === 'stale' ? [] : [self::managedRow()];
        $references = $case === 'role' ? [['exists' => 1]] : [];
        $command->method('queryAll')->willReturnOnConsecutiveCalls($rows, $references);
        $command->method('queryScalar')->willReturn($case === 'agent');
        $command->expects($expected ? self::once() : self::never())->method('update')->willReturnSelf();

        self::assertSame($expected, new SqlPermissionRepository(new AccountSql($db))->replace($previous, $next));
    }

    /**
     * Returns the live-reference and state outcomes for tier promotion
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function promotionCases(): iterable
    {
        yield 'stale' => ['stale', false];
        yield 'assigned Agent' => ['agent', false];
        yield 'ordinary Role' => ['role', false];
        yield 'permitted' => ['clear', true];
    }

    /**
     * Compares current state without advancing an unchanged Permission
     */
    public function testNoOpMakesNoWrite(): void
    {
        [$db, $command] = $this->database();
        $command->method('queryAll')->willReturn([self::managedRow()]);
        $command->expects(self::never())->method('update');
        $permission = self::permission();

        self::assertTrue(new SqlPermissionRepository(new AccountSql($db))->replace($permission, $permission));
    }

    /**
     * Never removes a referenced Permission
     */
    #[DataProvider('referenceCases')]
    public function testRemovesOnlyUnreferencedDefinition(bool $feature, bool $agent, bool $role, bool $expected): void
    {
        [$db, $command] = $this->database();
        $command->method('queryAll')->willReturn([self::managedRow()]);
        $command->method('queryScalar')->willReturnOnConsecutiveCalls($feature, $agent, $role);
        $command->expects($expected ? self::once() : self::never())->method('delete')->willReturnSelf();

        self::assertSame($expected, new SqlPermissionRepository(new AccountSql($db))->remove(self::permission()));
    }

    /**
     * Returns each blocking reference and authoritative absence
     *
     * @return iterable<string, array{bool, bool, bool, bool}>
     */
    public static function referenceCases(): iterable
    {
        yield 'Feature' => [true, false, false, false];
        yield 'Agent' => [false, true, false, false];
        yield 'Role' => [false, false, true, false];
        yield 'none' => [false, false, false, true];
    }

    /**
     * Refuses listing outside the admitted operations
     */
    public function testExcludesListing(): void
    {
        [$db] = $this->database();
        $catalog = new SqlPermissionRepository(new AccountSql($db));

        $this->expectException(LogicException::class);
        $catalog->getAll(Pagination::strict());
    }

    /**
     * Returns no Permissions without reading storage when given no Permission identities
     */
    public function testEmptyPermissionBatchDoesNotReadStorage(): void
    {
        $db = $this->createMock(\Yiisoft\Db\Driver\Pdo\PdoConnectionInterface::class);
        $db->expects(self::never())->method('createCommand');

        self::assertSame([], new SqlPermissionRepository(new AccountSql($db))->getByIds([]));
    }

    /**
     * Creates the expected managed fixture
     */
    private static function permission(): Permission
    {
        return Permission::defineManaged(
            self::permissionId(),
            PermissionName::fromString('MANAGED'),
            PermissionTier::ADMIN_SAFE,
            self::time()
        );
    }

    /**
     * Returns the complete managed row
     *
     * @return array<string, scalar>
     */
    private static function managedRow(): array
    {
        return array_replace(self::permissionRow(), ['name' => 'MANAGED', 'managed' => true]);
    }
}
