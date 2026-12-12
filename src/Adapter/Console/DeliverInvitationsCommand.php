<?php

declare(strict_types=1);

namespace App\Adapter\Console;

use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\Repository\FirstAdministratorReservation;
use App\Domain\AccessControl\Bootstrap\FirstAdministratorPhase;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\DeliverUserInvitation;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\ExpireInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\ExpiredCredentialDelivery;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\Command\DeliverPasswordReset;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\Command\ExpirePasswordResetDelivery;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetDeliveryId;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrantRepository;
use Fight\Common\Application\Error\Exception\StateConflict;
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
        private readonly SynchronousCommandBus $commands,
        private readonly PasswordResetGrantRepository $resets
    ) {
        parent::__construct('account:deliver-invitations');
    }

    /** @inheritDoc */
    protected function configure(): void
    {
        $this->setDescription('Process due invitation and reset work in local Mailpit and retire expired delivery.');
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

            $resetsComplete = $this->processResets($at, $output);

            $invitationsComplete = $delivered === count($due) && $retired === count($expired);

            return $resetsComplete && $invitationsComplete ? self::SUCCESS : self::FAILURE;
        } catch (Throwable) {
            $output->writeln('Credential processing stopped. Check local storage and Mailpit before the next scan.');

            return self::FAILURE;
        }
    }

    /**
     * Processes one bounded page of each kind of committed reset work
     */
    private function processResets(DateTimeImmutable $at, OutputInterface $output): bool
    {
        $expired = $this->resets->findExpired($at, 25);
        $due = $this->resets->findDue($at, 25);
        $actor = SystemId::generate();
        $recorded = 0;
        $skipped = 0;
        foreach ([...$expired, ...$due] as $item) {
            $id = $item->getDeliveryId();
            if (!$id instanceof PasswordResetDeliveryId) {
                throw new LogicException('Discovered work does not belong to password recovery.');
            }

            $user = $item->getUserId();
            $isExpiry = $item instanceof ExpiredCredentialDelivery;
            try {
                $command = match ($isExpiry) {
                    true  => new ExpirePasswordResetDelivery($actor, $user, $id, $at),
                    false => new DeliverPasswordReset($actor, $user, $id)
                };
                $this->commands->execute($command);
            } catch (StateConflict) {
                // Work may have been superseded, consumed or claimed after the scan.
                ++$skipped;
                continue;
            }

            $status = $this->resets->getByDeliveryId($id)?->getDelivery()->getStatus();
            $expected = $isExpiry ? CredentialDeliveryStatus::EXPIRED : CredentialDeliveryStatus::DELIVERED;
            $recorded += (int) ($status === $expected);
        }

        $output->writeln(sprintf(
            'Password reset work: %d due, %d expired; %d recorded, %d conflicts.',
            count($due),
            count($expired),
            $recorded,
            $skipped
        ));

        return $recorded === count($due) + count($expired);
    }
}
