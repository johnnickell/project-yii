<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence;

use App\Adapter\Persistence\Account\AccountMigrations;
use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\Repository\SqlBootstrapEvidenceRepository;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\BootstrapEligibility;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\BootstrapEvidence;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Yiisoft\Db\Driver\Pdo\PdoCommandInterface;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;
use Yiisoft\Db\Transaction\TransactionInterface;

/**
 * Class SqlBootstrapEvidenceRepositoryTest
 */
#[CoversClass(SqlBootstrapEvidenceRepository::class)]
final class SqlBootstrapEvidenceRepositoryTest extends AccountDatabaseTestCase
{
    /**
     * Only explicit current evidence permits an atomic bootstrap
     *
     * @param list<array{eligibility: string}> $rows
     */
    #[DataProvider('observations')]
    public function testEligibilityRequiresAnAuthoritativeResult(array $rows, BootstrapEligibility $expected): void
    {
        [$db, $sql] = $this->database();
        $sql->method('queryScalar')->willReturnOnConsecutiveCalls(true, AccountMigrations::LATEST);
        $sql->method('queryAll')->willReturn($rows);
        $evidence = new SqlBootstrapEvidenceRepository(new AccountSql($db));

        self::assertSame($expected, $evidence->getEligibilityUnderGuard());
    }

    /** @return iterable<string, array{list<array{eligibility: string}>, BootstrapEligibility}> */
    public static function observations(): iterable
    {
        yield 'empty verified installation' => [[['eligibility' => 'eligible']], BootstrapEligibility::ELIGIBLE];
        yield 'permanent record' => [[['eligibility' => 'committed']], BootstrapEligibility::COMMITTED];
        yield 'any User occupies installation' => [[['eligibility' => 'occupied']], BootstrapEligibility::OCCUPIED];
        yield 'pending bootstrap' => [[['eligibility' => 'pending']], BootstrapEligibility::PENDING];
        yield 'no result' => [[], BootstrapEligibility::UNKNOWN];
    }

    /**
     * Persists the original identifiers and time without writing any credential or email
     */
    #[DataProvider('insertionResults')]
    public function testInsertsIndependentEvidence(int $rows): void
    {
        $db = $this->createStub(PdoConnectionInterface::class);
        $db->method('getTransaction')->willReturn($this->createStub(TransactionInterface::class));
        $sql = $this->createMock(PdoCommandInterface::class);
        $db->method('createCommand')->willReturn($sql);
        $sql->method('execute')->willReturn($rows);
        $evidence = new BootstrapEvidence(
            SystemId::generate(),
            UserId::generate(),
            ActivationDeliveryId::generate(),
            self::time()
        );
        $sql->expects(self::once())->method('insert')->with('account_bootstrap_evidence', [
            'system_id'   => $evidence->systemId->toString(),
            'user_id'     => $evidence->userId->toString(),
            'delivery_id' => $evidence->activationDeliveryId->toString(),
            'occurred_at' => '2026-01-01 10:10:10.123456+00:00'
        ])->willReturnSelf();

        if ($rows !== 1) {
            $this->expectException(LogicException::class);
        }

        new SqlBootstrapEvidenceRepository(new AccountSql($db))->add($evidence);
    }

    /** @return iterable<array{int}> */
    public static function insertionResults(): iterable
    {
        yield [1];
        yield [0];
    }
}
