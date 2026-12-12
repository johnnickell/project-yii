<?php

declare(strict_types=1);

namespace App\Adapter\Console;

use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\Repository\FirstAdministratorReservation;
use App\Domain\AccessControl\Bootstrap\FirstAdministratorPhase;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\DeliverUserInvitation;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\ExpireInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\ExpiredCredentialDelivery;
use Fight\Common\Application\Messaging\Command\SynchronousCommandBus;
use LogicException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Class DeliverInvitationsCommand
 *
 * Runs one bounded scan through the released claim and outcome handler.
 */
final class DeliverInvitationsCommand extends Command
{
    /**
     * Constructs DeliverInvitationsCommand
     */
    public function __construct(
        private readonly AccountSql $sql,
        private readonly Clock $clock,
        private readonly ActivationGrantRepository $invitations,
        private readonly FirstAdministratorReservation $reservation,
        private readonly SynchronousCommandBus $commands
    ) {
        parent::__construct('account:deliver-invitations');
    }

    /** @inheritDoc */
    protected function configure(): void
    {
        $this->setDescription('Retire expired invitation work and attempt due deliveries to local Mailpit.');
    }

    /** @inheritDoc */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->sql->requireSchema();
            $at = $this->clock->now();
            $expired = $this->invitations->findExpired($at, 25);
            $due = $this->invitations->findDue($at, 25);
            $retired = 0;
            $delivered = 0;
            foreach ([...$expired, ...$due] as $item) {
                $reservation = $this->reservation->current();
                $id = $item->getDeliveryId();
                if (
                    !$id instanceof ActivationDeliveryId || $reservation === null
                    || $reservation->getPhase() !== FirstAdministratorPhase::COMPLETE
                    || $reservation->getDeliveryId()?->equals($id) !== true
                    || !$reservation->getUserId()->equals($item->getUserId())
                ) {
                    throw new LogicException('Discovered work does not belong to the completed bootstrap.');
                }

                $actor = $reservation->getActorId();
                $user = $item->getUserId();
                $isExpiry = $item instanceof ExpiredCredentialDelivery;
                $this->commands->execute(match ($isExpiry) {
                    true => new ExpireInvitationDelivery($actor, $user, $id, $at),
                    false => new DeliverUserInvitation($actor, $user, $id)
                });
                $status = $this->invitations->getByDeliveryId($id)?->getDelivery()->getStatus();
                $retired += (int) ($isExpiry && $status === CredentialDeliveryStatus::EXPIRED);
                $delivered += (int) (!$isExpiry && $status === CredentialDeliveryStatus::DELIVERED);
            }

            $output->writeln(sprintf(
                'Invitation work: %d eligible, %d recorded as delivered; %d expired, %d recorded as retired.',
                count($due),
                $delivered,
                count($expired),
                $retired
            ));

            return $delivered === count($due) && $retired === count($expired) ? self::SUCCESS : self::FAILURE;
        } catch (Throwable) {
            $output->writeln('Invitation processing stopped. Check local storage and Mailpit before the next scan.');

            return self::FAILURE;
        }
    }
}
