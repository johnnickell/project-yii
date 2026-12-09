<?php

declare(strict_types=1);

namespace App\Adapter\Container;

use App\Adapter\Console\AccountMigrateCommand;
use App\Adapter\Console\AccountPolicyCommand;
use App\Adapter\Persistence\Account\AccountMigrations;
use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\PermissionCatalog;
use App\Adapter\Persistence\Account\PolicyAgentReferences;
use App\Adapter\Persistence\Account\PolicyAuditRepository;
use App\Adapter\Persistence\Account\PolicyTransaction;
use App\Adapter\Persistence\Account\PolicyUserReferences;
use App\Adapter\Persistence\Account\RoleCatalog;
use App\Adapter\Persistence\Account\UtcClock;
use Closure;
use Fight\AccessControl\Application\AccessControl\ManagedPolicy\CommandHandler\ReconcileManagedPolicyHandler;
use Fight\AccessControl\Application\AccessControl\ManagedPolicy\QueryHandler\PreviewManagedPolicyHandler;
use Fight\AccessControl\Application\AccessControl\ManagedPolicy\Service\ManagedPolicyPlanner;
use Fight\Common\Adapter\Messaging\Command\Sync\Routing\InMemoryCommandRouter;
use Fight\Common\Adapter\Messaging\Command\Sync\RoutingCommandBus;
use Fight\Common\Adapter\Messaging\Event\Sync\SimpleEventDispatcher;
use Fight\Common\Adapter\Messaging\Query\Routing\InMemoryQueryRouter;
use Fight\Common\Adapter\Messaging\Query\RoutingQueryBus;
use Fight\Common\Adapter\Persistence\Yii\YiiTransactionalUnitOfWork;
use LogicException;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;
use Yiisoft\Db\Pgsql\Connection;
use Yiisoft\Db\Pgsql\Driver;
use Yiisoft\Di\ServiceProviderInterface;

/**
 * Class AccountConsoleProvider
 *
 * Registers only the account setup console commands, not User or Agent operations.
 */
final readonly class AccountConsoleProvider implements ServiceProviderInterface
{
    /**
     * Constructs AccountConsoleProvider
     *
     * @phpstan-param Closure(string): (string|false) $readFile
     */
    public function __construct(private Closure $readFile)
    {
    }

    /**
     * Returns the account setup console bindings
     *
     * @return array<string, mixed>
     */
    public function getDefinitions(): array
    {
        return [
            PdoConnectionInterface::class => $this->connect(...),
            AccountSql::class             => static fn (PdoConnectionInterface $db): AccountSql => new AccountSql($db),
            AccountMigrateCommand::class  => fn (PdoConnectionInterface $db): AccountMigrateCommand =>
                new AccountMigrateCommand(new AccountMigrations(
                    $db,
                    fn (string $name): string|false => ($this->readFile)('config/account-migrations/'.$name)
                )),
            AccountPolicyCommand::class   => $this->policyCommand(...)
        ];
    }

    /**
     * Returns no console extensions
     *
     * @return array<string, mixed>
     */
    public function getExtensions(): array
    {
        return [];
    }

    /**
     * Creates the checkout-local PostgreSQL connection without opening it
     */
    private function connect(): Connection
    {
        $contents = ($this->readFile)('var/postgresql.password');
        if ($contents === false || preg_match('/\A[a-f0-9]{64}\n?\z/D', $contents) !== 1) {
            throw new LogicException('Prepare var/postgresql.password before running account setup.');
        }

        return new Connection(new Driver(
            'pgsql:host=postgres;port=5432;dbname=yii_account',
            'yii_account',
            trim($contents)
        ));
    }

    /**
     * Registers the two released policy handlers with private, shared-connection repositories
     */
    private function policyCommand(PdoConnectionInterface $db, AccountSql $sql): AccountPolicyCommand
    {
        $permissions = new PermissionCatalog($sql);
        $roles = new RoleCatalog($sql, $permissions);
        $planner = new ManagedPolicyPlanner(
            $permissions,
            $roles,
            new PolicyUserReferences($sql),
            new PolicyAgentReferences($sql)
        );
        $queries = new InMemoryQueryRouter();
        $queries->registerHandler(
            PreviewManagedPolicyHandler::queryRegistration(),
            new PreviewManagedPolicyHandler($planner)
        );

        $commands = new InMemoryCommandRouter();
        $commands->registerHandler(
            ReconcileManagedPolicyHandler::commandRegistration(),
            new ReconcileManagedPolicyHandler(
                $permissions,
                $roles,
                $planner,
                new PolicyTransaction(new YiiTransactionalUnitOfWork($db), $sql),
                new SimpleEventDispatcher(),
                new UtcClock(),
                new PolicyAuditRepository($sql)
            )
        );

        return new AccountPolicyCommand(
            $sql,
            fn (): string|false => ($this->readFile)('config/account-policy.json'),
            new RoutingQueryBus($queries),
            new RoutingCommandBus($commands)
        );
    }
}
