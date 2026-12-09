<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditAction;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidence;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidenceRepository;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditUserOutcome;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditUserRevisions;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditUserRoleOutcome;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;

/**
 * Class FirstAdministratorReservation
 *
 * Advances the reservation with the owning audit write, not a later acknowledgment.
 */
final readonly class FirstAdministratorReservation implements AuditEvidenceRepository
{
    private const string TABLE = 'account_first_administrator';

    /**
     * Constructs FirstAdministratorReservation
     */
    public function __construct(
        private AccountSql $sql,
        private PendingAccountUsers $users,
        private BootstrapInvitations $invitations,
        private AuditEvidenceRepository $audit
    ) {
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
     * Validates the reserved identity and each committed stage against its actual writes and audit
     *
     * @param array<string, mixed> $row
     */
    public function verify(array $row, EmailAddress $email, RoleId $role): string
    {
        if ($row['email'] !== $email->canonical() || $row['role_id'] !== $role->toString()) {
            throw new LogicException('Only the original reservation may resume.');
        }

        $id = UserId::fromString((string) $row['user_id']);
        $user = $this->users->getById($id);
        $grant = $this->invitations->getLatestByUserId($id);
        $phase = (string) $row['phase'];
        if ($phase === 'reserved') {
            if (
                $user !== null || $grant !== null || $this->users->hasRoleAssignment($role)
                || $this->users->getByEmail($email) !== null
            ) {
                throw new LogicException('The reserved bootstrap has inconsistent issuance evidence.');
            }

            return $phase;
        }

        if (
            $user === null || $grant === null || !$grant->isIssued() || $user->getEmail()->canonical() !== $row['email']
            || $grant->getDelivery()->getEmail()->canonical() !== $row['email']
            || $grant->getOrigin() !== ActivationOrigin::PRIVATE_INVITATION
            || $grant->getDelivery()->getId()->toString() !== $row['delivery_id']
        ) {
            throw new LogicException('The durable invitation does not match the reservation.');
        }

        $initial = AuditUserRevisions::fromUser(User::invite($id, $email, $user->getCreatedAt()));
        $invited = $this->readAudit($row, 'invitation_audit_id', AuditAction::USER_INVITED)->getFacts();
        $issued = $invited instanceof AuditUserOutcome ? $invited->getGrantAfter()?->toArray() : null;
        if (
            !$invited instanceof AuditUserOutcome || $invited->getAfter()->toArray() !== $initial->toArray()
            || $issued === null || $issued['revision'] !== 0 || $issued['id'] !== $grant->getId()->toString()
            || $issued['delivery_id'] !== $row['delivery_id']
        ) {
            throw new LogicException('The original invitation audit cannot be verified.');
        }

        $expectedUsers = $phase === 'invited' ? [] : [['user_id' => $id->toString()]];
        $roleUsers = $this->sql->all(
            'SELECT user_id FROM account_user_role WHERE role_id = :id',
            ['id' => (string) $row['role_id']]
        );
        $expectedAssignments = (int) ($phase !== 'invited');
        if (
            $roleUsers !== $expectedUsers || $user->getAuthorizationAssignmentRevision() !== $expectedAssignments
            || count($user->getRoleIds()) !== $expectedAssignments
        ) {
            throw new LogicException('The reserved Role assignment is inconsistent.');
        }

        if ($phase !== 'invited') {
            $assigned = $this->readAudit($row, 'assignment_audit_id', AuditAction::USER_ROLE_ASSIGNED)->getFacts();
            if (
                !$assigned instanceof AuditUserRoleOutcome || !$assigned->getRoleId()->equals($role)
                || $assigned->getBefore()->toArray() !== $initial->toArray()
                || $assigned->getAfter()->toArray() !== AuditUserRevisions::fromUser($user)->toArray()
            ) {
                throw new LogicException('The Role assignment audit cannot be verified.');
            }
        }

        return $phase;
    }

    /**
     * Records completion only after the owning transaction has verified all preceding stages
     */
    public function complete(UserId $user): void
    {
        $this->advance($user->toString(), ['phase' => 'complete']);
    }

    /** @inheritDoc */
    public function add(AuditEvidence $evidence): void
    {
        $row = $this->current();
        $facts = $evidence->getFacts();
        if ($row === null || !$this->matches($evidence, $row)) {
            throw new LogicException('The bootstrap audit does not belong to the confirmed reservation.');
        }

        if (
            $row['phase'] === 'reserved' && $evidence->action() === AuditAction::USER_INVITED
            && $facts instanceof AuditUserOutcome && $facts->getGrantAfter() !== null
        ) {
            $changes = [
                'phase'               => 'invited',
                'invitation_audit_id' => $evidence->getId()->toString(),
                'delivery_id'         => $facts->getGrantAfter()->toArray()['delivery_id']
            ];
        } elseif (
            $row['phase'] === 'invited' && $evidence->action() === AuditAction::USER_ROLE_ASSIGNED
            && $facts instanceof AuditUserRoleOutcome && $facts->getRoleId()->toString() === $row['role_id']
        ) {
            $changes = ['phase' => 'assigned', 'assignment_audit_id' => $evidence->getId()->toString()];
        } else {
            throw new LogicException('The audit does not advance the expected bootstrap stage.');
        }

        $this->audit->add($evidence);
        $this->advance((string) $row['user_id'], $changes);
    }

    /**
     * Updates only the reservation for the known owning identity
     *
     * @phpstan-param array<string, string> $changes
     */
    private function advance(string $user, array $changes): void
    {
        $this->sql->update(self::TABLE, $user, $changes, 'user_id');
    }

    /**
     * Reads and validates the named audit from durable storage, never reconstructs missing audit
     *
     * @param array<string, mixed> $row
     */
    private function readAudit(array $row, string $column, AuditAction $action): AuditEvidence
    {
        $id = (string) $row[$column];
        $record = $this->sql->all('SELECT evidence FROM account_audit WHERE id = :id', ['id' => $id])[0] ?? [];
        $payload = json_decode((string) ($record['evidence'] ?? 'null'), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($payload)) {
            throw new LogicException('Missing durable bootstrap audit.');
        }

        $evidence = AuditEvidence::fromArray($payload);
        if (
            $evidence->getId()->toString() !== $id || $evidence->action() !== $action
            || !$this->matches($evidence, $row)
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
