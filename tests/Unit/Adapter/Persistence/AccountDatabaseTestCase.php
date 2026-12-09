<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence;

use DateTimeImmutable;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Yiisoft\Db\Command\CommandInterface;
use Yiisoft\Db\Driver\Pdo\PdoCommandInterface;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;
use Yiisoft\Db\Transaction\TransactionInterface;

/**
 * Class AccountDatabaseTestCase
 *
 * Exercises owned adapters with no SQL server in the Unit suite.
 */
abstract class AccountDatabaseTestCase extends TestCase
{
    protected const string ROLE = '26ec60d8-150b-4dbf-a403-16bdab6488b4';
    protected const string PERMISSION = '0b07c1b3-9f11-4838-a8d2-cfac042f36fb';
    protected const string INCARNATION = 'da026563-4ef1-440f-a7e5-6140bda03a5d';

    /**
     * Returns the fixture Permission identity
     */
    protected static function permissionId(): PermissionId
    {
        return PermissionId::fromString(self::PERMISSION);
    }

    /**
     * Returns the fixture time with PostgreSQL's microsecond precision
     */
    protected static function time(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-01-01 10:10:10.123456+00:00');
    }

    /**
     * Returns the row for a stored custom Permission
     *
     * @return array<string, scalar>
     */
    protected static function permissionRow(): array
    {
        return [
            'id'         => self::PERMISSION,
            'name'       => 'CUSTOM',
            'tier'       => 'ADMIN_SAFE',
            'managed'    => false,
            'created_at' => '2026-01-01 10:10:10.123456+00:00',
            'updated_at' => '2026-01-01 10:10:10.123456+00:00'
        ];
    }

    /**
     * Returns a Role row with one related Permission
     *
     * @return array<string, scalar>
     */
    protected static function roleRow(): array
    {
        return [
            'id'          => self::ROLE,
            'name'        => 'ROLE_FIXTURE',
            'managed'     => true,
            'created_at'  => '2026-01-01 10:10:10.123456+00:00',
            'updated_at'  => '2026-01-01 10:10:10.123456+00:00',
            'incarnation' => self::INCARNATION,
            'revision'    => 4,
            'permissions' => '["'.self::PERMISSION.'"]'
        ];
    }

    /**
     * Returns the transaction and command doubles for one repository scenario
     *
     * @return array{PdoConnectionInterface&MockObject, PdoCommandInterface&MockObject}
     */
    protected function database(bool $inTransaction = true): array
    {
        $command = $this->createMock(PdoCommandInterface::class);
        $command->method('execute')->willReturn(1);
        $db = $this->createMock(PdoConnectionInterface::class);
        $db->method('createCommand')->willReturn($command);
        $db->method('transaction')->willReturnCallback(static fn (callable $operation): mixed => $operation());
        $transaction = $inTransaction ? $this->createStub(TransactionInterface::class) : null;
        $db->method('getTransaction')->willReturn($transaction);

        return [$db, $command];
    }
}
