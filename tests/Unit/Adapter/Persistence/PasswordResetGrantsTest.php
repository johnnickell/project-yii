<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence;

use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\PasswordResetDeliveryClaim;
use App\Adapter\Persistence\Account\Repository\SqlPasswordResetGrantRepository;
use App\Adapter\Persistence\Account\StoredPasswordResetDelivery;
use App\Adapter\Persistence\Account\StoredPasswordResetGrant;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryClaimToken;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryFailure;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetCredential;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrant;
use Fight\AccessControl\Domain\AccessControl\User\RecoveryAuthority;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use Yiisoft\Db\Driver\Pdo\PdoCommandInterface;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;
use Yiisoft\Db\Transaction\TransactionInterface;

/**
 * Class PasswordResetGrantsTest
 */
#[CoversClass(SqlPasswordResetGrantRepository::class)]
#[CoversClass(PasswordResetDeliveryClaim::class)]
#[CoversClass(StoredPasswordResetGrant::class)]
#[CoversClass(StoredPasswordResetDelivery::class)]
final class PasswordResetGrantsTest extends AccountDatabaseTestCase
{
    /**
     * Stores latest generations and never modifies a superseded claim
     */
    public function testSupersededGenerationCannotDeliverOrOverwriteItsSuccessor(): void
    {
        $repository = $this->repository();
        $first = self::grant();
        $now = self::time();
        self::assertTrue($repository->add($first));
        self::assertFalse($repository->add(self::grant()));
        self::assertFalse($repository->add($first->revoke($now)));

        $claimId = CredentialDeliveryClaimToken::generate();
        $claim = $first->claimDelivery($claimId, $now, $now->modify('+5 minutes'));
        self::assertTrue($repository->replace($first, $claim));
        $storedClaim = $repository->getByDeliveryId($claim->getDelivery()->getId());
        self::assertNotNull($storedClaim);
        self::assertSame(1, $storedClaim->getRevision());
        self::assertTrue($storedClaim->getDelivery()->sameStateAs($claim->getDelivery()));
        $second = self::grant();
        self::assertTrue($repository->replaceWithSuccessor($claim, $claim->revoke($now), $second));
        self::assertFalse($repository->replace($claim, $claim->confirmDelivery($claimId, $now)));
        self::assertTrue($repository->getById($claim->getId())?->isRevoked());
        $latest = $repository->getLatestByUserId($second->getUserId());
        self::assertTrue($latest?->getId()->equals($second->getId()));
    }

    /**
     * Persists delivery acknowledgement, then makes the completed credential unusable
     */
    public function testDeliveredGrantCanBeConsumedOnlyOnce(): void
    {
        $deliveryClaim = new PasswordResetDeliveryClaim();
        $repository = $this->repository($deliveryClaim);
        $issued = self::grant();
        $now = self::time();
        $token = CredentialDeliveryClaimToken::generate();
        $claimed = $issued->claimDelivery($token, $now, $now->modify('+5 minutes'));
        $delivered = $claimed->confirmDelivery($token, $now);
        $consumed = $delivered->consume($now);

        self::assertTrue($repository->add($issued));
        self::assertFalse($repository->replace($issued, $delivered));
        self::assertNull($deliveryClaim->take());
        self::assertTrue($repository->replace($issued, $claimed));
        self::assertTrue($deliveryClaim->take()?->equals($token));
        self::assertNull($deliveryClaim->take());
        self::assertTrue($repository->replace($claimed, $delivered));
        self::assertTrue($repository->replace($delivered, $consumed));
        self::assertFalse($repository->replace($delivered, $consumed));
        self::assertFalse($repository->appendAfterTerminal($delivered, self::grant()));
        self::assertTrue($repository->appendAfterTerminal($consumed, self::grant()));
        $stored = $repository->getById($issued->getId());
        self::assertNotNull($stored);
        self::assertTrue($stored->isConsumed());
        self::assertFalse($stored->getDelivery()->hasRecoverableMaterial());
    }

    /**
     * Keeps a retryable outcome and retires expired material without delivery
     */
    public function testRetryThenExpiryClearsRecoverableMaterial(): void
    {
        $repository = $this->repository();
        $issued = self::grant();
        $now = self::time();
        $token = CredentialDeliveryClaimToken::generate();
        $claimed = $issued->claimDelivery($token, $now, $now->modify('+5 minutes'));
        $retry = $claimed->failDelivery($token, $now, CredentialDeliveryFailure::UNEXPECTED_PROVIDER);
        $expired = $retry->expireDeliveryAt($issued->getExpiresAt());

        self::assertTrue($repository->add($issued));
        self::assertTrue($repository->replace($issued, $claimed));
        self::assertTrue($repository->replace($claimed, $retry));
        self::assertTrue($repository->replace($retry, $expired));
        $stored = $repository->getById($issued->getId())?->getDelivery();
        self::assertNotNull($stored);
        self::assertSame(CredentialDeliveryStatus::EXPIRED, $stored->getStatus());
        self::assertFalse($stored->hasRecoverableMaterial());
    }

    /**
     * Refuses successor and delivery proposals that were not valid transitions for this generation
     */
    public function testRefusesInvalidGenerationAndClaimTransitions(): void
    {
        $repository = $this->repository();
        $grant = self::grant();
        $at = self::time();
        $later = $at->modify('+10 minutes');
        $token = CredentialDeliveryClaimToken::generate();
        self::assertTrue($repository->add($grant));
        $unrelated = self::grant();
        self::assertFalse($repository->replaceWithSuccessor($grant, $grant, $unrelated));
        self::assertFalse($repository->replace($grant, $unrelated->expireDeliveryAt($unrelated->getExpiresAt())));
        $claim = $grant->claimDelivery($token, $at, $at->modify('+5 minutes'));
        $lateOutcome = $grant->claimDelivery($token, $later, $later->modify('+5 minutes'))
            ->confirmDelivery($token, $later);
        self::assertTrue($repository->replace($grant, $claim));
        self::assertFalse($repository->replace($claim, $lateOutcome));
        $expired = $grant->expireDeliveryAt($grant->getExpiresAt());
        self::assertFalse($repository->replace($claim, $expired));
        $otherToken = CredentialDeliveryClaimToken::generate();
        $noncurrentClaim = $grant->claimDelivery($otherToken, $at, $at->modify('+4 minutes'));
        self::assertFalse($repository->replace($claim, $noncurrentClaim));
    }

    /**
     * Returns only a bounded page of typed advisory work from non-sensitive scan fields
     */
    public function testScanMapsDeliveryAndExpiryWithoutMaterial(): void
    {
        [$db, $command] = $this->database();
        $grant = self::grant();
        $row = [
            'user_id'     => $grant->getUserId()->toString(),
            'delivery_id' => $grant->getDelivery()->getId()->toString(),
            'eligible'    => self::time()->format(DATE_ATOM),
            'expires_at'  => $grant->getExpiresAt()->format(DATE_ATOM),
            'status'      => 'pending',
            'revision'    => 0
        ];
        $command->method('queryAll')->willReturn([$row]);
        $repository = new SqlPasswordResetGrantRepository(new AccountSql($db));

        $due = $repository->findDue(self::time(), 1);
        $expired = $repository->findExpired($grant->getExpiresAt(), 1);
        self::assertTrue($due[0]->getDeliveryId()->equals($grant->getDelivery()->getId()));
        self::assertTrue($expired[0]->getUserId()->equals($grant->getUserId()));
        $this->expectException(LogicException::class);
        $repository->findExpired(self::time(), 101);
    }

    /**
     * Returns a new generation issued to the sole active fixture account
     */
    private static function grant(): PasswordResetGrant
    {
        return PasswordResetGrant::issue(
            UserId::fromString(self::ROLE),
            PasswordResetCredential::fromString(bin2hex(random_bytes(32))),
            self::time(),
            self::time()->modify('+1 hour'),
            EmailAddress::fromString('member@example.test'),
            'synthetic-ciphertext',
            new RecoveryAuthority(1, 0)
        );
    }

    /**
     * Returns a repository whose persistence ports retain the exact written records
     */
    private function repository(?PasswordResetDeliveryClaim $deliveryClaim = null): SqlPasswordResetGrantRepository
    {
        $command = $this->createMock(PdoCommandInterface::class);
        $command->method('execute')->willReturn(1);
        $db = $this->createStub(PdoConnectionInterface::class);
        $db->method('getTransaction')->willReturn($this->createStub(TransactionInterface::class));
        /** @var array<string, array<string, scalar|null>> $rows */
        $rows = [];
        $query = '';
        $parameters = [];
        $db->method('createCommand')->willReturnCallback(
            static function (?string $statement, array $bindings) use (&$query, &$parameters, $command) {
                $query = $statement ?? '';
                $parameters = $bindings;

                return $command;
            }
        );
        $command->method('queryAll')->willReturnCallback(static function () use (&$rows, &$query, &$parameters): array {
            if (str_contains($query, 'FROM account_user WHERE')) {
                return [[
                    'id'                      => self::ROLE,
                    'email'                   => 'member@example.test',
                    'state'                   => 'active',
                    'created_at'              => self::time()->format(DATE_ATOM),
                    'updated_at'              => self::time()->format(DATE_ATOM),
                    'assignment_revision'     => 0,
                    'authentication_version'  => 1,
                    'authentication_revision' => 1,
                    'password_hash'           => password_hash('synthetic-fixture', PASSWORD_BCRYPT, ['cost' => 4])
                ]];
            }

            if (str_contains($query, 'OR delivery_id = :delivery')) {
                return isset($rows[$parameters['id']]) ? [[1]] : [];
            }

            if (!str_contains($query, 'FROM account_password_reset WHERE')) {
                return [];
            }

            foreach (array_reverse($rows) as $row) {
                foreach (['id', 'delivery_id', 'user_id'] as $column) {
                    if (str_contains($query, 'WHERE '.$column.' =') && $row[$column] === $parameters['id']) {
                        return [$row];
                    }
                }
            }

            return [];
        });
        $write = static function (string $table, array $row) use (&$rows, $command): PdoCommandInterface {
            self::assertSame('account_password_reset', $table);
            $rows[$row['id']] = $row;

            return $command;
        };
        $command->method('insert')->willReturnCallback($write);
        $command->method('update')->willReturnCallback($write);

        return new SqlPasswordResetGrantRepository(
            new AccountSql($db),
            $deliveryClaim ?? new PasswordResetDeliveryClaim()
        );
    }
}
