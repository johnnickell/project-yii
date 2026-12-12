<?php

declare(strict_types=1);

namespace App\Domain\AccessControl\Bootstrap;

use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditAction;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidence;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Domain\Value\Internet\EmailAddress;

/**
 * Interface FirstAdministratorReservationStore
 *
 * Stores the confirmed reservation and reads the committed facts needed for recovery.
 */
interface FirstAdministratorReservationStore
{
    /**
     * Runs the entire bootstrap under the installation fence
     *
     * @param callable(): void $operation
     */
    public function exclusively(callable $operation): void;

    /**
     * Records the one confirmed identity and Role
     */
    public function reserve(ReservedAdministrator $reservation): void;

    /**
     * Returns the existing reservation, if any
     */
    public function current(): ?ReservedAdministrator;

    /**
     * Reports whether the reserved Role already has a holder
     */
    public function hasRoleHolder(RoleId $role): bool;

    /**
     * Reports whether the email already belongs to a User
     */
    public function hasUserWithEmail(EmailAddress $email): bool;

    /**
     * Reads the reserved User, if committed
     */
    public function user(UserId $id): ?User;

    /**
     * Reads the reserved User's latest grant, if committed
     */
    public function grant(UserId $id): ?ActivationGrant;

    /**
     * Reads the unique audit for this action related to the reserved actor or User
     */
    public function audit(ReservedAdministrator $reservation, AuditAction $action): ?AuditEvidence;

    /**
     * Reads the current holders of the reserved Role
     *
     * @return list<UserId>
     */
    public function roleHolders(RoleId $role): array;

    /**
     * Records verified progress before proceeding
     */
    public function acknowledge(ReservedAdministrator $verified): void;
}
