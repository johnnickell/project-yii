<?php

declare(strict_types=1);

namespace App\Adapter\Console;

use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\ResendInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\RetryInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\FindInvitationDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\InvitationDeliveryStatusView;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\Query\CredentialDeliveryAbsent;
use Fight\AccessControl\Domain\AccessControl\User\Query\GetUserById;
use Fight\AccessControl\Domain\AccessControl\User\Query\UserView;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\SynchronousCommandBus;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Domain\Exception\DomainException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use UnexpectedValueException;

/**
 * Class BootstrapInvitationCommand
 *
 * Inspects current bootstrap work and admits confirmed recovery for an exact delivery.
 */
final class BootstrapInvitationCommand extends Command
{
    public const string NAME = 'access:bootstrap:invitation';

    private const string USAGE = <<<'USAGE'
        access:bootstrap:invitation USER_ID
        access:bootstrap:invitation USER_ID retry|resend DELIVERY_ID --confirm
        USAGE;

    /**
     * Constructs BootstrapInvitationCommand
     */
    public function __construct(
        private readonly QueryBus $queryBus,
        private readonly SynchronousCommandBus $commandBus,
        private readonly SystemId $systemId
    ) {
        parent::__construct(self::NAME);
    }

    /** @inheritDoc */
    public function run(InputInterface $input, OutputInterface $output): int
    {
        try {
            return parent::run($input, $output);
        } catch (ExceptionInterface) {
            $output->writeln(self::USAGE);

            return self::INVALID;
        }
    }

    /** @inheritDoc */
    protected function configure(): void
    {
        $this->setDescription('Inspect or recover the current bootstrap invitation.')
            ->setHelp(self::USAGE)
            ->addArgument('user_id', InputArgument::REQUIRED, 'Original bootstrap User ID')
            ->addArgument('operation', InputArgument::OPTIONAL, 'retry or resend; omit to inspect')
            ->addArgument('delivery_id', InputArgument::OPTIONAL, 'Exact current delivery ID for recovery')
            ->addOption('confirm', null, InputOption::VALUE_NONE, 'Confirm the recovery write');
    }

    /** @inheritDoc */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $user = $input->getArgument('user_id');
        $operation = $input->getArgument('operation');
        $delivery = $input->getArgument('delivery_id');
        $confirmed = $input->getOption('confirm') === true;
        $inspection = $operation === null && $delivery === null && !$confirmed;
        $recovery = ($operation === 'retry' || $operation === 'resend') && is_string($delivery) && $confirmed;
        if (!is_string($user) || (!$inspection && !$recovery)) {
            $output->writeln(self::USAGE);

            return self::INVALID;
        }

        try {
            $userId = UserId::fromString($user);
            $deliveryId = $recovery ? ActivationDeliveryId::fromString($delivery) : null;
        } catch (DomainException) {
            $output->writeln('Expected valid User and, for recovery, delivery IDs.');

            return self::INVALID;
        }

        try {
            $state = $this->currentUserState($userId);
            $invitation = $this->queryBus->fetch(new FindInvitationDeliveryStatus($userId));
            if (
                !$invitation instanceof InvitationDeliveryStatusView && !$invitation instanceof CredentialDeliveryAbsent
            ) {
                throw new UnexpectedValueException('Unexpected invitation status result.');
            }

            if ($deliveryId === null) {
                $this->describeCurrentState($state, $invitation, $output);

                return self::SUCCESS;
            }

            if (
                $state !== UserState::PENDING_ACTIVATION || !$invitation instanceof InvitationDeliveryStatusView
                || !$invitation->isBootstrap()
            ) {
                throw new StateConflict('This is not a pending bootstrap invitation.');
            }

            $this->commandBus->execute(match ($operation) {
                'retry' => new RetryInvitationDelivery($this->systemId, $userId, $deliveryId),
                default => new ResendInvitationDelivery($this->systemId, $userId, $deliveryId)
            });
            $output->writeln('Invitation recovery committed. Delivery and activation are separate.');

            return self::SUCCESS;
        } catch (StateConflict) {
            $output->writeln('Invitation recovery refused. Inspect the same User for the current delivery and status.');
        } catch (Throwable) {
            $output->writeln('Invitation operation unconfirmed. Inspect the same User before retrying.');
        }

        return self::FAILURE;
    }

    /**
     * Reads the lifecycle snapshot without treating absence as evidence of rollback
     */
    private function currentUserState(UserId $userId): ?UserState
    {
        try {
            $view = $this->queryBus->fetch(new GetUserById($userId));
        } catch (ResourceNotFound) {
            return null;
        }

        if (!$view instanceof UserView) {
            throw new UnexpectedValueException('Unexpected User result.');
        }

        return $view->getState();
    }

    /**
     * Reports current state without addresses or credential material
     */
    private function describeCurrentState(
        ?UserState $state,
        InvitationDeliveryStatusView|CredentialDeliveryAbsent $invitation,
        OutputInterface $output
    ): void {
        $output->writeln('Current User state: '.($state->value ?? 'absent'));
        $output->writeln($invitation instanceof InvitationDeliveryStatusView ? sprintf(
            'Current delivery ID: %s; status: %s; expires: %s; origin: %s; bootstrap: %s.',
            $invitation->getActivationDeliveryId()->toString(),
            $invitation->getStatus()->value,
            $invitation->getExpiresAt()->format(DATE_ATOM),
            $invitation->getOrigin()->value,
            $invitation->isBootstrap() ? 'yes' : 'no'
        ) : 'Current invitation: absent.');
        $output->writeln('Current reads are not a historical bootstrap receipt. Absence does not establish rollback.');
    }
}
