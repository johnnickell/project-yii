<?php

declare(strict_types=1);

namespace App\Adapter\Console;

use App\Adapter\Persistence\Account\AccountSchemaUnavailable;
use Closure;
use Fight\Common\Domain\Exception\DomainException;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Class FirstAdministratorCommand
 *
 * Requires a trusted checkout/database operator to explicitly confirm the same mailbox.
 */
final class FirstAdministratorCommand extends Command
{
    /**
     * Constructs FirstAdministratorCommand
     *
     * @phpstan-param Closure(EmailAddress):void $bootstrap
     */
    public function __construct(private readonly Closure $bootstrap)
    {
        parent::__construct('account:first-admin');
    }

    /** @inheritDoc */
    protected function configure(): void
    {
        $this->setDescription('Reserve and invite the first administrator; does not deliver mail.')
            ->addArgument('email', InputArgument::REQUIRED, 'Administrator mailbox')
            ->addOption('confirm-email', null, InputOption::VALUE_REQUIRED, 'Repeat the intended mailbox');
    }

    /** @inheritDoc */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $address = $input->getArgument('email');
        if (!is_string($address) || $input->getOption('confirm-email') !== $address) {
            $output->writeln('Repeat the exact mailbox with --confirm-email to authorize bootstrap.');

            return self::INVALID;
        }

        try {
            $email = EmailAddress::fromString($address);
        } catch (DomainException) {
            $output->writeln('Invalid administrator email address.');

            return self::INVALID;
        }

        try {
            ($this->bootstrap)($email);
            $output->writeln('First administrator invitation and Role assignment verified. Mail is separate.');

            return self::SUCCESS;
        } catch (AccountSchemaUnavailable $exception) {
            $output->writeln($exception->getMessage(), OutputInterface::OUTPUT_RAW);
        } catch (Throwable) {
            $output->writeln('Bootstrap stopped. Check policy, database readiness and existing bootstrap evidence.');
        }

        return self::FAILURE;
    }
}
