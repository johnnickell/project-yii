<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence;

use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\PolicyTransaction;
use App\Adapter\Persistence\Account\Repository\SqlAuditEvidenceRepository;
use App\Adapter\Persistence\Account\UtcClock;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditAction;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidence;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditPermissionOutcome;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditPermissionState;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditSubject;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\Permission\Permission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Class PolicyTransactionTest
 */
#[CoversClass(AccountSql::class)]
#[CoversClass(SqlAuditEvidenceRepository::class)]
#[CoversClass(PolicyTransaction::class)]
#[CoversClass(UtcClock::class)]
final class PolicyTransactionTest extends AccountDatabaseTestCase
{
    /**
     * Requires an active transaction before it can fence writes
     */
    public function testRefusesWritesOutsideTransaction(): void
    {
        [$db] = $this->database(false);

        $this->expectException(LogicException::class);
        new AccountSql($db)->fence();
    }

    /**
     * Joins the transaction before executing the package plan
     */
    public function testFencesInsideTheDelegatedTransaction(): void
    {
        [$db, $command] = $this->database();
        $uow = $this->createMock(TransactionalUnitOfWork::class);
        $uow->expects(self::once())->method('commitTransactional')->willReturnCallback(
            static fn (callable $operation): mixed => $operation()
        );
        $uow->method('isClosed')->willReturn(false);
        $transaction = new PolicyTransaction($uow, new AccountSql($db));

        self::assertSame('plan ran', $transaction->commitTransactional(static fn (): string => 'plan ran'));
        self::assertFalse($transaction->isClosed());
    }

    /**
     * Persists the canonical restricted payload with its actual identity and timestamp
     */
    public function testStoresExactAuditEvidence(): void
    {
        $permission = Permission::define(self::permissionId(), PermissionName::fromString('CUSTOM'), self::time());
        $evidence = AuditEvidence::record(
            SystemId::generate(),
            new AuditSubject($permission->getId()),
            AuditAction::PERMISSION_CREATED,
            self::time(),
            new AuditPermissionOutcome(null, AuditPermissionState::fromPermission($permission)),
            null
        );
        $payload = $evidence->toArray();
        [$db, $command] = $this->database();
        $command->expects(self::once())->method('insert')->with('account_audit', [
            'id'          => $payload['id'],
            'occurred_at' => $payload['occurred_at'],
            'evidence'    => json_encode($payload, JSON_THROW_ON_ERROR)
        ])->willReturnSelf();

        new SqlAuditEvidenceRepository(new AccountSql($db))->add($evidence);
    }

    /**
     * Captures current operation time in UTC
     */
    public function testClockUsesUtc(): void
    {
        self::assertSame('UTC', new UtcClock()->now()->getTimezone()->getName());
    }
}
