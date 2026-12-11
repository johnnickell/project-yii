<?php

declare(strict_types=1);

namespace App\Adapter\Container;

use App\Adapter\Console\AccountMigrateCommand;
use App\Adapter\Console\AccountPolicyCommand;
use App\Adapter\Console\DeliverInvitationsCommand;
use App\Adapter\Console\FirstAdministratorCommand;
use App\Adapter\Persistence\Account\AccountMigrations;
use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\BootstrapInvitations;
use App\Adapter\Persistence\Account\FirstAdministratorBootstrap;
use App\Adapter\Persistence\Account\FirstAdministratorReservation;
use App\Adapter\Persistence\Account\LocalInvitationCredentials;
use App\Adapter\Persistence\Account\MailpitInvitationProvider;
use App\Adapter\Persistence\Account\PendingAccountUsers;
use App\Adapter\Persistence\Account\PermissionCatalog;
use App\Adapter\Persistence\Account\PolicyAgentReferences;
use App\Adapter\Persistence\Account\PolicyAuditRepository;
use App\Adapter\Persistence\Account\PolicyTransaction;
use App\Adapter\Persistence\Account\PolicyUserReferences;
use App\Adapter\Persistence\Account\RoleCatalog;
use App\Adapter\Persistence\Account\UtcClock;
use Closure;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\DeliverUserInvitationHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\ExpireInvitationDeliveryHandler;
use Fight\AccessControl\Application\AccessControl\ManagedPolicy\CommandHandler\ReconcileManagedPolicyHandler;
use Fight\AccessControl\Application\AccessControl\ManagedPolicy\QueryHandler\PreviewManagedPolicyHandler;
use Fight\AccessControl\Application\AccessControl\ManagedPolicy\Service\ManagedPolicyPlanner;
use Fight\AccessControl\Application\AccessControl\User\CommandHandler\AssignRoleToUserHandler;
use Fight\AccessControl\Application\AccessControl\User\CommandHandler\InvitePendingUserHandler;
use Fight\Common\Adapter\Messaging\Command\Sync\Routing\InMemoryCommandRouter;
use Fight\Common\Adapter\Messaging\Command\Sync\RoutingCommandBus;
use Fight\Common\Adapter\Messaging\Event\Sync\SimpleEventDispatcher;
use Fight\Common\Adapter\Messaging\Query\Routing\InMemoryQueryRouter;
use Fight\Common\Adapter\Messaging\Query\RoutingQueryBus;
use Fight\Common\Adapter\Persistence\Yii\YiiTransactionalUnitOfWork;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;
use Yiisoft\Db\Pgsql\Connection;
use Yiisoft\Db\Pgsql\Driver;
use Yiisoft\Di\ServiceProviderInterface;

/**
 * Class AccountConsoleProvider
 *
 * Registers only local account policy, first-administrator and invitation delivery console commands.
 */
final readonly class AccountConsoleProvider implements ServiceProviderInterface
{
    /**
     * Constructs AccountConsoleProvider
     *
     * @phpstan-param Closure(string): (string|false) $readFile
     */
    public function __construct(private Closure $readFile, private string|false $accountOrigin = false)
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
            PdoConnectionInterface::class    => $this->connect(...),
            AccountSql::class                => static fn (PdoConnectionInterface $db): AccountSql =>
                new AccountSql($db),
            AccountMigrateCommand::class     => fn (PdoConnectionInterface $db): AccountMigrateCommand =>
                new AccountMigrateCommand(new AccountMigrations(
                    $db,
                    fn (string $name): string|false => ($this->readFile)('config/account-migrations/'.$name)
                )),
            AccountPolicyCommand::class      => $this->policyCommand(...),
            FirstAdministratorCommand::class => $this->bootstrapCommand(...),
            DeliverInvitationsCommand::class => $this->deliveryCommand(...)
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
        $queries = $this->policyQueries($planner);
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
            $queries,
            new RoutingCommandBus($commands)
        );
    }

    /**
     * Registers the exact package operations permitted by the reserved bootstrap
     */
    private function bootstrapCommand(PdoConnectionInterface $db, AccountSql $sql): FirstAdministratorCommand
    {
        $users = new PendingAccountUsers($sql);
        $grants = new BootstrapInvitations($sql);
        $audit = new PolicyAuditRepository($sql);
        $permissions = new PermissionCatalog($sql);
        $roles = new RoleCatalog($sql, $permissions);
        $planner = new ManagedPolicyPlanner($permissions, $roles, $users, new PolicyAgentReferences($sql));
        $transaction = new PolicyTransaction(new YiiTransactionalUnitOfWork($db), $sql);
        $bootstrap = new FirstAdministratorBootstrap(
            $sql,
            $transaction,
            new FirstAdministratorReservation($sql, $users, $grants),
            $this->policyQueries($planner),
            fn (): string|false => ($this->readFile)('config/account-policy.json')
        );
        $credentials = $this->credentials();
        $clock = new UtcClock();
        $events = new SimpleEventDispatcher();
        $router = new InMemoryCommandRouter();
        $router->registerHandler(
            InvitePendingUserHandler::commandRegistration(),
            new InvitePendingUserHandler(
                $users,
                $grants,
                $transaction,
                $credentials,
                $credentials,
                $clock,
                $events,
                $audit
            )
        );
        $router->registerHandler(
            AssignRoleToUserHandler::commandRegistration(),
            new AssignRoleToUserHandler($users, $roles, $clock, $transaction, $events, $audit)
        );
        $bus = new RoutingCommandBus($router);

        return new FirstAdministratorCommand(static function (EmailAddress $email) use ($bootstrap, $bus): void {
            $bootstrap->run($email, $bus);
        });
    }

    /**
     * Registers only the released invitation worker, with the paired private Mailpit service
     */
    private function deliveryCommand(PdoConnectionInterface $db, AccountSql $sql): DeliverInvitationsCommand
    {
        $grants = new BootstrapInvitations($sql);
        $audit = new PolicyAuditRepository($sql);
        $clock = new UtcClock();
        $events = new SimpleEventDispatcher();
        $transaction = new PolicyTransaction(new YiiTransactionalUnitOfWork($db), $sql);
        $router = new InMemoryCommandRouter();
        $router->registerHandler(
            ExpireInvitationDeliveryHandler::commandRegistration(),
            new ExpireInvitationDeliveryHandler($grants, $transaction, $events, $audit)
        );
        $router->registerHandler(
            DeliverUserInvitationHandler::commandRegistration(),
            new DeliverUserInvitationHandler(
                $grants,
                $transaction,
                $this->credentials(),
                new MailpitInvitationProvider(
                    new Mailer(Transport::fromDsn('smtp://mailpit:1025?auto_tls=false')),
                    $grants,
                    $this->accountOrigin
                ),
                $clock,
                $events,
                $audit
            )
        );

        return new DeliverInvitationsCommand(
            $sql,
            $clock,
            $grants,
            new FirstAdministratorReservation($sql, new PendingAccountUsers($sql), $grants),
            new RoutingCommandBus($router)
        );
    }

    /**
     * Registers the same released preview for operator inspection and bootstrap admission
     */
    private function policyQueries(ManagedPolicyPlanner $planner): RoutingQueryBus
    {
        $queries = new InMemoryQueryRouter();
        $queries->registerHandler(
            PreviewManagedPolicyHandler::queryRegistration(),
            new PreviewManagedPolicyHandler($planner)
        );

        return new RoutingQueryBus($queries);
    }

    /**
     * Reads a separately prepared private delivery key only when needed
     */
    private function credentials(): LocalInvitationCredentials
    {
        return new LocalInvitationCredentials(fn (): string|false => ($this->readFile)('var/invitation.key'));
    }
}
