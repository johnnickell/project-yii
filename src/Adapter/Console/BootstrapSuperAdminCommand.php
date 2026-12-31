<?php

declare(strict_types=1);

namespace App\Adapter\Console;

use Closure;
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
     *
     * @phpstan-param Closure(): (string|false) $readSystemId
     */
    public function __construct(
        private readonly SynchronousCommandBus $commands,
        private readonly Closure $readSystemId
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
            ->addArgument('email', InputArgument::REQUIRED, 'Administrator mailbox')
            ->addOption('confirm-email', null, InputOption::VALUE_REQUIRED, 'Repeat the intended mailbox');
    }

    /** @inheritDoc */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $address = $input->getArgument('email');
        if ($output->isSilent() || !is_string($address) || $input->getOption('confirm-email') !== $address) {
            $output->writeln(
                'Repeat the exact mailbox with --confirm-email to authorize bootstrap.',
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
            $systemId = SystemId::fromString(trim((string) ($this->readSystemId)()));
            $userId = UserId::generate();
        } catch (Throwable) {
            $output->writeln('Check var/bootstrap-system.id before bootstrap.', OutputInterface::VERBOSITY_QUIET);

            return self::FAILURE;
        }

        $output->writeln('Bootstrap User ID: '.$userId->toString(), OutputInterface::VERBOSITY_QUIET);
        try {
            $this->commands->execute(new BootstrapSuperAdmin($systemId, $userId, $email));
        } catch (StateConflict) {
            $output->writeln(
                'Super Admin bootstrap refused. Check installation eligibility and policy.',
                OutputInterface::VERBOSITY_QUIET
            );

            return self::FAILURE;
        } catch (Throwable) {
            $output->writeln(
                'Bootstrap unconfirmed. Inspect this User ID before retrying. Check storage and invitation key.',
                OutputInterface::VERBOSITY_QUIET
            );

            return self::FAILURE;
        }

        $output->writeln('Pending Super Admin prepared. Delivery is separate.', OutputInterface::VERBOSITY_QUIET);

        return self::SUCCESS;
    }
}
