<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account\Repository;

use App\Adapter\Persistence\Account\AccountSql;
use App\Domain\AccessControl\Bootstrap\FirstAdministratorReservationStore;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditAction;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidence;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditUserOutcome;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditUserRevisions;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditUserRoleOutcome;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;

/**
 * Class FirstAdministratorReservation
 *
 * Reads bootstrap progress from committed package writes and their restricted audit.
 */
final readonly class FirstAdministratorReservation implements FirstAdministratorReservationStore
{
    private const string TABLE = 'account_first_administrator';

    /**
     * Constructs FirstAdministratorReservation
     */
    public function __construct(
        private AccountSql $sql,
        private PendingAccountUsers $users,
        private BootstrapInvitations $invitations
    ) {
    }

    /** @inheritDoc */
    public function exclusively(callable $operation): void
    {
        $this->sql->requireSchema();
        $this->sql->firstAdministratorLock($operation);
    }

    /**
     * Writes the original confirmed identity before dispatching any package command
     */
    public function reserve(EmailAddress $email, RoleId $role): void
    {
        if ($this->users->hasRoleAssignment($role) || $this->users->getByEmail($email) !== null) {
            throw new LogicException('An existing account or administrator conflicts with bootstrap.');
        }

        $this->sql->insert(self::TABLE, [
            'singleton' => true,
            'user_id'   => UserId::generate()->toString(),
            'email'     => $email->canonical(),
            'actor_id'  => SystemId::generate()->toString(),
            'role_id'   => $role->toString(),
            'phase'     => 'reserved'
        ]);
    }

    /**
     * Reads the one committed reservation on the current connection
     *
     * @return array<string, mixed>|null
     */
    public function current(): ?array
    {
        return $this->sql->all('SELECT * FROM account_first_administrator WHERE singleton')[0] ?? null;
    }

    /**
     * Derives recoverable progress, including package commits that were not yet acknowledged
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public function verify(array $row, EmailAddress $email, RoleId $role): array
    {
        if ($row['email'] !== $email->canonical() || $row['role_id'] !== $role->toString()) {
            throw new LogicException('Only the original reservation may resume.');
        }

        $id = UserId::fromString((string) $row['user_id']);
        $user = $this->users->getById($id);
        $grant = $this->invitations->getLatestByUserId($id);
        $phase = $row['phase'];
        $invitation = $this->readAudit($row, 'invitation_audit_id', AuditAction::USER_INVITED);
        $assignment = $this->readAudit($row, 'assignment_audit_id', AuditAction::USER_ROLE_ASSIGNED);
        if ($invitation === null) {
            if (
                $phase !== 'reserved' || $user !== null || $grant !== null || $assignment !== null
                || $this->users->hasRoleAssignment($role) || $this->users->getByEmail($email) !== null
            ) {
                throw new LogicException('The reserved bootstrap has inconsistent issuance evidence.');
            }

            return $row;
        }

        $delivery = $grant?->getDelivery();
        $deliveryId = $delivery?->getId()->toString();
        if (
            $user === null || $grant === null || $delivery === null || !$grant->isIssued()
            || $user->getEmail()->canonical() !== $row['email'] || $delivery->getEmail()->canonical() !== $row['email']
            || $grant->getOrigin() !== ActivationOrigin::PRIVATE_INVITATION
            || ($phase !== 'reserved' && $deliveryId !== $row['delivery_id'])
            || ($phase === 'reserved' && isset($row['delivery_id']))
        ) {
            throw new LogicException('The durable invitation does not match the reservation.');
        }

        if (
            $phase !== 'complete' && (
                $grant->getRevision() !== 0 || $delivery->getStatus() !== CredentialDeliveryStatus::PENDING
                || !$delivery->hasRecoverableMaterial() || $delivery->getDueAt() != $user->getCreatedAt()
                || $delivery->getAttemptCount() !== 0 || $delivery->getLastAttemptAt() !== null
                || $delivery->getClaimToken() !== null || $delivery->getClaimedAt() !== null
                || $delivery->getLeaseUntil() !== null || $delivery->getLastOutcomeAt() !== null
                || $delivery->getLastFailure() !== null
            )
        ) {
            throw new LogicException('Delivery state advanced before the bootstrap was complete.');
        }

        $initial = AuditUserRevisions::fromUser(User::invite($id, $email, $user->getCreatedAt()));
        $invited = $invitation->getFacts();
        $issued = $invited instanceof AuditUserOutcome ? $invited->getGrantAfter()?->toArray() : null;
        if (
            !$invited instanceof AuditUserOutcome || $invited->getAfter()->toArray() !== $initial->toArray()
            || $issued === null || $issued['revision'] !== 0 || $issued['id'] !== $grant->getId()->toString()
            || $issued['delivery_id'] !== $deliveryId
        ) {
            throw new LogicException('The original invitation audit cannot be verified.');
        }

        $expectedUsers = $assignment === null ? [] : [['user_id' => $id->toString()]];
        $roleUsers = $this->sql->all(
            'SELECT user_id FROM account_user_role WHERE role_id = :id',
            ['id' => (string) $row['role_id']]
        );
        $expectedAssignments = (int) ($assignment !== null);
        if (
            ($phase === 'reserved' && $assignment !== null)
            || $roleUsers !== $expectedUsers || $user->getAuthorizationAssignmentRevision() !== $expectedAssignments
            || count($user->getRoleIds()) !== $expectedAssignments
        ) {
            throw new LogicException('The reserved Role assignment is inconsistent.');
        }

        if ($assignment !== null) {
            $assigned = $assignment->getFacts();
            if (
                !$assigned instanceof AuditUserRoleOutcome || !$assigned->getRoleId()->equals($role)
                || $assigned->getBefore()->toArray() !== $initial->toArray()
                || $assigned->getAfter()->toArray() !== AuditUserRevisions::fromUser($user)->toArray()
            ) {
                throw new LogicException('The Role assignment audit cannot be verified.');
            }
        }

        $row['phase'] = match (true) {
            $phase === 'complete' => 'complete',
            $assignment !== null => 'assigned',
            default => 'invited'
        };
        $row['delivery_id'] = $deliveryId;
        $row['invitation_audit_id'] = $invitation->getId()->toString();
        $row['assignment_audit_id'] = $assignment?->getId()->toString();

        return $row;
    }

    /**
     * Records progress that bootstrap has verified under the shared fence
     *
     * @param array<string, mixed> $verified
     */
    public function acknowledge(array $verified, string $phase): void
    {
        $this->sql->update(self::TABLE, (string) $verified['user_id'], [
            'phase'               => $phase,
            'delivery_id'         => (string) $verified['delivery_id'],
            'invitation_audit_id' => (string) $verified['invitation_audit_id'],
            'assignment_audit_id' => $phase === 'complete' ? (string) $verified['assignment_audit_id'] : null
        ], 'user_id');
    }

    /**
     * Finds the unique committed outcome, even if the reservation never recorded its audit ID
     *
     * @param array<string, mixed> $row
     */
    private function readAudit(array $row, string $column, AuditAction $action): ?AuditEvidence
    {
        $id = (string) ($row[$column] ?? '');
        $records = $this->sql->all(
            <<<'SQL'
            SELECT id, evidence FROM account_audit
            WHERE evidence->>'action' = :action
              AND (evidence->'actor'->>'id' = :actor OR evidence->'subject'->>'id' = :subject)
            LIMIT 2
            SQL,
            ['action' => $action->value, 'actor' => (string) $row['actor_id'], 'subject' => (string) $row['user_id']]
        );
        if ($records === [] && $id === '') {
            return null;
        }

        $record = $records[0] ?? [];
        $payload = json_decode((string) ($record['evidence'] ?? 'null'), true, flags: JSON_THROW_ON_ERROR);
        if (count($records) !== 1 || !is_array($payload)) {
            throw new LogicException('Missing or ambiguous durable bootstrap audit.');
        }

        $evidence = AuditEvidence::fromArray($payload);
        if (
            $evidence->getId()->toString() !== $record['id'] || ($id !== '' && $record['id'] !== $id)
            || $evidence->action() !== $action || !$this->matches($evidence, $row)
        ) {
            throw new LogicException('Unexpected durable bootstrap audit.');
        }

        return $evidence;
    }

    /**
     * Checks the originating system actor and exact User subject
     *
     * @phpstan-param array<string, mixed> $row
     */
    private function matches(AuditEvidence $evidence, array $row): bool
    {
        return $evidence->actorId() instanceof SystemId && $evidence->actorId()->toString() === $row['actor_id']
            && $evidence->getSubject()->getId() instanceof UserId
            && $evidence->getSubject()->getId()->toString() === $row['user_id']
            && $evidence->getCorrelation() !== null;
    }
}
