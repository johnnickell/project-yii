<?php

declare(strict_types=1);

namespace App\Domain\AccessControl\Bootstrap;

use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\Common\Domain\Value\Internet\EmailAddress;

/**
 * Interface FirstAdministratorReservationStore
 *
 * Stores the single recoverable first-administrator reservation and its verified progress.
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
    public function reserve(EmailAddress $email, RoleId $role): void;

    /**
     * Returns the existing reservation, if any
     *
     * @return array<string, mixed>|null
     */
    public function current(): ?array;

    /**
     * Verifies the durable progress for the confirmed identity and Role
     *
     * @phpstan-param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public function verify(array $row, EmailAddress $email, RoleId $role): array;

    /**
     * Records the verified phase before proceeding
     *
     * @phpstan-param array<string, mixed> $verified
     */
    public function acknowledge(array $verified, string $phase): void;
}
