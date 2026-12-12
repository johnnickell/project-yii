<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence;

use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\Repository\SqlActivationGrantRepository;
use App\Adapter\Persistence\Account\StoredInvitationDelivery;
use App\Adapter\Persistence\Account\StoredInvitationGrant;
use DateInterval;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationCredential;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryClaimToken;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryFailure;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Yiisoft\Db\Driver\Pdo\PdoCommandInterface;

/**
 * Class SqlActivationGrantRepositoryTest
 */
#[CoversClass(SqlActivationGrantRepository::class)]
#[CoversClass(StoredInvitationGrant::class)]
#[CoversClass(StoredInvitationDelivery::class)]
final class SqlActivationGrantRepositoryTest extends AccountDatabaseTestCase
{
    /** @var array<string, mixed> */
    private array $row = [];

    /**
     * Stores exact transitions without accepting a fabricated or stale predecessor
     */
    #[DataProvider('deliveryOutcomes')]
    public function testRoundTripsOneGeneration(string $outcome): void
    {
        $repository = $this->repository();
        $grant = $this->issue();
        self::assertTrue($repository->add($grant));
        self::assertFalse($repository->add($grant));
        $restored = $repository->getById($grant->getId());
        self::assertInstanceOf(ActivationGrant::class, $restored);
        self::assertSame(ActivationOrigin::PRIVATE_INVITATION, $restored->getOrigin());

        $time = self::time();
        $token = CredentialDeliveryClaimToken::generate();
        $claimed = $restored->claimDelivery($token, $time, $time->add(new DateInterval('PT1M')));
        self::assertTrue($repository->replace($restored, $claimed));
        self::assertFalse($repository->replace($restored, $claimed));
        $at = $time->add(new DateInterval('PT1S'));
        $replacement = match ($outcome) {
            'delivered' => $claimed->confirmDelivery($token, $at),
            'permanent_failure' => $claimed->failDeliveryPermanently($token, $at),
            default => $claimed->failDelivery($token, $at, CredentialDeliveryFailure::RETRYABLE_PROVIDER)
        };
        self::assertTrue($repository->replace($claimed, $replacement));
        $reloaded = $repository->getByDeliveryId($grant->getDelivery()->getId());
        self::assertInstanceOf(ActivationGrant::class, $reloaded);
        self::assertSame($outcome, $reloaded->getDelivery()->getStatus()->value);
        self::assertSame(2, $reloaded->getRevision());
        self::assertSame($outcome === 'retry_pending', $reloaded->getDelivery()->hasRecoverableMaterial());
    }

    /**
     * Persists the exact direct package expiry, including removal of any active claim
     */
    #[DataProvider('expiryPredecessors')]
    public function testPersistsDirectExpiry(bool $leased): void
    {
        $repository = $this->repository();
        $grant = $this->issue();
        self::assertTrue($repository->add($grant));
        $expiry = $grant->getExpiresAt();
        if ($leased) {
            $claim = $grant->claimDelivery(CredentialDeliveryClaimToken::generate(), self::time(), $expiry);
            self::assertTrue($repository->replace($grant, $claim));
            $grant = $claim;
        }

        self::assertTrue($repository->replace($grant, $grant->expireDeliveryAt($expiry)));

        $delivery = $repository->getById($grant->getId())?->getDelivery();
        self::assertNotNull($delivery);
        self::assertSame(CredentialDeliveryStatus::EXPIRED, $delivery->getStatus());
        self::assertFalse($delivery->hasRecoverableMaterial());
        self::assertNull($delivery->getClaimToken());
        self::assertNull($delivery->getLeaseUntil());
    }

    /** @return iterable<string, array{bool}> */
    public static function expiryPredecessors(): iterable
    {
        yield 'pending' => [false];
        yield 'leased' => [true];
    }

    /**
     * Records consumed authority once and removes the queued delivery material
     */
    public function testConsumptionSurvivesReadback(): void
    {
        $repository = $this->repository();
        $grant = $this->issue();
        self::assertTrue($repository->add($grant));

        $at = self::time()->modify('+1 second');
        $consumed = $grant->consume($at);
        self::assertTrue($repository->replace($grant, $consumed));
        self::assertFalse($repository->replace($grant, $consumed));

        $restored = $repository->getLatestByUserId($grant->getUserId());
        self::assertNotNull($restored);
        self::assertEquals($at, $restored->getConsumedAt());
        self::assertFalse($restored->isUsableAt($at));
        self::assertSame(CredentialDeliveryStatus::INVALIDATED, $restored->getDelivery()->getStatus());
        self::assertFalse($restored->getDelivery()->hasRecoverableMaterial());
    }

    /**
     * Does not accept a no-op or a claim whose time was valid only for another generation
     */
    public function testRefusesSubstitutedUpdates(): void
    {
        $repository = $this->repository();
        $grant = $this->issue();
        self::assertTrue($repository->add($grant));
        $earlier = self::time()->modify('-1 second');
        $other = ActivationGrant::issue(
            ActivationOrigin::PRIVATE_INVITATION,
            $grant->getUserId(),
            ActivationCredential::fromString('different synthetic credential'),
            $earlier,
            $grant->getExpiresAt(),
            $grant->getDelivery()->getEmail(),
            'synthetic ciphertext'
        );
        $earlyClaim = $other->claimDelivery(CredentialDeliveryClaimToken::generate(), $earlier, $grant->getExpiresAt());

        self::assertFalse($repository->replace($grant, $grant));
        self::assertFalse($repository->replace($grant, $earlyClaim));
        self::assertSame(0, $repository->getById($grant->getId())?->getRevision());
    }

    /**
     * Returns provider outcomes persisted by the installed worker contract
     *
     * @return iterable<string, array{string}>
     */
    public static function deliveryOutcomes(): iterable
    {
        yield 'delivered' => ['delivered'];
        yield 'provider refused' => ['permanent_failure'];
        yield 'retryable provider failure' => ['retry_pending'];
    }

    /**
     * Discovers advisory identities with exact times, without returning material
     */
    public function testDiscoveryReturnsOnlySafeWork(): void
    {
        $repository = $this->repository();
        $grant = $this->issue();
        self::assertTrue($repository->add($grant));
        $this->row['eligible'] = $this->row['due_at'];

        $due = $repository->findDue(self::time(), 1)[0];
        $expired = $repository->findExpired($grant->getExpiresAt(), 1)[0];
        self::assertSame($grant->getDelivery()->getId()->toString(), $due->getDeliveryId()->toString());
        self::assertSame(CredentialDeliveryStatus::PENDING, $due->getStatus());
        self::assertSame($due->getDeliveryId()->toString(), $expired->getDeliveryId()->toString());
        self::assertEquals($grant->getExpiresAt(), $expired->getExpiresAt());
        self::assertStringNotContainsString('fixture-ciphertext', json_encode($due->toArray(), JSON_THROW_ON_ERROR));
    }

    /**
     * Rejects malformed scans and writes beyond the one supported generation
     */
    #[DataProvider('unsupportedOperations')]
    public function testRefusesUnsupportedOperation(string $operation): void
    {
        $repository = $this->repository();
        $grant = $this->issue();
        $this->expectException(LogicException::class);

        match ($operation) {
            'successor' => $repository->addSuccessor($grant),
            'replace' => $repository->replaceWithSuccessor($grant, $grant, $grant),
            default => $repository->findDue(self::time(), 0)
        };
    }

    /**
     * Returns operations that cannot write or start an unbounded scan
     *
     * @return iterable<string, array{string}>
     */
    public static function unsupportedOperations(): iterable
    {
        yield 'new generation' => ['successor'];
        yield 'replace with successor' => ['replace'];
        yield 'invalid scan limit' => ['scan'];
    }

    /**
     * Issues a valid aggregate without low-level fixture manipulation
     */
    private function issue(): ActivationGrant
    {
        return ActivationGrant::issue(
            ActivationOrigin::PRIVATE_INVITATION,
            UserId::generate(),
            ActivationCredential::fromString('fixture-activation-credential'),
            self::time(),
            self::time()->add(new DateInterval('P1D')),
            EmailAddress::fromString('admin@example.test'),
            'fixture-ciphertext'
        );
    }

    /**
     * Records writes and simulates a persistence readback between transactions
     */
    private function repository(): SqlActivationGrantRepository
    {
        [$db, $sql] = $this->database();
        $store = function (string $table, array $record) use ($sql): PdoCommandInterface {
            self::assertSame('account_activation_grant', $table);
            $this->row = $record;

            return $sql;
        };
        $sql->method('queryAll')->willReturnCallback(fn (): array => $this->row === [] ? [] : [$this->row]);
        $sql->method('insert')->willReturnCallback($store);
        $sql->method('update')->willReturnCallback($store);

        return new SqlActivationGrantRepository(new AccountSql($db));
    }
}
