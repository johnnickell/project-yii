<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account\Repository;

use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\StoredPasswordResetGrant;
use DateTimeImmutable;
use DateTimeZone;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryClaimToken;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\DueCredentialDelivery;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\Exception\CredentialDeliveryTransitionException;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\ExpiredCredentialDelivery;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetDeliveryId;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrant;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrantId;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrantRepository;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use LogicException;

/**
 * Class PasswordResetGrants
 *
 * Keeps reset generations and delivery claims under the same writer fence as User authority.
 */
final class PasswordResetGrants implements PasswordResetGrantRepository
{
    private const string TABLE = 'account_password_reset';
    private const string ELIGIBLE = <<<'SQL'
        FROM account_password_reset g JOIN account_user u ON u.id = g.user_id
        WHERE g.generation = (
            SELECT max(newest.generation) FROM account_password_reset newest WHERE newest.user_id = u.id
        )
            AND u.state = 'active' AND u.password_hash IS NOT NULL AND u.email = g.email
            AND u.authentication_version = g.authentication_version AND g.canonical_email_revision = 0
            AND g.consumed_at IS NULL AND g.revoked_at IS NULL AND g.ciphertext IS NOT NULL
            AND g.status IN ('pending', 'retry_pending', 'claimed')
        SQL;

    private ?CredentialDeliveryClaimToken $writtenClaim = null;

    /**
     * Constructs PasswordResetGrants
     */
    public function __construct(private readonly AccountSql $sql)
    {
    }

    /**
     * Returns and clears this worker's written token; Mailpit must still verify the committed claim
     *
     * @phpstan-impure
     */
    public function takeWrittenClaim(): ?CredentialDeliveryClaimToken
    {
        $claim = $this->writtenClaim;
        $this->writtenClaim = null;

        return $claim;
    }

    /** @inheritDoc */
    public function findDue(DateTimeImmutable $at, int $limit): array
    {
        $base = self::ELIGIBLE;
        $eligible = "CASE WHEN g.status = 'claimed' THEN g.lease_until ELSE g.due_at END";
        $rows = $this->sql->all(
            <<<SQL
            SELECT g.delivery_id, g.user_id, g.revision, g.status, $eligible AS eligible
            $base AND g.expires_at > :at AND $eligible <= :due ORDER BY eligible, g.delivery_id LIMIT :limit
            SQL,
            ['at' => $this->instant($at) ?? '', 'due' => $this->instant($at) ?? '', 'limit' => $this->limit($limit)]
        );

        return array_map(static fn (array $row): DueCredentialDelivery => new DueCredentialDelivery(
            'password_reset',
            PasswordResetDeliveryId::fromString((string) $row['delivery_id']),
            UserId::fromString((string) $row['user_id']),
            new DateTimeImmutable((string) $row['eligible']),
            (int) $row['revision'],
            CredentialDeliveryStatus::from((string) $row['status'])
        ), $rows);
    }

    /** @inheritDoc */
    public function findExpired(DateTimeImmutable $at, int $limit): array
    {
        $base = self::ELIGIBLE;
        $rows = $this->sql->all(
            <<<SQL
            SELECT g.delivery_id, g.user_id, g.revision, g.status, g.expires_at
            $base AND g.expires_at <= :at ORDER BY g.expires_at, g.delivery_id LIMIT :limit
            SQL,
            ['at' => $this->instant($at) ?? '', 'limit' => $this->limit($limit)]
        );

        return array_map(static fn (array $row): ExpiredCredentialDelivery => new ExpiredCredentialDelivery(
            'password_reset',
            PasswordResetDeliveryId::fromString((string) $row['delivery_id']),
            UserId::fromString((string) $row['user_id']),
            null,
            new DateTimeImmutable((string) $row['expires_at']),
            (int) $row['revision'],
            CredentialDeliveryStatus::from((string) $row['status'])
        ), $rows);
    }

    /** @inheritDoc */
    public function getById(PasswordResetGrantId $passwordResetGrantId): ?PasswordResetGrant
    {
        return $this->find('id', $passwordResetGrantId->toString());
    }

    /** @inheritDoc */
    public function getByDeliveryId(PasswordResetDeliveryId $passwordResetDeliveryId): ?PasswordResetGrant
    {
        return $this->find('delivery_id', $passwordResetDeliveryId->toString());
    }

    /** @inheritDoc */
    public function getLatestByUserId(UserId $userId): ?PasswordResetGrant
    {
        return $this->find('user_id', $userId->toString());
    }

    /** @inheritDoc */
    public function add(PasswordResetGrant $passwordResetGrant): bool
    {
        $this->sql->fence();
        if (
            !$this->newGeneration($passwordResetGrant)
            || $this->getLatestByUserId($passwordResetGrant->getUserId()) !== null
        ) {
            return false;
        }

        $this->sql->insert(self::TABLE, $this->record($passwordResetGrant));

        return true;
    }

    /** @inheritDoc */
    public function appendAfterTerminal(PasswordResetGrant $terminalPredecessor, PasswordResetGrant $successor): bool
    {
        $this->sql->fence();
        if (
            $terminalPredecessor->isIssued() || $terminalPredecessor->getDelivery()->hasRecoverableMaterial()
            || !$terminalPredecessor->getUserId()->equals($successor->getUserId())
            || !$this->latestMatches($terminalPredecessor) || !$this->newGeneration($successor)
        ) {
            return false;
        }

        $this->sql->insert(self::TABLE, $this->record($successor));

        return true;
    }

    /** @inheritDoc */
    public function replace(PasswordResetGrant $predecessor, PasswordResetGrant $replacement): bool
    {
        $this->sql->fence();
        if (!$this->latestMatches($predecessor) || !$this->permits($predecessor, $replacement)) {
            return false;
        }

        $this->sql->update(self::TABLE, $predecessor->getId()->toString(), $this->record($replacement));
        $this->writtenClaim = $replacement->getDelivery()->getClaimToken();

        return true;
    }

    /** @inheritDoc */
    public function replaceWithSuccessor(
        PasswordResetGrant $predecessor,
        PasswordResetGrant $terminalPredecessor,
        PasswordResetGrant $successor
    ): bool {
        $this->sql->fence();
        if (
            $terminalPredecessor->isIssued() || !$predecessor->getUserId()->equals($successor->getUserId())
            || !$this->newGeneration($successor) || !$this->replace($predecessor, $terminalPredecessor)
        ) {
            return false;
        }

        $this->sql->insert(self::TABLE, $this->record($successor));

        return true;
    }

    /**
     * Checks for foreign, previously used or non-pristine authority before writes
     */
    private function newGeneration(PasswordResetGrant $grant): bool
    {
        $delivery = $grant->getDelivery();
        if (
            !$grant->isIssued() || $grant->getRevision() !== 0 || !$delivery->hasRecoverableMaterial()
            || $delivery->getStatus() !== CredentialDeliveryStatus::PENDING || $delivery->getAttemptCount() !== 0
            || $delivery->getLastAttemptAt() !== null || $delivery->getLastOutcomeAt() !== null
            || $delivery->getLastFailure() !== null || $delivery->getDueAt() >= $grant->getExpiresAt()
            || !$this->currentAuthority($grant)
        ) {
            return false;
        }

        return $this->sql->all(
            <<<'SQL'
            SELECT 1 FROM account_password_reset WHERE id = :id OR delivery_id = :delivery
                OR (user_id = :user AND credential_hash = :digest) LIMIT 1
            SQL,
            [
                'id'       => $grant->getId()->toString(),
                'delivery' => $delivery->getId()->toString(),
                'user'     => $grant->getUserId()->toString(),
                'digest'   => $grant->getCredentialHash()
            ]
        ) === [];
    }

    /**
     * Verifies the recovery authority and immutable destination under the writer fence
     */
    private function currentAuthority(PasswordResetGrant $grant): bool
    {
        $user = new PendingAccountUsers($this->sql)->getById($grant->getUserId());

        return $user !== null && $grant->isAuthorizedBy($user)
            && $user->getEmail()->canonical() === $grant->getDelivery()->getEmail()->canonical();
    }

    /**
     * Checks that the predecessor exactly matches the latest stored generation
     */
    private function latestMatches(PasswordResetGrant $grant): bool
    {
        $latest = $this->getLatestByUserId($grant->getUserId());

        return $latest !== null && $this->record($latest) === $this->record($grant);
    }

    /**
     * Rebuilds the proposed transition with the released aggregate before comparing complete state
     */
    private function permits(PasswordResetGrant $before, PasswordResetGrant $after): bool
    {
        if (!$before->isIssued() || $after->getRevision() !== $before->getRevision() + 1) {
            return false;
        }

        try {
            $revoked = $after->getRevokedAt();
            $consumed = $after->getConsumedAt();
            $allowed = match (true) {
                $revoked !== null => $before->revoke($revoked),
                !$this->currentAuthority($before) => null,
                $consumed !== null => $before->isUsableAt($consumed) ? $before->consume($consumed) : null,
                default => $this->deliveryTransition($before, $after)
            };

            return $allowed !== null && $this->record($allowed) === $this->record($after);
        } catch (CredentialDeliveryTransitionException) {
            return false;
        }
    }

    /**
     * Builds one claim, expiry, or outcome from exact delivery state
     */
    private function deliveryTransition(PasswordResetGrant $before, PasswordResetGrant $after): ?PasswordResetGrant
    {
        $delivery = $after->getDelivery();
        $status = $delivery->getStatus();
        $claim = $delivery->getClaimToken();
        $claimed = $delivery->getClaimedAt();
        $lease = $delivery->getLeaseUntil();
        if ($status === CredentialDeliveryStatus::CLAIMED && $claim !== null && $claimed !== null && $lease !== null) {
            return $before->claimDelivery($claim, $claimed, $lease);
        }

        if ($status === CredentialDeliveryStatus::EXPIRED) {
            $expired = $before->expireDeliveryAt($before->getExpiresAt());
            if ($this->record($expired) === $this->record($after)) {
                return $expired;
            }
        }

        $claim = $before->getDelivery()->getClaimToken();
        $outcome = $delivery->getLastOutcomeAt();
        $failure = $delivery->getLastFailure();
        if ($claim === null || $outcome === null) {
            return null;
        }

        return match ($status) {
            CredentialDeliveryStatus::DELIVERED => $before->confirmDelivery($claim, $outcome),
            CredentialDeliveryStatus::PERMANENT_FAILURE => $before->failDeliveryPermanently($claim, $outcome),
            CredentialDeliveryStatus::RETRY_PENDING, CredentialDeliveryStatus::EXPIRED =>
                $failure === null ? null : $before->failDelivery($claim, $outcome, $failure),
            default => null
        };
    }

    /**
     * Reads one exact or latest generation
     */
    private function find(string $column, string $id): ?PasswordResetGrant
    {
        $rows = $this->sql->all(
            "SELECT * FROM account_password_reset WHERE $column = :id ORDER BY generation DESC LIMIT 1",
            ['id' => $id]
        );

        return isset($rows[0]) ? StoredPasswordResetGrant::restore($rows[0]) : null;
    }

    /**
     * Validates the bounded scan size
     */
    private function limit(int $limit): int
    {
        if ($limit < 1 || $limit > 100) {
            throw new LogicException('Reset delivery scans require a limit from 1 to 100.');
        }

        return $limit;
    }

    /**
     * Returns the exact stored security state, including both immutable authority values
     *
     * @return array<string, scalar|null>
     */
    private function record(PasswordResetGrant $grant): array
    {
        $delivery = $grant->getDelivery();

        return [
            'id'                       => $grant->getId()->toString(),
            'user_id'                  => $grant->getUserId()->toString(),
            'credential_hash'          => $grant->getCredentialHash(),
            'authentication_version'   => $grant->getAuthority()->getAuthenticationVersion(),
            'canonical_email_revision' => $grant->getAuthority()->getCanonicalEmailRevision(),
            'expires_at'               => $this->instant($grant->getExpiresAt()),
            'consumed_at'              => $this->instant($grant->getConsumedAt()),
            'revoked_at'               => $this->instant($grant->getRevokedAt()),
            'revision'                 => $grant->getRevision(),
            'delivery_id'              => $delivery->getId()->toString(),
            'email'                    => $delivery->getEmail()->canonical(),
            'ciphertext'               => $delivery->getEncryptedMaterial()?->reveal(),
            'due_at'                   => $this->instant($delivery->getDueAt()),
            'status'                   => $delivery->getStatus()->value,
            'claim_token'              => $delivery->getClaimToken()?->toString(),
            'claimed_at'               => $this->instant($delivery->getClaimedAt()),
            'lease_until'              => $this->instant($delivery->getLeaseUntil()),
            'attempts'                 => $delivery->getAttemptCount(),
            'last_attempt_at'          => $this->instant($delivery->getLastAttemptAt()),
            'last_outcome_at'          => $this->instant($delivery->getLastOutcomeAt()),
            'last_failure'             => $delivery->getLastFailure()?->value
        ];
    }

    /**
     * Normalizes optional SQL timestamps without losing precision
     */
    private function instant(?DateTimeImmutable $at): ?string
    {
        return $at?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP');
    }
}
