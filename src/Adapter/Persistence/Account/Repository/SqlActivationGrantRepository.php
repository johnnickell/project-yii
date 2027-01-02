<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account\Repository;

use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\StoredInvitationGrant;
use DateTimeImmutable;
use DateTimeZone;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDelivery;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Exception\ActivationDeliveryNotRetryableException;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\DueCredentialDelivery;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\Exception\CredentialDeliveryTransitionException;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\ExpiredCredentialDelivery;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use LogicException;

/**
 * Class SqlActivationGrantRepository
 *
 * Keeps complete invitation generations on the owning transaction.
 */
final readonly class SqlActivationGrantRepository implements ActivationGrantRepository
{
    private const string ELIGIBLE = <<<'SQL'
        FROM account_activation_grant g
        LEFT JOIN account_bootstrap_evidence b ON b.user_id = g.user_id
        JOIN account_user u ON u.id = g.user_id
        WHERE (
            (b.marked = g.bootstrap AND (g.bootstrap OR b.delivery_id = g.delivery_id))
            OR (b.user_id IS NULL AND NOT g.bootstrap AND NOT EXISTS (
                SELECT 1 FROM account_first_administrator legacy WHERE legacy.user_id = g.user_id
            ))
        )
            AND u.state = 'pending_activation' AND u.email = g.email
            AND g.consumed_at IS NULL AND g.revoked_at IS NULL AND g.ciphertext IS NOT NULL
            AND g.status IN ('pending', 'retry_pending', 'claimed')
            AND NOT EXISTS (SELECT 1 FROM account_activation_grant newer
                WHERE newer.user_id = g.user_id AND newer.generation > g.generation)
        SQL;

    /**
     * Constructs SqlActivationGrantRepository
     */
    public function __construct(private AccountSql $sql)
    {
    }

    /** @inheritDoc */
    public function findDue(DateTimeImmutable $at, int $limit): array
    {
        $eligibility = "CASE WHEN g.status = 'claimed' THEN g.lease_until ELSE g.due_at END";
        $base = self::ELIGIBLE;
        $rows = $this->scan(
            <<<SQL
            SELECT g.delivery_id, g.user_id, g.revision, g.status, $eligibility AS eligible
            $base AND g.expires_at > :at AND $eligibility <= :due ORDER BY eligible, g.delivery_id LIMIT :limit
            SQL,
            ['at' => $this->time($at), 'due' => $this->time($at), 'limit' => $limit]
        );

        return array_map(static fn (array $row): DueCredentialDelivery => new DueCredentialDelivery(
            'activation',
            ActivationDeliveryId::fromString((string) $row['delivery_id']),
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
        $rows = $this->scan(
            <<<SQL
            SELECT g.delivery_id, g.user_id, g.revision, g.status, g.expires_at
            $base AND g.expires_at <= :at ORDER BY g.expires_at, g.delivery_id LIMIT :limit
            SQL,
            ['at' => $this->time($at), 'limit' => $limit]
        );

        return array_map(static fn (array $row): ExpiredCredentialDelivery => new ExpiredCredentialDelivery(
            'activation',
            ActivationDeliveryId::fromString((string) $row['delivery_id']),
            UserId::fromString((string) $row['user_id']),
            null,
            new DateTimeImmutable((string) $row['expires_at']),
            (int) $row['revision'],
            CredentialDeliveryStatus::from((string) $row['status'])
        ), $rows);
    }

    /**
     * Returns bootstrap receipt or autonomous worker attribution for the exact eligible generation
     */
    public function findCommittedActor(
        UserId $userId,
        ActivationDeliveryId $deliveryId,
        int $revision,
        SystemId $workerActor
    ): ?SystemId {
        $base = self::ELIGIBLE;
        $row = $this->sql->all(
            "SELECT b.system_id $base AND g.user_id = :user AND g.delivery_id = :delivery AND g.revision = :revision",
            ['user' => $userId->toString(), 'delivery' => $deliveryId->toString(), 'revision' => $revision]
        )[0] ?? null;

        if ($row === null) {
            return null;
        }

        return $row['system_id'] === null ? $workerActor : SystemId::fromString((string) $row['system_id']);
    }

    /** @inheritDoc */
    public function getById(ActivationGrantId $activationGrantId): ?ActivationGrant
    {
        return $this->find('id', $activationGrantId->toString());
    }

    /** @inheritDoc */
    public function getByDeliveryId(ActivationDeliveryId $activationDeliveryId): ?ActivationGrant
    {
        return $this->find('delivery_id', $activationDeliveryId->toString());
    }

    /** @inheritDoc */
    public function getLatestByUserId(UserId $userId): ?ActivationGrant
    {
        return $this->find('user_id', $userId->toString());
    }

    /** @inheritDoc */
    public function add(ActivationGrant $activationGrant): bool
    {
        $this->sql->fence();
        if (!$this->isPristine($activationGrant) || $this->getLatestByUserId($activationGrant->getUserId()) !== null) {
            return false;
        }

        $this->sql->insert('account_activation_grant', $this->record($activationGrant));

        return true;
    }

    /** @inheritDoc */
    public function replace(ActivationGrant $predecessor, ActivationGrant $replacement): bool
    {
        $this->sql->fence();
        $current = $this->getLatestByUserId($predecessor->getUserId());
        if (
            $current === null || !$predecessor->isIssued() || $replacement->isRevoked()
            || $this->record($current) !== $this->record($predecessor)
        ) {
            return false;
        }

        $permitted = $this->transition($current, $replacement);
        if ($permitted === null || !$permitted->sameStateAs($replacement)) {
            return false;
        }

        if (
            $replacement->getDelivery()->getStatus() === CredentialDeliveryStatus::CLAIMED && $this->sql->all(
                <<<'SQL'
                SELECT id FROM account_user
                WHERE id = :id AND state = 'pending_activation' AND email = :email FOR UPDATE
                SQL,
                ['id' => $current->getUserId()->toString(), 'email' => $current->getDelivery()->getEmail()->canonical()]
            ) === []
        ) {
            return false;
        }

        $this->sql->update('account_activation_grant', $current->getId()->toString(), $this->record($replacement));

        return true;
    }

    /** @inheritDoc */
    public function replaceWithSuccessor(
        ActivationGrant $predecessor,
        ActivationGrant $terminalPredecessor,
        ActivationGrant $successor
    ): bool {
        $this->sql->fence();
        $current = $this->getLatestByUserId($predecessor->getUserId());
        $revokedAt = $terminalPredecessor->getRevokedAt();
        if (
            $current === null || !$current->sameStateAs($predecessor) || !$current->isIssued() || $revokedAt === null
            || !$current->revoke($revokedAt)->sameStateAs($terminalPredecessor)
            || !$successor->getUserId()->equals($current->getUserId())
            || $successor->isBootstrap() !== $current->isBootstrap()
            || !$this->isPristine($successor)
            || $this->sql->all(
                <<<'SQL'
                SELECT id FROM account_activation_grant
                WHERE id = :id OR delivery_id = :delivery OR credential_hash = :hash
                SQL,
                [
                    'id'       => $successor->getId()->toString(),
                    'delivery' => $successor->getDelivery()->getId()->toString(),
                    'hash'     => $successor->getCredentialHash()
                ]
            ) !== []
        ) {
            return false;
        }

        if (
            $current->isBootstrap() && (
            $current->getDelivery()->getStatus() !== CredentialDeliveryStatus::PERMANENT_FAILURE
            || $current->getDelivery()->getEmail()->canonical() !== $successor->getDelivery()->getEmail()->canonical()
            || !$this->isUnexpiredForReplacement($current)
            )
        ) {
            return false;
        }

        $this->sql->update(
            'account_activation_grant',
            $current->getId()->toString(),
            $this->record($terminalPredecessor)
        );
        $this->sql->insert('account_activation_grant', $this->record($successor));

        return true;
    }

    /** @inheritDoc */
    public function addSuccessor(ActivationGrant $successor): bool
    {
        throw new LogicException('Invitation replacement is not configured.');
    }

    /**
     * Checks fresh time after the writer fence has acquired the grant table lock
     */
    private function isUnexpiredForReplacement(ActivationGrant $predecessor): bool
    {
        return ($this->sql->all(
            'SELECT expires_at > clock_timestamp() AS unexpired FROM account_activation_grant WHERE id = :id',
            ['id' => $predecessor->getId()->toString()]
        )[0]['unexpired'] ?? null) === true;
    }

    /**
     * Checks the initial state shared by issuance and guarded replacement
     */
    private function isPristine(ActivationGrant $grant): bool
    {
        $delivery = $grant->getDelivery();
        $material = $delivery->getEncryptedMaterial();

        return $grant->getOrigin() === ActivationOrigin::PRIVATE_INVITATION && $grant->isIssued()
            && $grant->getRevision() === 0 && $material !== null && $delivery->sameStateAs(ActivationDelivery::create(
                $delivery->getId(),
                $grant->getUserId(),
                $delivery->getEmail(),
                $material->reveal(),
                $grant->getExpiresAt(),
                $delivery->getDueAt()
            ));
    }

    /**
     * Checks the exact package transition to reject a fabricated same-generation snapshot
     */
    private function transition(ActivationGrant $current, ActivationGrant $replacement): ?ActivationGrant
    {
        $before = $current->getDelivery();
        $after = $replacement->getDelivery();
        $claim = $before->getClaimToken();
        $outcomeAt = $after->getLastOutcomeAt();
        $consumedAt = $replacement->getConsumedAt();
        if ($consumedAt !== null) {
            return $current->isUsableAt($consumedAt) ? $current->consume($consumedAt) : null;
        }

        try {
            if ($after->getStatus() === CredentialDeliveryStatus::PENDING) {
                return $current->requestDeliveryRetry();
            }

            if ($after->getStatus() === CredentialDeliveryStatus::CLAIMED) {
                $token = $after->getClaimToken();
                $at = $after->getClaimedAt();
                $lease = $after->getLeaseUntil();

                $completeClaim = $token !== null && $at !== null && $lease !== null;

                return $completeClaim ? $current->claimDelivery($token, $at, $lease) : null;
            }

            if ($after->getStatus() === CredentialDeliveryStatus::EXPIRED) {
                // Direct expiry preserves the predecessor's last outcome, not the cleanup timestamp.
                $expired = $current->expireDeliveryAt($before->getExpiresAt());
                if ($expired !== $current && $this->record($expired) === $this->record($replacement)) {
                    return $expired;
                }
            }

            if ($claim === null || $outcomeAt === null) {
                return null;
            }

            $failure = $after->getLastFailure();

            return match ($after->getStatus()) {
                CredentialDeliveryStatus::DELIVERED => $current->confirmDelivery($claim, $outcomeAt),
                CredentialDeliveryStatus::PERMANENT_FAILURE => $current->failDeliveryPermanently($claim, $outcomeAt),
                CredentialDeliveryStatus::RETRY_PENDING, CredentialDeliveryStatus::EXPIRED =>
                    $failure === null ? null : $current->failDelivery($claim, $outcomeAt, $failure),
                default => null
            };
        } catch (ActivationDeliveryNotRetryableException | CredentialDeliveryTransitionException) {
            return null;
        }
    }

    /**
     * Reads a bounded ordered page of non-sensitive work
     *
     * @phpstan-param array{at: string, limit: int, due?: string} $parameters
     * @phpstan-return list<array<string, mixed>>
     */
    private function scan(string $sql, array $parameters): array
    {
        if ($parameters['limit'] < 1) {
            throw new LogicException('Delivery scan requires a positive limit.');
        }

        return $this->sql->all($sql, $parameters);
    }

    /**
     * Finds one exact generation without exposing it outside the account composition
     */
    private function find(string $column, string $value): ?ActivationGrant
    {
        $rows = $this->sql->all(
            "SELECT * FROM account_activation_grant WHERE $column = :value ORDER BY generation DESC LIMIT 1",
            ['value' => $value]
        );
        $row = $rows[0] ?? null;

        return $row === null ? null : StoredInvitationGrant::restore($row);
    }

    /**
     * Serializes complete authority and delivery state for exact comparison and persistence
     *
     * @return array<string, scalar|null>
     */
    private function record(ActivationGrant $grant): array
    {
        $delivery = $grant->getDelivery();

        return [
            'id'              => $grant->getId()->toString(),
            'user_id'         => $grant->getUserId()->toString(),
            'origin'          => $grant->getOrigin()->value,
            'credential_hash' => $grant->getCredentialHash(),
            'expires_at'      => $this->time($grant->getExpiresAt()),
            'consumed_at'     => $this->optionalTime($grant->getConsumedAt()),
            'revoked_at'      => $this->optionalTime($grant->getRevokedAt()),
            'revision'        => $grant->getRevision(),
            'bootstrap'       => $grant->isBootstrap(),
            'delivery_id'     => $delivery->getId()->toString(),
            'email'           => $delivery->getEmail()->canonical(),
            'ciphertext'      => $delivery->getEncryptedMaterial()?->reveal(),
            'due_at'          => $this->time($delivery->getDueAt()),
            'status'          => $delivery->getStatus()->value,
            'claim_token'     => $delivery->getClaimToken()?->toString(),
            'claimed_at'      => $this->optionalTime($delivery->getClaimedAt()),
            'lease_until'     => $this->optionalTime($delivery->getLeaseUntil()),
            'attempts'        => $delivery->getAttemptCount(),
            'last_attempt_at' => $this->optionalTime($delivery->getLastAttemptAt()),
            'last_outcome_at' => $this->optionalTime($delivery->getLastOutcomeAt()),
            'last_failure'    => $delivery->getLastFailure()?->value
        ];
    }

    /**
     * Normalizes SQL timestamps without losing instant precision
     */
    private function time(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP');
    }

    /**
     * Returns an optional timestamp without filling in absent state
     */
    private function optionalTime(?DateTimeImmutable $at): ?string
    {
        return $at === null ? null : $this->time($at);
    }
}
