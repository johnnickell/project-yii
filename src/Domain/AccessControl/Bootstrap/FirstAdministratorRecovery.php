<?php

declare(strict_types=1);

namespace App\Domain\AccessControl\Bootstrap;

use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditAction;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidence;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidenceId;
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
 * Class FirstAdministratorRecovery
 *
 * Decides which committed package outcomes can advance the reservation.
 */
final class FirstAdministratorRecovery
{
    /**
     * Checks for an existing account or administrator before creating the reservation
     */
    public static function requireAvailable(
        FirstAdministratorReservationStore $store,
        EmailAddress $email,
        RoleId $role
    ): void {
        if (self::conflicts($store, $email, $role)) {
            throw new LogicException('An existing account or administrator conflicts with bootstrap.');
        }
    }

    /**
     * Verifies the original identity and derives progress, including unacknowledged commits
     */
    public static function verify(
        FirstAdministratorReservationStore $store,
        ReservedAdministrator $reservation,
        EmailAddress $email,
        RoleId $role
    ): ReservedAdministrator {
        if (
            $reservation->getEmail()->canonical() !== $email->canonical() || !$reservation->getRoleId()->equals($role)
        ) {
            throw new LogicException('Only the original reservation may resume.');
        }

        $id = $reservation->getUserId();
        $user = $store->user($id);
        $grant = $store->grant($id);
        $phase = $reservation->getPhase();
        $invitation = self::audit(
            $store,
            $reservation,
            AuditAction::USER_INVITED,
            $reservation->getInvitationAuditId()
        );
        $assignment = self::audit(
            $store,
            $reservation,
            AuditAction::USER_ROLE_ASSIGNED,
            $reservation->getAssignmentAuditId()
        );
        if ($invitation === null) {
            if (
                $phase !== FirstAdministratorPhase::RESERVED || $user !== null || $grant !== null
                || $assignment !== null || self::conflicts($store, $email, $role)
            ) {
                throw new LogicException('The reserved bootstrap has inconsistent issuance evidence.');
            }

            return $reservation;
        }

        $delivery = $grant?->getDelivery();
        $recordedDelivery = $reservation->getDeliveryId();
        if (
            $user === null || $grant === null || $delivery === null || !$grant->isIssued()
            || $user->getEmail()->canonical() !== $email->canonical()
            || $delivery->getEmail()->canonical() !== $email->canonical()
            || $grant->getOrigin() !== ActivationOrigin::PRIVATE_INVITATION
            || ($phase !== FirstAdministratorPhase::RESERVED && $recordedDelivery?->equals($delivery->getId()) !== true)
            || ($phase === FirstAdministratorPhase::RESERVED && $recordedDelivery !== null)
        ) {
            throw new LogicException('The durable invitation does not match the reservation.');
        }

        if (
            $phase !== FirstAdministratorPhase::COMPLETE && (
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
            || $issued['delivery_id'] !== $delivery->getId()->toString()
        ) {
            throw new LogicException('The original invitation audit cannot be verified.');
        }

        $roleUsers = $store->roleHolders($role);
        $expectedAssignments = (int) ($assignment !== null);
        if (
            ($phase === FirstAdministratorPhase::RESERVED && $assignment !== null)
            || count($roleUsers) !== $expectedAssignments
            || ($assignment !== null && !$roleUsers[0]->equals($id))
            || $user->getAuthorizationAssignmentRevision() !== $expectedAssignments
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

        return new ReservedAdministrator(
            $id,
            $reservation->getEmail(),
            $reservation->getActorId(),
            $role,
            $assignment !== null ? FirstAdministratorPhase::COMPLETE : FirstAdministratorPhase::INVITED,
            $delivery->getId(),
            $invitation->getId(),
            $assignment?->getId()
        );
    }

    /**
     * Checks whether another account conflicts with the reservation
     */
    private static function conflicts(
        FirstAdministratorReservationStore $store,
        EmailAddress $email,
        RoleId $role
    ): bool {
        return $store->hasRoleHolder($role) || $store->hasUserWithEmail($email);
    }

    /**
     * Checks an audit's identity, action and relationship to the original bootstrap
     */
    private static function audit(
        FirstAdministratorReservationStore $store,
        ReservedAdministrator $reservation,
        AuditAction $action,
        ?AuditEvidenceId $recorded
    ): ?AuditEvidence {
        $evidence = $store->audit($reservation, $action);
        if ($evidence === null) {
            if ($recorded !== null) {
                throw new LogicException('Missing or ambiguous durable bootstrap audit.');
            }

            return null;
        }

        $actor = $evidence->actorId();
        $subject = $evidence->getSubject()->getId();
        if (
            ($recorded !== null && !$recorded->equals($evidence->getId())) || $evidence->action() !== $action
            || !$actor instanceof SystemId || !$actor->equals($reservation->getActorId())
            || !$subject instanceof UserId || !$subject->equals($reservation->getUserId())
            || $evidence->getCorrelation() === null
        ) {
            throw new LogicException('Unexpected durable bootstrap audit.');
        }

        return $evidence;
    }
}
