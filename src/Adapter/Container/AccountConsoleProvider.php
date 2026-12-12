<?php

declare(strict_types=1);

namespace App\Adapter\Container;

use App\Adapter\Console\AccountMigrateCommand;
use App\Adapter\Console\AccountPolicyCommand;
use App\Adapter\Console\DeliverInvitationsCommand;
use App\Adapter\Console\FirstAdministratorCommand;
use App\Adapter\Mail\Account\MailpitInvitationProvider;
use App\Adapter\Mail\Account\MailpitPasswordResetProvider;
use App\Adapter\Persistence\Account\AccountMigrations;
use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\LocalInvitationCredentials;
use App\Adapter\Persistence\Account\PasswordResetDeliveryClaim;
use App\Adapter\Persistence\Account\PolicyTransaction;
use App\Adapter\Persistence\Account\Repository\BootstrapInvitations;
use App\Adapter\Persistence\Account\Repository\FirstAdministratorReservation;
use App\Adapter\Persistence\Account\Repository\PendingAccountUsers;
use App\Adapter\Persistence\Account\Repository\PermissionCatalog;
use App\Adapter\Persistence\Account\Repository\PolicyAgentReferences;
use App\Adapter\Persistence\Account\Repository\PolicyAuditRepository;
use App\Adapter\Persistence\Account\Repository\PolicyUserReferences;
use App\Adapter\Persistence\Account\Repository\RoleCatalog;
use App\Adapter\Persistence\Account\Repository\SqlPasswordResetGrantRepository;
use App\Adapter\Persistence\Account\UtcClock;
use App\Application\AccessControl\Bootstrap\FirstAdministratorBootstrap;
use Closure;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\DeliverUserInvitationHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\ExpireInvitationDeliveryHandler;
use Fight\AccessControl\Application\AccessControl\ManagedPolicy\CommandHandler\ReconcileManagedPolicyHandler;
use Fight\AccessControl\Application\AccessControl\ManagedPolicy\QueryHandler\PreviewManagedPolicyHandler;
use Fight\AccessControl\Application\AccessControl\ManagedPolicy\Service\ManagedPolicyPlanner;
use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\CommandHandler\DeliverPasswordResetHandler;
use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\CommandHandler\ExpirePasswordResetDeliveryHandler;
use Fight\AccessControl\Application\AccessControl\User\CommandHandler\AssignRoleToUserHandler;
use Fight\AccessControl\Application\AccessControl\User\CommandHandler\InvitePendingUserHandler;
use Fight\Common\Adapter\Messaging\Command\Sync\Routing\InMemoryCommandRouter;
use Fight\Common\Adapter\Messaging\Command\Sync\RoutingCommandBus;
use Fight\Common\Adapter\Messaging\Event\Sync\ServiceAwareEventDispatcher;
use Fight\Common\Adapter\Messaging\Event\Sync\SimpleEventDispatcher;
use Fight\Common\Adapter\Messaging\Query\Routing\InMemoryQueryRouter;
use Fight\Common\Adapter\Messaging\Query\RoutingQueryBus;
use Fight\Common\Adapter\Persistence\Yii\YiiTransactionalUnitOfWork;
use Fight\Common\Application\Messaging\Event\EventDispatcher;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;
use Yiisoft\Di\ServiceProviderInterface;

/**
 * Class AccountConsoleProvider
 *
 * Registers only local account policy, first-administrator and credential delivery console commands.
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
            PdoConnectionInterface::class    => fn (): PdoConnectionInterface =>
                AccountSql::connect(($this->readFile)('var/postgresql.password')),
            AccountSql::class                => static fn (PdoConnectionInterface $db): AccountSql =>
                new AccountSql($db),
            AccountMigrateCommand::class     => fn (PdoConnectionInterface $db): AccountMigrateCommand =>
                new AccountMigrateCommand(new AccountMigrations(
                    $db,
                    fn (string $name): string|false => ($this->readFile)('config/account-migrations/'.$name)
                )),
            AccountPolicyCommand::class      => $this->policyCommand(...),
            FirstAdministratorCommand::class => $this->bootstrapCommand(...),
            EventDispatcher::class           => ServiceAwareEventDispatcher::class,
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
     * Registers the released invitation and reset workers with the paired private Mailpit service
     */
    private function deliveryCommand(
        PdoConnectionInterface $db,
        AccountSql $sql,
        EventDispatcher $eventDispatcher
    ): DeliverInvitationsCommand {
        $activationGrantRepository = new BootstrapInvitations($sql);
        $auditRepository = new PolicyAuditRepository($sql);
        $clock = new UtcClock();
        $transaction = new PolicyTransaction(new YiiTransactionalUnitOfWork($db), $sql);
        $commandRouter = new InMemoryCommandRouter();
        $mailer = new Mailer(Transport::fromDsn('smtp://mailpit:1025?auto_tls=false'));
        $commandRouter->registerHandler(
            ExpireInvitationDeliveryHandler::commandRegistration(),
            new ExpireInvitationDeliveryHandler(
                $activationGrantRepository,
                $transaction,
                $eventDispatcher,
                $auditRepository
            )
        );
        $commandRouter->registerHandler(
            DeliverUserInvitationHandler::commandRegistration(),
            new DeliverUserInvitationHandler(
                $activationGrantRepository,
                $transaction,
                $this->credentials(),
                new MailpitInvitationProvider($mailer, $activationGrantRepository, $this->accountOrigin),
                $clock,
                $eventDispatcher,
                $auditRepository
            )
        );

        $userRepository = new PendingAccountUsers($sql);
        $deliveryClaim = new PasswordResetDeliveryClaim();
        $passwordResetGrantRepository = new SqlPasswordResetGrantRepository($sql, $deliveryClaim);
        $commandRouter->registerHandler(
            ExpirePasswordResetDeliveryHandler::commandRegistration(),
            new ExpirePasswordResetDeliveryHandler(
                $passwordResetGrantRepository,
                $transaction,
                $eventDispatcher,
                $auditRepository
            )
        );
        $commandRouter->registerHandler(
            DeliverPasswordResetHandler::commandRegistration(),
            new DeliverPasswordResetHandler(
                $passwordResetGrantRepository,
                $transaction,
                new LocalInvitationCredentials(fn (): string|false => ($this->readFile)('var/password-reset.key')),
                new MailpitPasswordResetProvider(
                    $mailer,
                    $sql,
                    $passwordResetGrantRepository,
                    $userRepository,
                    $clock,
                    $this->accountOrigin,
                    $deliveryClaim
                ),
                $clock,
                $eventDispatcher,
                $userRepository,
                $auditRepository
            )
        );

        return new DeliverInvitationsCommand(
            $sql,
            $clock,
            $activationGrantRepository,
            new FirstAdministratorReservation($sql, $userRepository, $activationGrantRepository),
            new RoutingCommandBus($commandRouter),
            $passwordResetGrantRepository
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
