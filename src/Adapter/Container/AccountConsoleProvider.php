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
use App\Adapter\Persistence\Account\Repository\SqlActivationGrantRepository;
use App\Adapter\Persistence\Account\Repository\SqlAgentRepository;
use App\Adapter\Persistence\Account\Repository\SqlAuditEvidenceRepository;
use App\Adapter\Persistence\Account\Repository\SqlFirstAdministratorReservationStore;
use App\Adapter\Persistence\Account\Repository\SqlManagedPolicyUserRepository;
use App\Adapter\Persistence\Account\Repository\SqlPasswordResetGrantRepository;
use App\Adapter\Persistence\Account\Repository\SqlPermissionRepository;
use App\Adapter\Persistence\Account\Repository\SqlRoleRepository;
use App\Adapter\Persistence\Account\Repository\SqlUserRepository;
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
use Fight\Common\Adapter\Messaging\Query\Routing\QueryRouter;
use Fight\Common\Adapter\Messaging\Query\Routing\ServiceAwareQueryRouter;
use Fight\Common\Adapter\Messaging\Query\RoutingQueryBus;
use Fight\Common\Adapter\Persistence\Yii\YiiTransactionalUnitOfWork;
use Fight\Common\Application\Messaging\Command\SynchronousCommandBus;
use Fight\Common\Application\Messaging\Event\EventDispatcher;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;
use Psr\Container\ContainerInterface;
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
            PdoConnectionInterface::class      => fn (): PdoConnectionInterface =>
                AccountSql::connect(($this->readFile)('var/postgresql.password')),
            AccountSql::class                  => static fn (PdoConnectionInterface $db): AccountSql =>
                new AccountSql($db),
            AccountMigrateCommand::class       => fn (PdoConnectionInterface $db): AccountMigrateCommand =>
                new AccountMigrateCommand(new AccountMigrations(
                    $db,
                    fn (string $name): string|false => ($this->readFile)('config/account-migrations/'.$name)
                )),
            AccountPolicyCommand::class        => $this->policyCommand(...),
            FirstAdministratorCommand::class   => $this->bootstrapCommand(...),
            EventDispatcher::class             => ServiceAwareEventDispatcher::class,
            DeliverInvitationsCommand::class   => $this->deliveryCommand(...),
            ...$this->commandHandlerDefinitions(),
            QueryBus::class                    => RoutingQueryBus::class,
            QueryRouter::class                 => $this->policyQueries(...),
            PreviewManagedPolicyHandler::class => PreviewManagedPolicyHandler::class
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
        QueryBus $queryBus,
        SynchronousCommandBus $commandBus
    ): AccountPolicyCommand {
        return new AccountPolicyCommand(
            $sql,
            fn (): string|false => ($this->readFile)('config/account-policy.json'),
            $queryBus,
            $commandBus
        );
    }

    /**
     * Configures bootstrap with the same writer and command bus as the released handlers
     */
    private function bootstrapCommand(
        PolicyTransaction $transaction,
        SqlFirstAdministratorReservationStore $reservation,
        QueryBus $queryBus,
        SynchronousCommandBus $commandBus
    ): FirstAdministratorCommand {
        $bootstrap = new FirstAdministratorBootstrap(
            $transaction,
            $reservation,
            $queryBus,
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
            UtcClock::class                              => UtcClock::class,
            SqlActivationGrantRepository::class          => SqlActivationGrantRepository::class,
            SqlFirstAdministratorReservationStore::class => SqlFirstAdministratorReservationStore::class,
            SqlUserRepository::class                     => SqlUserRepository::class,
            SqlPermissionRepository::class               => SqlPermissionRepository::class,
            SqlRoleRepository::class                     => SqlRoleRepository::class,
            SqlManagedPolicyUserRepository::class        => SqlManagedPolicyUserRepository::class,
            SqlAgentRepository::class                    => SqlAgentRepository::class,
            SqlAuditEvidenceRepository::class            => SqlAuditEvidenceRepository::class,
            PasswordResetDeliveryClaim::class            => PasswordResetDeliveryClaim::class,
            SqlPasswordResetGrantRepository::class       => static fn (
                AccountSql $sql,
                PasswordResetDeliveryClaim $claim
            ): SqlPasswordResetGrantRepository => new SqlPasswordResetGrantRepository($sql, $claim),
            PolicyTransaction::class                     => static fn (
                PdoConnectionInterface $db,
                AccountSql $sql
            ): PolicyTransaction => new PolicyTransaction(new YiiTransactionalUnitOfWork($db), $sql),
            ManagedPolicyPlanner::class                  => static fn (
                SqlPermissionRepository $permissions,
                SqlRoleRepository $roles,
                SqlManagedPolicyUserRepository $users,
                SqlAgentRepository $agents
            ): ManagedPolicyPlanner => new ManagedPolicyPlanner($permissions, $roles, $users, $agents),
            LocalInvitationCredentials::class            => $this->credentials(...),
            Mailer::class                                => static fn (): Mailer =>
                new Mailer(Transport::fromDsn('smtp://mailpit:1025?auto_tls=false')),
            MailpitInvitationProvider::class             => fn (
                Mailer $mailer,
                SqlActivationGrantRepository $grants
            ): MailpitInvitationProvider => new MailpitInvitationProvider($mailer, $grants, $this->accountOrigin),
            MailpitPasswordResetProvider::class          => fn (
                Mailer $mailer,
                AccountSql $sql,
                SqlPasswordResetGrantRepository $grants,
                SqlUserRepository $users,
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
            ReconcileManagedPolicyHandler::class         => static fn (
                SqlPermissionRepository $permissions,
                SqlRoleRepository $roles,
                ManagedPolicyPlanner $planner,
                PolicyTransaction $transaction,
                UtcClock $clock,
                SqlAuditEvidenceRepository $audit
            ): ReconcileManagedPolicyHandler => new ReconcileManagedPolicyHandler(
                $permissions,
                $roles,
                $planner,
                $transaction,
                new SimpleEventDispatcher(),
                $clock,
                $audit
            ),
            InvitePendingUserHandler::class              => static fn (
                SqlUserRepository $users,
                SqlActivationGrantRepository $grants,
                PolicyTransaction $transaction,
                LocalInvitationCredentials $credentials,
                UtcClock $clock,
                SqlAuditEvidenceRepository $audit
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
            AssignRoleToUserHandler::class               => static fn (
                SqlUserRepository $users,
                SqlRoleRepository $roles,
                UtcClock $clock,
                PolicyTransaction $transaction,
                SqlAuditEvidenceRepository $audit
            ): AssignRoleToUserHandler => new AssignRoleToUserHandler(
                $users,
                $roles,
                $clock,
                $transaction,
                new SimpleEventDispatcher(),
                $audit
            ),
            ExpireInvitationDeliveryHandler::class       => static fn (
                SqlActivationGrantRepository $grants,
                PolicyTransaction $transaction,
                EventDispatcher $events,
                SqlAuditEvidenceRepository $audit
            ): ExpireInvitationDeliveryHandler => new ExpireInvitationDeliveryHandler(
                $grants,
                $transaction,
                $events,
                $audit
            ),
            DeliverUserInvitationHandler::class          => static fn (
                SqlActivationGrantRepository $grants,
                PolicyTransaction $transaction,
                LocalInvitationCredentials $credentials,
                MailpitInvitationProvider $mail,
                UtcClock $clock,
                EventDispatcher $events,
                SqlAuditEvidenceRepository $audit
            ): DeliverUserInvitationHandler => new DeliverUserInvitationHandler(
                $grants,
                $transaction,
                $credentials,
                $mail,
                $clock,
                $events,
                $audit
            ),
            ExpirePasswordResetDeliveryHandler::class    => static fn (
                SqlPasswordResetGrantRepository $grants,
                PolicyTransaction $transaction,
                EventDispatcher $events,
                SqlAuditEvidenceRepository $audit
            ): ExpirePasswordResetDeliveryHandler => new ExpirePasswordResetDeliveryHandler(
                $grants,
                $transaction,
                $events,
                $audit
            ),
            DeliverPasswordResetHandler::class           => fn (
                SqlPasswordResetGrantRepository $grants,
                PolicyTransaction $transaction,
                MailpitPasswordResetProvider $mail,
                UtcClock $clock,
                EventDispatcher $events,
                SqlUserRepository $users,
                SqlAuditEvidenceRepository $audit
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
        SqlActivationGrantRepository $activationGrantRepository,
        SqlFirstAdministratorReservationStore $reservation,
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
    private function policyQueries(ContainerInterface $container): QueryRouter
    {
        $router = new ServiceAwareQueryRouter($container);
        $router->registerHandler(PreviewManagedPolicyHandler::queryRegistration(), PreviewManagedPolicyHandler::class);

        return $router;
    }

    /**
     * Reads a separately prepared private delivery key only when needed
     */
    private function credentials(): LocalInvitationCredentials
    {
        return new LocalInvitationCredentials(fn (): string|false => ($this->readFile)('var/invitation.key'));
    }
}
