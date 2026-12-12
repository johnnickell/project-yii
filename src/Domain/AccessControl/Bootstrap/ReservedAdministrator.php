<?php

declare(strict_types=1);

namespace App\Domain\AccessControl\Bootstrap;

use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidenceId;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Domain\Value\Internet\EmailAddress;

/**
 * Class ReservedAdministrator
 *
 * The confirmed bootstrap identity and its durable progress references.
 */
final readonly class ReservedAdministrator
{
    /**
     * Constructs ReservedAdministrator
     */
    public function __construct(
        private UserId $userId,
        private EmailAddress $email,
        private SystemId $actorId,
        private RoleId $roleId,
        private FirstAdministratorPhase $phase = FirstAdministratorPhase::RESERVED,
        private ?ActivationDeliveryId $deliveryId = null,
        private ?AuditEvidenceId $invitationAuditId = null,
        private ?AuditEvidenceId $assignmentAuditId = null
    ) {
    }

    /**
     * Returns the reserved User ID
     */
    public function getUserId(): UserId
    {
        return $this->userId;
    }

    /**
     * Returns the originally confirmed email
     */
    public function getEmail(): EmailAddress
    {
        return $this->email;
    }

    /**
     * Returns the original system actor
     */
    public function getActorId(): SystemId
    {
        return $this->actorId;
    }

    /**
     * Returns the reserved Role ID
     */
    public function getRoleId(): RoleId
    {
        return $this->roleId;
    }

    /**
     * Returns the reservation phase
     */
    public function getPhase(): FirstAdministratorPhase
    {
        return $this->phase;
    }

    /**
     * Returns the acknowledged delivery ID
     */
    public function getDeliveryId(): ?ActivationDeliveryId
    {
        return $this->deliveryId;
    }

    /**
     * Returns the acknowledged invitation audit ID
     */
    public function getInvitationAuditId(): ?AuditEvidenceId
    {
        return $this->invitationAuditId;
    }

    /**
     * Returns the acknowledged Role assignment audit ID
     */
    public function getAssignmentAuditId(): ?AuditEvidenceId
    {
        return $this->assignmentAuditId;
    }
}
