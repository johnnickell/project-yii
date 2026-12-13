<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account\Repository;

use App\Adapter\Persistence\Account\AccountSql;
use App\Domain\AccessControl\Bootstrap\FirstAdministratorPhase;
use App\Domain\AccessControl\Bootstrap\FirstAdministratorReservationStore;
use App\Domain\AccessControl\Bootstrap\ReservedAdministrator;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditAction;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidence;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidenceId;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;

/**
 * Class SqlFirstAdministratorReservationStore
 *
 * Maps the reservation and its committed evidence from PostgreSQL.
 */
final readonly class SqlFirstAdministratorReservationStore implements FirstAdministratorReservationStore
{
    private const string TABLE = 'account_first_administrator';

    /**
     * Constructs SqlFirstAdministratorReservationStore
     */
    public function __construct(
        private AccountSql $sql,
        private SqlUserRepository $users,
        private SqlActivationGrantRepository $invitations
    ) {
    }

    /** @inheritDoc */
    public function exclusively(callable $operation): void
    {
        $this->sql->requireSchema();
        $this->sql->firstAdministratorLock($operation);
    }

    /** @inheritDoc */
    public function reserve(ReservedAdministrator $reservation): void
    {
        $this->sql->insert(self::TABLE, [
            'singleton' => true,
            'user_id'   => $reservation->getUserId()->toString(),
            'email'     => $reservation->getEmail()->canonical(),
            'actor_id'  => $reservation->getActorId()->toString(),
            'role_id'   => $reservation->getRoleId()->toString(),
            'phase'     => $reservation->getPhase()->value
        ]);
    }

    /** @inheritDoc */
    public function current(): ?ReservedAdministrator
    {
        $row = $this->sql->all(
            <<<'SQL'
            SELECT user_id, email, actor_id, role_id, phase, delivery_id, invitation_audit_id, assignment_audit_id
            FROM account_first_administrator WHERE singleton
            SQL
        )[0] ?? null;
        if ($row === null) {
            return null;
        }

        $invitation = $row['invitation_audit_id'] ?? null;
        $assignment = $row['assignment_audit_id'] ?? null;

        return new ReservedAdministrator(
            UserId::fromString((string) $row['user_id']),
            EmailAddress::fromString((string) $row['email']),
            SystemId::fromString((string) $row['actor_id']),
            RoleId::fromString((string) $row['role_id']),
            FirstAdministratorPhase::from((string) $row['phase']),
            isset($row['delivery_id']) ? ActivationDeliveryId::fromString((string) $row['delivery_id']) : null,
            $invitation === null ? null : AuditEvidenceId::fromString((string) $invitation),
            $assignment === null ? null : AuditEvidenceId::fromString((string) $assignment)
        );
    }

    /** @inheritDoc */
    public function hasRoleHolder(RoleId $role): bool
    {
        return $this->users->hasRoleAssignment($role);
    }

    /** @inheritDoc */
    public function hasUserWithEmail(EmailAddress $email): bool
    {
        return $this->users->getByEmail($email) !== null;
    }

    /** @inheritDoc */
    public function user(UserId $id): ?User
    {
        return $this->users->getById($id);
    }

    /** @inheritDoc */
    public function grant(UserId $id): ?ActivationGrant
    {
        return $this->invitations->getLatestByUserId($id);
    }

    /** @inheritDoc */
    public function audit(ReservedAdministrator $reservation, AuditAction $action): ?AuditEvidence
    {
        $records = $this->sql->all(
            <<<'SQL'
            SELECT id, evidence FROM account_audit
            WHERE evidence->>'action' = :action
              AND (evidence->'actor'->>'id' = :actor OR evidence->'subject'->>'id' = :subject)
            LIMIT 2
            SQL,
            [
                'action'  => $action->value,
                'actor'   => $reservation->getActorId()->toString(),
                'subject' => $reservation->getUserId()->toString()
            ]
        );
        if ($records === []) {
            return null;
        }

        $record = $records[0];
        $payload = json_decode((string) $record['evidence'], true, flags: JSON_THROW_ON_ERROR);
        if (count($records) !== 1 || !is_array($payload)) {
            throw new LogicException('Missing or ambiguous durable bootstrap audit.');
        }

        $evidence = AuditEvidence::fromArray($payload);
        if ($evidence->getId()->toString() !== $record['id']) {
            throw new LogicException('Unexpected durable bootstrap audit.');
        }

        return $evidence;
    }

    /** @inheritDoc */
    public function roleHolders(RoleId $role): array
    {
        $rows = $this->sql->all(
            'SELECT user_id FROM account_user_role WHERE role_id = :id',
            ['id' => $role->toString()]
        );

        return array_map(static fn (array $row): UserId => UserId::fromString((string) $row['user_id']), $rows);
    }

    /** @inheritDoc */
    public function acknowledge(ReservedAdministrator $verified): void
    {
        $this->sql->update(self::TABLE, $verified->getUserId()->toString(), [
            'phase'               => $verified->getPhase()->value,
            'delivery_id'         => $verified->getDeliveryId()?->toString(),
            'invitation_audit_id' => $verified->getInvitationAuditId()?->toString(),
            'assignment_audit_id' => $verified->getAssignmentAuditId()?->toString()
        ], 'user_id');
    }
}
