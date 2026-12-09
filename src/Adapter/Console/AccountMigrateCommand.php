<?php

declare(strict_types=1);

namespace App\Adapter\Console;

use App\Adapter\Persistence\Account\AccountMigrations;
use InvalidArgumentException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Class AccountMigrateCommand
 *
 * Runs the explicit forward-only account schema setup.
 */
final class AccountMigrateCommand extends Command
{
    /**
     * Constructs AccountMigrateCommand
     */
    public function __construct(private readonly AccountMigrations $migrations)
    {
        parent::__construct('account:migrate');
    }

    /** @inheritDoc */
    protected function configure(): void
    {
        $this->setDescription('Run forward account database migrations.')
            ->addOption(
                'to',
                null,
                InputOption::VALUE_REQUIRED,
                'Target schema version',
                (string) AccountMigrations::LATEST
            );
    }

    /** @inheritDoc */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $target = $input->getOption('to');
        if (!is_string($target) || !ctype_digit($target)) {
            $output->writeln('Use a numeric account schema version.');

            return self::INVALID;
        }

        try {
            $this->migrations->migrate((int) $target);
            $output->writeln('Account schema ready at version '.(int) $target.'.');

            return self::SUCCESS;
        } catch (InvalidArgumentException $exception) {
            $output->writeln($exception->getMessage(), OutputInterface::OUTPUT_RAW);
        } catch (Throwable) {
            $output->writeln(
                'Account migration failed. Check the PostgreSQL service, local secret, and schema before rerunning.'
            );
        }

        return self::FAILURE;
    }
}
