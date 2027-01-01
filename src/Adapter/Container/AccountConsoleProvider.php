<?php

declare(strict_types=1);

namespace App\Adapter\Container;

use App\Adapter\Console\AccountMigrateCommand;
use App\Adapter\Console\AccountPolicyCommand;
use App\Adapter\Console\BootstrapInvitationCommand;
use App\Adapter\Console\BootstrapSuperAdminCommand;
use App\Adapter\Console\DeliverInvitationsCommand;
use App\Adapter\HttpsOrigin;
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
use App\Adapter\Persistence\Account\Repository\SqlBootstrapEvidenceRepository;
use App\Adapter\Persistence\Account\Repository\SqlManagedPolicyUserRepository;
use App\Adapter\Persistence\Account\Repository\SqlPasswordResetGrantRepository;
use App\Adapter\Persistence\Account\Repository\SqlPermissionRepository;
use App\Adapter\Persistence\Account\Repository\SqlRoleRepository;
use App\Adapter\Persistence\Account\Repository\SqlUserRepository;
use App\Adapter\Persistence\Account\UtcClock;
use Closure;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\DeliverUserInvitationHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\ExpireInvitationDeliveryHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\ResendInvitationDeliveryHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\RetryInvitationDeliveryHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\QueryHandler\FindInvitationDeliveryStatusHandler;
use Fight\AccessControl\Application\AccessControl\Bootstrap\CommandHandler\BootstrapSuperAdminHandler;
use Fight\AccessControl\Application\AccessControl\ManagedPolicy\CommandHandler\ReconcileManagedPolicyHandler;
use Fight\AccessControl\Application\AccessControl\ManagedPolicy\QueryHandler\PreviewManagedPolicyHandler;
use Fight\AccessControl\Application\AccessControl\ManagedPolicy\Service\ManagedPolicyPlanner;
use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\CommandHandler\DeliverPasswordResetHandler;
use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\CommandHandler\ExpirePasswordResetDeliveryHandler;
use Fight\AccessControl\Application\AccessControl\User\QueryHandler\GetUserByIdHandler;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPolicy;
use Fight\Common\Adapter\Messaging\Event\Sync\ServiceAwareEventDispatcher;
use Fight\Common\Adapter\Messaging\Event\Sync\SimpleEventDispatcher;
use Fight\Common\Adapter\Messaging\Query\Routing\QueryRouter;
use Fight\Common\Adapter\Messaging\Query\Routing\ServiceAwareQueryRouter;
use Fight\Common\Adapter\Messaging\Query\RoutingQueryBus;
use Fight\Common\Adapter\Persistence\Yii\YiiTransactionalUnitOfWork;
use Fight\Common\Application\Messaging\Command\SynchronousCommandBus;
use Fight\Common\Application\Messaging\Event\EventDispatcher;
use Fight\Common\Application\Messaging\Query\QueryBus;
use LogicException;
use Psr\Container\ContainerInterface;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;
use Yiisoft\Di\ServiceProviderInterface;

/**
 * Class AccountConsoleProvider
 *
 * Registers only local account policy, Super Admin bootstrap and credential delivery console commands.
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
            PdoConnectionInterface::class              => fn (): PdoConnectionInterface =>
                AccountSql::connect(($this->readFile)('var/postgresql.password')),
            AccountSql::class                          => static fn (PdoConnectionInterface $db): AccountSql =>
                new AccountSql($db),
            AccountMigrateCommand::class               => fn (PdoConnectionInterface $db): AccountMigrateCommand =>
                new AccountMigrateCommand(new AccountMigrations(
                    $db,
                    fn (string $name): string|false => ($this->readFile)('config/account-migrations/'.$name)
                )),
            AccountPolicyCommand::class                => $this->policyCommand(...),
            BootstrapSuperAdminCommand::class          => static fn (
                SynchronousCommandBus $commands
            ): BootstrapSuperAdminCommand => new BootstrapSuperAdminCommand($commands, SystemId::generate()),
            BootstrapInvitationCommand::class          => static fn (
                QueryBus $queries,
                SynchronousCommandBus $commands
            ): BootstrapInvitationCommand => new BootstrapInvitationCommand($queries, $commands, SystemId::generate()),
            EventDispatcher::class                     => ServiceAwareEventDispatcher::class,
            DeliverInvitationsCommand::class           => $this->deliveryCommand(...),
            ...$this->commandHandlerDefinitions(),
            QueryBus::class                            => RoutingQueryBus::class,
            QueryRouter::class                         => $this->consoleQueries(...),
            PreviewManagedPolicyHandler::class         => PreviewManagedPolicyHandler::class,
            GetUserByIdHandler::class                  => static fn (SqlUserRepository $users): GetUserByIdHandler =>
                new GetUserByIdHandler($users),
            FindInvitationDeliveryStatusHandler::class => static fn (
                SqlActivationGrantRepository $grants
            ): FindInvitationDeliveryStatusHandler => new FindInvitationDeliveryStatusHandler($grants)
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
     * Registers the console commands and their shared writer, repositories and transport
     *
     * @return array<string, mixed>
     */
    private function commandHandlerDefinitions(): array
    {
        return [
            ...SynchronousMessagingProvider::commandDefinitions([
                ReconcileManagedPolicyHandler::commandRegistration()      => ReconcileManagedPolicyHandler::class,
                BootstrapSuperAdminHandler::commandRegistration()         => BootstrapSuperAdminHandler::class,
                RetryInvitationDeliveryHandler::commandRegistration()     => RetryInvitationDeliveryHandler::class,
                ResendInvitationDeliveryHandler::commandRegistration()    => ResendInvitationDeliveryHandler::class,
                ExpireInvitationDeliveryHandler::commandRegistration()    => ExpireInvitationDeliveryHandler::class,
                DeliverUserInvitationHandler::commandRegistration()       => DeliverUserInvitationHandler::class,
                ExpirePasswordResetDeliveryHandler::commandRegistration() => ExpirePasswordResetDeliveryHandler::class,
                DeliverPasswordResetHandler::commandRegistration()        => DeliverPasswordResetHandler::class
            ]),
            UtcClock::class                           => UtcClock::class,
            SqlActivationGrantRepository::class       => SqlActivationGrantRepository::class,
            SqlUserRepository::class                  => static fn (
                AccountSql $sql,
                SqlRoleRepository $catalog
            ): SqlUserRepository => new SqlUserRepository($sql, $catalog),
            SqlPermissionRepository::class            => SqlPermissionRepository::class,
            SqlRoleRepository::class                  => SqlRoleRepository::class,
            SqlManagedPolicyUserRepository::class     => SqlManagedPolicyUserRepository::class,
            SqlAgentRepository::class                 => SqlAgentRepository::class,
            SqlAuditEvidenceRepository::class         => SqlAuditEvidenceRepository::class,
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
                SqlPermissionRepository $permissions,
                SqlRoleRepository $roles,
                SqlManagedPolicyUserRepository $users,
                SqlAgentRepository $agents
            ): ManagedPolicyPlanner => new ManagedPolicyPlanner($permissions, $roles, $users, $agents),
            LocalInvitationCredentials::class         => $this->credentials(...),
            Mailer::class                             => static fn (): Mailer =>
                new Mailer(Transport::fromDsn('smtp://mailpit:1025?auto_tls=false')),
            MailpitInvitationProvider::class          => fn (
                Mailer $mailer,
                SqlActivationGrantRepository $grants
            ): MailpitInvitationProvider => new MailpitInvitationProvider($mailer, $grants, $this->accountOrigin),
            MailpitPasswordResetProvider::class       => fn (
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
            ReconcileManagedPolicyHandler::class      => static fn (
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
            SqlBootstrapEvidenceRepository::class     => SqlBootstrapEvidenceRepository::class,
            BootstrapSuperAdminHandler::class         => $this->bootstrapHandler(...),
            RetryInvitationDeliveryHandler::class     => static fn (
                SqlActivationGrantRepository $grants,
                PolicyTransaction $transaction,
                UtcClock $clock,
                EventDispatcher $events,
                SqlAuditEvidenceRepository $audit
            ): RetryInvitationDeliveryHandler => new RetryInvitationDeliveryHandler(
                $grants,
                $transaction,
                $clock,
                $events,
                $audit
            ),
            ResendInvitationDeliveryHandler::class    => static fn (
                SqlActivationGrantRepository $grants,
                PolicyTransaction $transaction,
                LocalInvitationCredentials $credentials,
                UtcClock $clock,
                EventDispatcher $events,
                SqlAuditEvidenceRepository $audit
            ): ResendInvitationDeliveryHandler => new ResendInvitationDeliveryHandler(
                $grants,
                $transaction,
                $credentials,
                $credentials,
                $clock,
                $events,
                $audit
            ),
            ExpireInvitationDeliveryHandler::class    => static fn (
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
            DeliverUserInvitationHandler::class       => static fn (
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
            ExpirePasswordResetDeliveryHandler::class => static fn (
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
            DeliverPasswordResetHandler::class        => fn (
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
     * Composes the package bootstrap on the shared PostgreSQL writer
     */
    private function bootstrapHandler(
        SqlBootstrapEvidenceRepository $evidence,
        SqlUserRepository $users,
        SqlRoleRepository $roles,
        SqlPermissionRepository $permissions,
        SqlActivationGrantRepository $grants,
        PolicyTransaction $transaction,
        LocalInvitationCredentials $credentials,
        UtcClock $clock
    ): BootstrapSuperAdminHandler {
        $source = ($this->readFile)('config/account-policy.json');
        $definition = $source === false ? null : json_decode($source, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($definition)) {
            throw new LogicException('Missing or invalid versioned policy.');
        }

        return new BootstrapSuperAdminHandler(
            ManagedPolicy::fromArray($definition),
            $evidence,
            $users,
            $roles,
            $permissions,
            $grants,
            $transaction,
            $credentials,
            $credentials,
            $clock
        );
    }

    /**
     * Configures the worker with its repositories and the shared command bus
     */
    private function deliveryCommand(
        AccountSql $sql,
        UtcClock $clock,
        SqlActivationGrantRepository $activationGrantRepository,
        SynchronousCommandBus $commandBus,
        SqlPasswordResetGrantRepository $passwordResetGrantRepository
    ): DeliverInvitationsCommand {
        if (!HttpsOrigin::isValid($this->accountOrigin)) {
            throw new LogicException('Set YII_ACCOUNT_ORIGIN to the verified HTTPS origin before invitation delivery.');
        }

        return new DeliverInvitationsCommand(
            $sql,
            $clock,
            $activationGrantRepository,
            $commandBus,
            $passwordResetGrantRepository
        );
    }

    /**
     * Registers the released queries for operator inspection
     */
    private function consoleQueries(ContainerInterface $container): QueryRouter
    {
        $router = new ServiceAwareQueryRouter($container);
        $handlers = [
            PreviewManagedPolicyHandler::class, GetUserByIdHandler::class, FindInvitationDeliveryStatusHandler::class
        ];
        foreach ($handlers as $handler) {
            $router->registerHandler($handler::queryRegistration(), $handler);
        }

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
