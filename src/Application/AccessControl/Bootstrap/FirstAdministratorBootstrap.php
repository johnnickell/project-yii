<?php

declare(strict_types=1);

namespace App\Application\AccessControl\Bootstrap;

use App\Domain\AccessControl\Bootstrap\FirstAdministratorPhase;
use App\Domain\AccessControl\Bootstrap\FirstAdministratorRecovery;
use App\Domain\AccessControl\Bootstrap\FirstAdministratorReservationStore;
use App\Domain\AccessControl\Bootstrap\ReservedAdministrator;
use Closure;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPolicy;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPolicyChangeAction;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPolicyPlan;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\Query\PreviewManagedPolicy;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\User\Command\AssignRoleToUser;
use Fight\AccessControl\Domain\AccessControl\User\Command\InvitePendingUser;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Messaging\Command\SynchronousCommandBus;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;

/**
 * Class FirstAdministratorBootstrap
 *
 * Orchestrates only the reserved local first-administrator flow, not general invitation authority.
 */
final readonly class FirstAdministratorBootstrap
{
    /**
     * Constructs FirstAdministratorBootstrap
     *
     * @phpstan-param Closure(): (string|false) $readPolicy
     */
    public function __construct(
        private TransactionalUnitOfWork $transaction,
        private FirstAdministratorReservationStore $reservation,
        private QueryBus $queries,
        private Closure $readPolicy
    ) {
    }

    /**
     * Verifies the versioned reserved Role and Permissions against the configured released policy query
     */
    public function reservedRole(): RoleId
    {
        $source = ($this->readPolicy)();
        $payload = $source === false ? null : json_decode($source, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($payload)) {
            throw new LogicException('Versioned account policy is unavailable.');
        }

        $plan = $this->queries->fetch(new PreviewManagedPolicy(ManagedPolicy::fromArray($payload)));
        if (!$plan instanceof ManagedPolicyPlan) {
            throw new LogicException('Unexpected policy preview result.');
        }

        foreach ($plan->getPermissions() as $permission) {
            if ($permission->getAction() !== ManagedPolicyChangeAction::UNCHANGED) {
                throw new LogicException('The reserved policy must be reconciled.');
            }
        }

        foreach ($plan->getRoles() as $item) {
            $role = $item->getDefinition();
            if (
                $role->getName()->toString() === Role::SUPER_ADMIN_NAME
                && $item->getAction() === ManagedPolicyChangeAction::UNCHANGED
            ) {
                return $role->getId();
            }
        }

        throw new LogicException('The managed Super Admin Role has not been reconciled.');
    }

    /**
     * Processes only the original confirmed identity and verifies durable package evidence
     */
    public function run(EmailAddress $email, SynchronousCommandBus $commands): void
    {
        $this->reservation->exclusively(function () use ($email, $commands): void {
            $this->transaction->commitTransactional(function () use ($email): void {
                $role = $this->reservedRole();
                if ($this->reservation->current() === null) {
                    FirstAdministratorRecovery::requireAvailable($this->reservation, $email, $role);
                    $this->reservation->reserve(new ReservedAdministrator(
                        UserId::generate(),
                        $email,
                        SystemId::generate(),
                        $role
                    ));
                }
            });

            // A process can stop after any of the separately acknowledged commits.
            $previous = 0;
            while (($next = $this->transaction->commitTransactional(fn () => $this->next($email))) !== null) {
                $stage = $next instanceof InvitePendingUser ? 1 : 2;
                if ($stage <= $previous) {
                    throw new LogicException('The bootstrap did not advance to a verified stage.');
                }

                $previous = $stage;
                $commands->execute($next);
            }
        });
    }

    /**
     * Returns the next admitted write from durable evidence under the transaction fence
     */
    private function next(EmailAddress $email): InvitePendingUser|AssignRoleToUser|null
    {
        $role = $this->reservedRole();
        $current = $this->reservation->current() ?? throw new LogicException('The reservation is missing.');
        $verified = FirstAdministratorRecovery::verify($this->reservation, $current, $email, $role);
        $phase = $verified->getPhase();
        if ($phase !== $current->getPhase()) {
            $this->reservation->acknowledge($verified);
        }

        $user = $verified->getUserId();
        $actor = $verified->getActorId();

        return match ($phase) {
            FirstAdministratorPhase::RESERVED => new InvitePendingUser($actor, $user, $email),
            FirstAdministratorPhase::INVITED => new AssignRoleToUser($actor, $user, $role),
            FirstAdministratorPhase::ASSIGNED, FirstAdministratorPhase::COMPLETE => null
        };
    }
}
