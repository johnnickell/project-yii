<?php

declare(strict_types=1);

namespace App\Adapter\Container;

use App\Adapter\Account\AccountOrigin;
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
use Fight\Common\Adapter\Messaging\Event\Sync\ServiceAwareEventDispatcher;
use Fight\Common\Adapter\Messaging\Event\Sync\SimpleEventDispatcher;
use Fight\Common\Adapter\Messaging\Query\Routing\InMemoryQueryRouter;
use Fight\Common\Adapter\Messaging\Query\RoutingQueryBus;
use Fight\Common\Adapter\Persistence\Yii\YiiTransactionalUnitOfWork;
use Fight\Common\Application\Messaging\Command\SynchronousCommandBus;
use Fight\Common\Application\Messaging\Event\EventDispatcher;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;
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
            DeliverInvitationsCommand::class => $this->deliveryCommand(...),
            ...$this->commandHandlerDefinitions()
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
     * Configures policy preview and apply to use their shared buses
     */
    private function policyCommand(
        AccountSql $sql,
        ManagedPolicyPlanner $planner,
        SynchronousCommandBus $commandBus
    ): AccountPolicyCommand {
        return new AccountPolicyCommand(
            $sql,
            fn (): string|false => ($this->readFile)('config/account-policy.json'),
            $this->policyQueries($planner),
            $commandBus
        );
    }

    /**
     * Configures bootstrap with the same writer and command bus as the released handlers
     */
    private function bootstrapCommand(
        PolicyTransaction $transaction,
        FirstAdministratorReservation $reservation,
        PermissionCatalog $permissions,
        RoleCatalog $roles,
        PendingAccountUsers $users,
        PolicyAgentReferences $agents,
        SynchronousCommandBus $commandBus
    ): FirstAdministratorCommand {
        $bootstrap = new FirstAdministratorBootstrap(
            $transaction,
            $reservation,
            $this->policyQueries(new ManagedPolicyPlanner($permissions, $roles, $users, $agents)),
            fn (): string|false => ($this->readFile)('config/account-policy.json')
        );

        return new FirstAdministratorCommand(static function (EmailAddress $email) use ($bootstrap, $commandBus): void {
            $bootstrap->run($email, $commandBus);
        });
    }

    /**
     * Registers the console commands and their shared writer, repositories and transport
     *
     * @return array<string, mixed>
     */
    private function commandHandlerDefinitions(): array
    {
        return [
            ...SynchronousMessagingProvider::commandDefinitions([
                ReconcileManagedPolicyHandler::commandRegistration()      => ReconcileManagedPolicyHandler::class,
                InvitePendingUserHandler::commandRegistration()           => InvitePendingUserHandler::class,
                AssignRoleToUserHandler::commandRegistration()            => AssignRoleToUserHandler::class,
                ExpireInvitationDeliveryHandler::commandRegistration()    => ExpireInvitationDeliveryHandler::class,
                DeliverUserInvitationHandler::commandRegistration()       => DeliverUserInvitationHandler::class,
                ExpirePasswordResetDeliveryHandler::commandRegistration() => ExpirePasswordResetDeliveryHandler::class,
                DeliverPasswordResetHandler::commandRegistration()        => DeliverPasswordResetHandler::class
            ]),
            UtcClock::class                           => UtcClock::class,
            BootstrapInvitations::class               => BootstrapInvitations::class,
            FirstAdministratorReservation::class      => FirstAdministratorReservation::class,
            PendingAccountUsers::class                => PendingAccountUsers::class,
            PermissionCatalog::class                  => PermissionCatalog::class,
            RoleCatalog::class                        => RoleCatalog::class,
            PolicyUserReferences::class               => PolicyUserReferences::class,
            PolicyAgentReferences::class              => PolicyAgentReferences::class,
            PolicyAuditRepository::class              => PolicyAuditRepository::class,
            PasswordResetDeliveryClaim::class         => PasswordResetDeliveryClaim::class,
            SqlPasswordResetGrantRepository::class    => static fn (
                AccountSql $sql,
                PasswordResetDeliveryClaim $claim
            ): SqlPasswordResetGrantRepository => new SqlPasswordResetGrantRepository($sql, $claim),
            PolicyTransaction::class                  => static fn (
                PdoConnectionInterface $db,
                AccountSql $sql
            ): PolicyTransaction => new PolicyTransaction(new YiiTransactionalUnitOfWork($db), $sql),
            ManagedPolicyPlanner::class               => static fn (
                PermissionCatalog $permissions,
                RoleCatalog $roles,
                PolicyUserReferences $users,
                PolicyAgentReferences $agents
            ): ManagedPolicyPlanner => new ManagedPolicyPlanner($permissions, $roles, $users, $agents),
            LocalInvitationCredentials::class         => $this->credentials(...),
            Mailer::class                             => static fn (): Mailer =>
                new Mailer(Transport::fromDsn('smtp://mailpit:1025?auto_tls=false')),
            MailpitInvitationProvider::class          => fn (
                Mailer $mailer,
                BootstrapInvitations $grants
            ): MailpitInvitationProvider => new MailpitInvitationProvider($mailer, $grants, $this->accountOrigin),
            MailpitPasswordResetProvider::class       => fn (
                Mailer $mailer,
                AccountSql $sql,
                SqlPasswordResetGrantRepository $grants,
                PendingAccountUsers $users,
                UtcClock $clock,
                PasswordResetDeliveryClaim $claim
            ): MailpitPasswordResetProvider => new MailpitPasswordResetProvider(
                $mailer,
                $sql,
                $grants,
                $users,
                $clock,
                $this->accountOrigin,
                $claim
            ),
            ReconcileManagedPolicyHandler::class      => static fn (
                PermissionCatalog $permissions,
                RoleCatalog $roles,
                ManagedPolicyPlanner $planner,
                PolicyTransaction $transaction,
                UtcClock $clock,
                PolicyAuditRepository $audit
            ): ReconcileManagedPolicyHandler => new ReconcileManagedPolicyHandler(
                $permissions,
                $roles,
                $planner,
                $transaction,
                new SimpleEventDispatcher(),
                $clock,
                $audit
            ),
            InvitePendingUserHandler::class           => static fn (
                PendingAccountUsers $users,
                BootstrapInvitations $grants,
                PolicyTransaction $transaction,
                LocalInvitationCredentials $credentials,
                UtcClock $clock,
                PolicyAuditRepository $audit
            ): InvitePendingUserHandler => new InvitePendingUserHandler(
                $users,
                $grants,
                $transaction,
                $credentials,
                $credentials,
                $clock,
                new SimpleEventDispatcher(),
                $audit
            ),
            AssignRoleToUserHandler::class            => static fn (
                PendingAccountUsers $users,
                RoleCatalog $roles,
                UtcClock $clock,
                PolicyTransaction $transaction,
                PolicyAuditRepository $audit
            ): AssignRoleToUserHandler => new AssignRoleToUserHandler(
                $users,
                $roles,
                $clock,
                $transaction,
                new SimpleEventDispatcher(),
                $audit
            ),
            ExpireInvitationDeliveryHandler::class    => static fn (
                BootstrapInvitations $grants,
                PolicyTransaction $transaction,
                EventDispatcher $events,
                PolicyAuditRepository $audit
            ): ExpireInvitationDeliveryHandler => new ExpireInvitationDeliveryHandler(
                $grants,
                $transaction,
                $events,
                $audit
            ),
            DeliverUserInvitationHandler::class       => static fn (
                BootstrapInvitations $grants,
                PolicyTransaction $transaction,
                LocalInvitationCredentials $credentials,
                MailpitInvitationProvider $mail,
                UtcClock $clock,
                EventDispatcher $events,
                PolicyAuditRepository $audit
            ): DeliverUserInvitationHandler => new DeliverUserInvitationHandler(
                $grants,
                $transaction,
                $credentials,
                $mail,
                $clock,
                $events,
                $audit
            ),
            ExpirePasswordResetDeliveryHandler::class => static fn (
                SqlPasswordResetGrantRepository $grants,
                PolicyTransaction $transaction,
                EventDispatcher $events,
                PolicyAuditRepository $audit
            ): ExpirePasswordResetDeliveryHandler => new ExpirePasswordResetDeliveryHandler(
                $grants,
                $transaction,
                $events,
                $audit
            ),
            DeliverPasswordResetHandler::class        => fn (
                SqlPasswordResetGrantRepository $grants,
                PolicyTransaction $transaction,
                MailpitPasswordResetProvider $mail,
                UtcClock $clock,
                EventDispatcher $events,
                PendingAccountUsers $users,
                PolicyAuditRepository $audit
            ): DeliverPasswordResetHandler => new DeliverPasswordResetHandler(
                $grants,
                $transaction,
                new LocalInvitationCredentials(fn (): string|false => ($this->readFile)('var/password-reset.key')),
                $mail,
                $clock,
                $events,
                $users,
                $audit
            )
        ];
    }

    /**
     * Configures the worker with its repositories and the shared command bus
     */
    private function deliveryCommand(
        AccountSql $sql,
        UtcClock $clock,
        BootstrapInvitations $activationGrantRepository,
        FirstAdministratorReservation $reservation,
        SynchronousCommandBus $commandBus,
        SqlPasswordResetGrantRepository $passwordResetGrantRepository
    ): DeliverInvitationsCommand {
        if (!AccountOrigin::isValid($this->accountOrigin)) {
            throw new LogicException('Set YII_ACCOUNT_ORIGIN to the verified HTTPS origin before invitation delivery.');
        }

        return new DeliverInvitationsCommand(
            $sql,
            $clock,
            $activationGrantRepository,
            $reservation,
            $commandBus,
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
