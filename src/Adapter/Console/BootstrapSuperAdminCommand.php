<?php

declare(strict_types=1);

namespace App\Adapter\Console;

use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\Command\BootstrapSuperAdmin;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\SynchronousCommandBus;
use Fight\Common\Domain\Exception\DomainException;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Class BootstrapSuperAdminCommand
 *
 * Admits an operator from the trusted local console and retains the original attempt identity.
 */
final class BootstrapSuperAdminCommand extends Command
{
    public const string NAME = 'access:bootstrap:admin';

    /**
     * Constructs BootstrapSuperAdminCommand
     */
    public function __construct(
        private readonly SynchronousCommandBus $commands,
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
            $output->writeln(
                'Invalid bootstrap arguments. See access:bootstrap:admin --help.',
                OutputInterface::VERBOSITY_QUIET
            );

            return self::INVALID;
        }
    }

    /** @inheritDoc */
    protected function configure(): void
    {
        $this->setDescription('Prepare one pending Super Admin; does not send mail.')
            ->setHelp('Required syntax: access:bootstrap:admin EMAIL --confirm')
            ->addArgument('email', InputArgument::REQUIRED, 'Administrator mailbox')
            ->addOption('confirm', null, InputOption::VALUE_NONE, 'Confirm bootstrap for the specified mailbox');
    }

    /** @inheritDoc */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $address = $input->getArgument('email');
        if ($output->isSilent() || !is_string($address) || $input->getOption('confirm') !== true) {
            $output->writeln(
                'Use --confirm to authorize bootstrap for the specified mailbox.',
                OutputInterface::VERBOSITY_QUIET
            );

            return self::INVALID;
        }

        try {
            $email = EmailAddress::fromString($address);
        } catch (DomainException) {
            $output->writeln('Invalid administrator email address.', OutputInterface::VERBOSITY_QUIET);

            return self::INVALID;
        }

        try {
            $userId = UserId::generate();
            $output->writeln('Bootstrap User ID: '.$userId->toString(), OutputInterface::VERBOSITY_QUIET);
            $this->commands->execute(new BootstrapSuperAdmin($this->systemId, $userId, $email));
        } catch (StateConflict) {
            $output->writeln(
                'Bootstrap setup is closed for this attempt. Check installation eligibility and policy.',
                OutputInterface::VERBOSITY_QUIET
            );

            return self::FAILURE;
        } catch (Throwable) {
            $output->writeln(
                'Bootstrap unconfirmed. Run access:bootstrap:invitation with the User ID before retrying.',
                OutputInterface::VERBOSITY_QUIET
            );

            return self::FAILURE;
        }

        $output->writeln('Pending Super Admin prepared. Delivery is separate.', OutputInterface::VERBOSITY_QUIET);

        return self::SUCCESS;
    }
}
