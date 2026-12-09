<?php

declare(strict_types=1);

namespace App\Adapter\Console;

use App\Adapter\Persistence\Account\AccountSchemaUnavailable;
use App\Adapter\Persistence\Account\AccountSql;
use Closure;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\Command\ReconcileManagedPolicy;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPolicy;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPolicyPlan;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\Query\PreviewManagedPolicy;
use Fight\Common\Application\Error\Exception\RuleViolation;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\SynchronousCommandBus;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use UnexpectedValueException;

/**
 * Class AccountPolicyCommand
 *
 * Private shell entry point. Checkout and database access admit the operator; confirmation admits writes.
 */
final class AccountPolicyCommand extends Command
{
    /**
     * Constructs AccountPolicyCommand
     *
     * @phpstan-param Closure(): (string|false) $readPolicy
     */
    public function __construct(
        private readonly AccountSql $sql,
        private readonly Closure $readPolicy,
        private readonly QueryBus $queries,
        private readonly SynchronousCommandBus $commands
    ) {
        parent::__construct('account:policy');
    }

    /** @inheritDoc */
    protected function configure(): void
    {
        $this->setDescription('Preview or apply the versioned managed account policy.')
            ->addArgument('operation', InputArgument::REQUIRED, 'preview or apply')
            ->addOption('confirm', null, InputOption::VALUE_NONE, 'Confirm applying policy to this checkout');
    }

    /** @inheritDoc */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $operation = $input->getArgument('operation');
        if ($operation !== 'preview' && !($operation === 'apply' && $input->getOption('confirm') === true)) {
            $output->writeln('Use account:policy preview or account:policy apply --confirm.');

            return self::INVALID;
        }

        try {
            $this->sql->requireSchema();
            $json = ($this->readPolicy)();
            $definition = $json === false ? null : json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($definition)) {
                throw new UnexpectedValueException('Missing or invalid versioned policy.');
            }

            $policy = ManagedPolicy::fromArray($definition);
            if ($operation === 'preview') {
                $plan = $this->queries->fetch(new PreviewManagedPolicy($policy));
                if (!$plan instanceof ManagedPolicyPlan) {
                    throw new UnexpectedValueException('Unexpected policy preview result.');
                }

                $output->writeln(
                    json_encode($plan->toArray(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT),
                    OutputInterface::OUTPUT_RAW
                );

                return self::SUCCESS;
            }

            $this->commands->execute(new ReconcileManagedPolicy($policy, SystemId::generate()));
            $output->writeln('Managed account policy applied.');

            return self::SUCCESS;
        } catch (RuleViolation | StateConflict) {
            $output->writeln('Managed account policy refused: an existing definition or reference conflicts.');
        } catch (AccountSchemaUnavailable $exception) {
            $output->writeln($exception->getMessage(), OutputInterface::OUTPUT_RAW);
        } catch (Throwable) {
            $output->writeln(
                'Managed account policy could not be completed. Check database readiness and preview before retrying.'
            );
        }

        return self::FAILURE;
    }
}
