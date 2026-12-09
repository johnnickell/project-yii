<?php

declare(strict_types=1);

namespace App\Adapter\Console;

use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\FirstAdministratorReservation;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\DeliverUserInvitation;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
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
        $this->setDescription('Attempt one bounded batch of committed invitation deliveries to local Mailpit.');
    }

    /** @inheritDoc */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->sql->requireSchema();
            $work = $this->invitations->findDue($this->clock->now(), 25);
            $delivered = 0;
            foreach ($work as $item) {
                $row = $this->reservation->current();
                $id = $item->getDeliveryId();
                if (
                    !$id instanceof ActivationDeliveryId || $row === null || $row['phase'] !== 'complete'
                    || $row['delivery_id'] !== $id->toString() || $row['user_id'] !== $item->getUserId()->toString()
                ) {
                    throw new LogicException('Discovered work does not belong to the completed bootstrap.');
                }

                $this->commands->execute(new DeliverUserInvitation(
                    SystemId::fromString((string) $row['actor_id']),
                    $item->getUserId(),
                    $id
                ));
                $status = $this->invitations->getByDeliveryId($id)?->getDelivery()->getStatus();
                if ($status === CredentialDeliveryStatus::DELIVERED) {
                    ++$delivered;
                }
            }

            $summary = sprintf('Invitation work: %d eligible, %d recorded as delivered.', count($work), $delivered);
            $output->writeln($summary);

            return $delivered === count($work) ? self::SUCCESS : self::FAILURE;
        } catch (Throwable) {
            $output->writeln('Invitation processing stopped. Check local storage and Mailpit before the next scan.');

            return self::FAILURE;
        }
    }
}
