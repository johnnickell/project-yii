<?php

declare(strict_types=1);

namespace App\Adapter\Container;

use App\Adapter\Account\RandomPasswordResetCredentials;
use App\Adapter\Account\RandomRefreshCredentials;
use App\Adapter\Http\Account\AccountIdentityReader;
use App\Adapter\Http\Account\AccountPasswordPolicy;
use App\Adapter\Http\Account\AccountTransport;
use App\Adapter\Http\Action\Api\AccountIdentityAction;
use App\Adapter\Http\Action\Api\ActivateInvitationAction;
use App\Adapter\Http\Action\Api\CsrfProofAction;
use App\Adapter\Http\Action\Api\FormSchemaAction;
use App\Adapter\Http\Action\Api\InvitePendingUserAction;
use App\Adapter\Http\Action\Api\LoginAction;
use App\Adapter\Http\Action\Api\LogoutAction;
use App\Adapter\Http\Action\Api\Password\ChangePasswordAction;
use App\Adapter\Http\Action\Api\Password\CompletePasswordResetAction;
use App\Adapter\Http\Action\Api\Password\RequestPasswordResetAction;
use App\Adapter\Http\Action\Api\RefreshSessionAction;
use App\Adapter\Http\Action\Web\ConsoleDocumentAction;
use App\Adapter\Http\Middleware\Account\AccountMutationInput;
use App\Adapter\Http\Middleware\Account\PasswordChangeAdmission;
use App\Adapter\Http\Middleware\ApiBoundary;
use App\Adapter\Http\Responder\Api\AccountReadResponder;
use App\Adapter\Http\Responder\Api\AccountSessionResponder;
use App\Adapter\Http\Responder\Api\InvitationResponder;
use App\Adapter\Http\Responder\Web\AccountShellResponder;
use App\Adapter\Persistence\Account\AccountAttemptBudget;
use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\LocalInvitationCredentials;
use App\Adapter\Persistence\Account\PolicyTransaction;
use App\Adapter\Persistence\Account\Repository\SqlActivationGrantRepository;
use App\Adapter\Persistence\Account\Repository\SqlAuditEvidenceRepository;
use App\Adapter\Persistence\Account\Repository\SqlPasswordResetGrantRepository;
use App\Adapter\Persistence\Account\Repository\SqlPermissionRepository;
use App\Adapter\Persistence\Account\Repository\SqlRefreshSessionRepository;
use App\Adapter\Persistence\Account\Repository\SqlRoleRepository;
use App\Adapter\Persistence\Account\Repository\SqlUserRepository;
use App\Adapter\Persistence\Account\UtcClock;
use Closure;
use DateInterval;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthoritativePrincipalResolver;
use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\CommandHandler\RequestPasswordResetHandler;
use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\RefreshCredentialGenerator;
use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\SessionRevocationService;
use Fight\AccessControl\Application\AccessControl\RefreshSession\SessionLifecycle;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Application\AccessControl\User\Authentication\TokenIssuer;
use Fight\AccessControl\Application\AccessControl\User\Authentication\UserAuthentication;
use Fight\AccessControl\Application\AccessControl\User\CommandHandler\InvitePendingUserHandler;
use Fight\AccessControl\Application\AccessControl\User\PasswordManagement;
use Fight\AccessControl\Application\AccessControl\User\Security\AuthenticationTokenPolicy;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPolicy;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrantRepository;
use Fight\AccessControl\Domain\AccessControl\User\PasswordHash;
use Fight\Common\Adapter\Auth\Security\JwtDecoder;
use Fight\Common\Adapter\Auth\Security\JwtEncoder;
use Fight\Common\Adapter\Http\Error\SafeHttpDiagnostics;
use Fight\Common\Adapter\Http\Error\SafeHttpErrorPolicy;
use Fight\Common\Adapter\Http\Psr17\JSendResponseFactory;
use Fight\Common\Adapter\Messaging\Event\Sync\ServiceAwareEventDispatcher;
use Fight\Common\Adapter\Middleware\Psr15\JsonRequestMiddleware;
use Fight\Common\Adapter\Middleware\Psr15\SafeJSendErrorMiddleware;
use Fight\Common\Adapter\Persistence\Yii\YiiTransactionalUnitOfWork;
use Fight\Common\Adapter\Templating\TwigEngine;
use Fight\Common\Application\Auth\Security\PasswordHasher;
use Fight\Common\Application\Auth\Security\PasswordValidator;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Event\EventDispatcher;
use Fight\Common\Application\Templating\TemplateEngine;
use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionClass;
use Throwable;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Yiisoft\Db\Pgsql\Connection;
use Yiisoft\Di\ServiceProviderInterface;
use Yiisoft\Middleware\Dispatcher\MiddlewareDispatcher;
use Yiisoft\Middleware\Dispatcher\MiddlewareFactory;
use Yiisoft\Router\CurrentRoute;
use Yiisoft\Router\FastRoute\UrlMatcher as NativeUrlMatcher;
use Yiisoft\Router\Middleware\Router;
use Yiisoft\Router\RouteCollection;
use Yiisoft\Router\UrlMatcherInterface;
use Yiisoft\Yii\Http\Application;

/**
 * Class HttpApplicationProvider
 */
final readonly class HttpApplicationProvider implements ServiceProviderInterface
{
    private const string DUMMY_PASSWORD_HASH = <<<'HASH'
    $argon2id$v=19$m=65536,t=4,p=1$bC8ycFFROHJvZ0RoOTNuMA$FiDiHEgyRp21uATF2XFQ5FML6w2q3VhUbBxg/yTXGmw
    HASH;

    /**
     * Constructs HttpApplicationProvider
     *
     * @param ProviderContext $context
     * @param (Closure(string): (string|false))|null $readAccountFile
     */
    public function __construct(private ProviderContext $context, private ?Closure $readAccountFile = null)
    {
    }

    /**
     * Returns HTTP application definitions
     *
     * @return array<string, mixed>
     */
    public function getDefinitions(): array
    {
        return [
            Psr17Factory::class                   => Psr17Factory::class,
            ResponseFactoryInterface::class       => fn (Psr17Factory $factory): ResponseFactoryInterface => $factory,
            StreamFactoryInterface::class         => fn (Psr17Factory $factory): StreamFactoryInterface => $factory,
            JSendResponseFactory::class           => JSendResponseFactory::class,
            JsonRequestMiddleware::class          => JsonRequestMiddleware::class,
            SafeJSendErrorMiddleware::class       => static fn (
                JSendResponseFactory $responses,
                ContainerInterface $container
            ): SafeJSendErrorMiddleware => new SafeJSendErrorMiddleware(
                $responses,
                new SafeHttpErrorPolicy(),
                new readonly class (
                    $container->has(LoggerInterface::class) ? $container->get(LoggerInterface::class) : new NullLogger()
                ) implements SafeHttpDiagnostics {
                    /**
                     * Constructs the redacted diagnostic sink
                     */
                    public function __construct(private LoggerInterface $logger)
                    {
                    }

                    /** @inheritDoc */
                    public function report(Throwable $failure): void
                    {
                        $this->logger->error('HTTP request failed.');
                    }
                }
            ),
            ConsoleDocumentAction::class          => ConsoleDocumentAction::class,
            AccountShellResponder::class          => fn (
                TemplateEngine $templates,
                ResponseFactoryInterface $responses,
                StreamFactoryInterface $streams
            ): AccountShellResponder => new AccountShellResponder(
                $templates->exists(AccountShellResponder::TEMPLATE) ? $templates : new TwigEngine(
                    new Environment(new FilesystemLoader($this->context->root.'/resources/views'))
                ),
                $responses,
                $streams,
                function (): string|false {
                    $path = $this->context->root.'/public/dist/.vite/manifest.json';

                    return is_file($path) ? file_get_contents($path) : false;
                }
            ),
            AccountTransport::class               => fn (): AccountTransport => new AccountTransport(
                $this->context->parameters['app.browser_origin'],
                $this->context->parameters['app.account_csrf_key']
            ),
            AccountReadResponder::class           => AccountReadResponder::class,
            CsrfProofAction::class                => CsrfProofAction::class,
            FormSchemaAction::class               => fn (
                JSendResponseFactory $responses,
                CurrentRoute $route
            ): FormSchemaAction => new FormSchemaAction(
                $responses,
                $route,
                require $this->context->root.'/config/validations.php'
            ),
            AccountIdentityAction::class          => fn (
                AccountReadResponder $responder
            ): AccountIdentityAction => new AccountIdentityAction(
                $responder,
                new UtcClock(),
                $this->accountTokenDecoder(),
                new AccountIdentityReader(new UtcClock(), $this->connection(...))
            ),
            ...$this->accountMutationDefinitions(),
            ...$this->passwordDefinitions(),
            ...SynchronousMessagingProvider::commandDefinitions([
                RequestPasswordResetHandler::commandRegistration() => RequestPasswordResetHandler::class,
                InvitePendingUserHandler::commandRegistration()    => InvitePendingUserHandler::class
            ]),
            AuthoritativePrincipalResolver::class => $this->principalResolver(...),
            InvitationResponder::class            => InvitationResponder::class,
            InvitePendingUserAction::class        => fn (
                Clock $clock,
                AuthoritativePrincipalResolver $principalResolver,
                AccountMutationInput $input,
                CommandBus $commands,
                InvitationResponder $responder
            ): InvitePendingUserAction => new InvitePendingUserAction(
                $clock,
                $this->accountTokenDecoder(),
                $principalResolver,
                $input,
                $commands,
                $responder
            ),
            SqlPermissionRepository::class        => SqlPermissionRepository::class,
            SqlRoleRepository::class              => SqlRoleRepository::class,
            SqlUserRepository::class              => static fn (
                AccountSql $sql,
                SqlRoleRepository $roles
            ): SqlUserRepository => new SqlUserRepository($sql, $roles),
            SqlActivationGrantRepository::class   => SqlActivationGrantRepository::class,
            SqlAuditEvidenceRepository::class     => SqlAuditEvidenceRepository::class,
            InvitePendingUserHandler::class       => $this->invitePendingUserHandler(...),
            ApiBoundary::class                    => fn (ContainerInterface $container): ApiBoundary =>
                new ApiBoundary(
                    $this->context->parameters['app.browser_origin'],
                    $container->get(JSendResponseFactory::class),
                    $container->has(LoggerInterface::class) ? $container->get(LoggerInterface::class) : new NullLogger()
                ),
            UrlMatcherInterface::class            => fn (RouteCollection $routes): UrlMatcherInterface =>
                new NativeUrlMatcher($routes),
            CurrentRoute::class                   => CurrentRoute::class,
            MiddlewareDispatcher::class           => fn (ContainerInterface $container): MiddlewareDispatcher =>
                new MiddlewareDispatcher(new MiddlewareFactory($container))->withMiddlewares([
                    SafeJSendErrorMiddleware::class,
                    ApiBoundary::class,
                    Router::class
                ]),
            Application::class                    => fn (ContainerInterface $container): Application =>
                new Application(
                    $container->get(MiddlewareDispatcher::class),
                    null,
                    $container->get(ConsoleDocumentAction::class)
                )
        ];
    }

    /**
     * Returns no HTTP application extensions
     *
     * @return array<string, mixed>
     */
    public function getExtensions(): array
    {
        return [];
    }

    /**
     * Composes the two released synchronous lifecycle entry points on one writer connection
     *
     * @return array<string, mixed>
     */
    private function accountMutationDefinitions(): array
    {
        return [
            AccountMutationInput::class       => static fn (AccountTransport $transport): AccountMutationInput =>
                new AccountMutationInput($transport, new UtcClock()),
            ActivateInvitationAction::class   => fn (
                AccountSessionResponder $responder,
                ContainerInterface $container
            ): ActivateInvitationAction => new ActivateInvitationAction(
                $responder,
                $this->deferService($container, AccountAttemptBudget::class),
                $this->deferService($container, AccountPasswordPolicy::class),
                $this->deferService($container, UserAuthentication::class)
            ),
            LoginAction::class                => fn (
                AccountSessionResponder $responder,
                ContainerInterface $container
            ): LoginAction => new LoginAction(
                $responder,
                $this->deferService($container, AccountAttemptBudget::class),
                $this->deferService($container, UserAuthentication::class)
            ),
            RefreshSessionAction::class       => fn (
                AccountSessionResponder $responder,
                ContainerInterface $container
            ): RefreshSessionAction => new RefreshSessionAction(
                $responder,
                $this->deferService($container, AccountAttemptBudget::class),
                $this->deferService($container, SessionLifecycle::class)
            ),
            LogoutAction::class               => fn (
                AccountSessionResponder $responder,
                ContainerInterface $container
            ): LogoutAction => new LogoutAction(
                $responder,
                $this->deferService($container, AccountAttemptBudget::class),
                $this->deferService($container, SessionLifecycle::class)
            ),
            AccountPasswordPolicy::class      => fn (): AccountPasswordPolicy => new AccountPasswordPolicy(
                $this->readFile('resources/passwords/common.sha256'),
                '03e2cbdce73b1aac0d667fd2ba18899141c3456b1f7c82be333f39d3e939cc04'
            ),
            AccountAttemptBudget::class       => fn (): AccountAttemptBudget => new AccountAttemptBudget(
                $this->connection(...),
                new UtcClock(),
                (string) $this->context->parameters['app.account_csrf_key']
            ),
            Connection::class                 => $this->connection(...),
            AccountSql::class                 => static fn (Connection $db): AccountSql => new AccountSql($db),
            PolicyTransaction::class          => static fn (Connection $db, AccountSql $sql): PolicyTransaction =>
                new PolicyTransaction(new YiiTransactionalUnitOfWork($db), $sql),
            AuthenticationTokenPolicy::class  => static fn (): AuthenticationTokenPolicy =>
                new AuthenticationTokenPolicy(
                    new DateInterval('PT15M'),
                    new DateInterval('P1D'),
                    new DateInterval('P2D'),
                    new DateInterval('P30D'),
                    new DateInterval('P1Y'),
                    new DateInterval('PT5S')
                ),
            TokenIssuer::class                => fn (AuthenticationTokenPolicy $policy): TokenIssuer =>
                new TokenIssuer(new JwtEncoder($this->accountJwtKey()), $policy),
            RefreshCredentialGenerator::class => RandomRefreshCredentials::class,
            EventDispatcher::class            => ServiceAwareEventDispatcher::class,
            UserAuthentication::class         => static fn (
                AccountSql $sql,
                PolicyTransaction $transaction,
                AccountAttemptBudget $budget,
                RefreshCredentialGenerator $credentials,
                PasswordHasher $hasher,
                PasswordValidator $validator,
                TokenIssuer $issuer,
                EventDispatcher $events
            ): UserAuthentication => new UserAuthentication(
                new SqlUserRepository($sql),
                new SqlActivationGrantRepository($sql),
                $transaction,
                new UtcClock(),
                $budget,
                $credentials,
                $hasher,
                $validator,
                $issuer,
                // Public dummy to match the Argon2id verification cost for a refused login.
                PasswordHash::fromString(self::DUMMY_PASSWORD_HASH),
                $events,
                new SqlAuditEvidenceRepository($sql)
            ),
            SessionLifecycle::class           => static function (
                AccountSql $sql,
                PolicyTransaction $transaction,
                RefreshCredentialGenerator $credentials,
                TokenIssuer $issuer,
                AuthenticationTokenPolicy $policy,
                EventDispatcher $events
            ): SessionLifecycle {
                $sessions = new SqlRefreshSessionRepository($sql);

                return new SessionLifecycle(
                    new SqlUserRepository($sql),
                    $sessions,
                    new SessionRevocationService($sessions),
                    $transaction,
                    new UtcClock(),
                    $credentials,
                    $issuer,
                    $policy,
                    $events,
                    new SqlAuditEvidenceRepository($sql)
                );
            }
        ];
    }

    /**
     * Configures reset persistence, package lifecycles and request-local authority on one account writer
     *
     * @return array<string, mixed>
     */
    private function passwordDefinitions(): array
    {
        return [
            Clock::class                        => UtcClock::class,
            AccountSessionResponder::class      => AccountSessionResponder::class,
            SqlRefreshSessionRepository::class  => SqlRefreshSessionRepository::class,
            RequestPasswordResetAction::class   => RequestPasswordResetAction::class,
            CompletePasswordResetAction::class  => $this->completePasswordResetAction(...),
            PasswordChangeAdmission::class      => $this->passwordChangeAdmission(...),
            ChangePasswordAction::class         => fn (
                AccountSessionResponder $responder,
                ContainerInterface $container
            ): ChangePasswordAction => new ChangePasswordAction(
                $responder,
                $this->deferService($container, AccountPasswordPolicy::class),
                $this->deferService($container, PasswordManagement::class)
            ),
            PasswordResetGrantRepository::class => SqlPasswordResetGrantRepository::class,
            PasswordManagement::class           => static fn (
                AccountSql $sql,
                PolicyTransaction $transaction,
                PasswordHasher $hasher,
                PasswordValidator $validator,
                EventDispatcher $eventDispatcher,
                PasswordResetGrantRepository $passwordResetGrantRepository
            ): PasswordManagement => new PasswordManagement(
                new SqlUserRepository($sql),
                $passwordResetGrantRepository,
                new SessionRevocationService(new SqlRefreshSessionRepository($sql)),
                $transaction,
                new UtcClock(),
                $hasher,
                $validator,
                PasswordHash::fromString(self::DUMMY_PASSWORD_HASH),
                $eventDispatcher,
                new SqlAuditEvidenceRepository($sql)
            ),
            LocalInvitationCredentials::class   => fn (): LocalInvitationCredentials =>
                new LocalInvitationCredentials(fn (): string|false => $this->readFile('var/password-reset.key')),
            RequestPasswordResetHandler::class  => $this->resetRequestHandler(...)
        ];
    }

    /**
     * Configures reset dependencies without loading storage or policy before admission
     */
    private function completePasswordResetAction(
        AccountSessionResponder $response,
        AccountAttemptBudget $budget,
        ContainerInterface $container
    ): CompletePasswordResetAction {
        return new CompletePasswordResetAction(
            $response,
            $budget,
            $this->deferService($container, AccountPasswordPolicy::class),
            $this->deferService($container, PasswordManagement::class),
            $this->deferService($container, SqlRefreshSessionRepository::class)
        );
    }

    /**
     * Configures password change and principal lookup on the same writer as the lifecycle
     */
    private function passwordChangeAdmission(
        AccountTransport $transport,
        AccountMutationInput $input,
        AccountAttemptBudget $budget,
        Clock $clock,
        ContainerInterface $container,
        AuthoritativePrincipalResolver $principalResolver
    ): PasswordChangeAdmission {
        return new PasswordChangeAdmission(
            $transport,
            $input,
            $budget,
            $clock,
            $this->accountTokenDecoder(),
            $this->deferService($container, AccountSql::class),
            $principalResolver
        );
    }

    /**
     * Resolves live account authority without opening the writer before bearer admission
     */
    private function principalResolver(Clock $clock, ContainerInterface $container): AuthoritativePrincipalResolver
    {
        $writer = $this->deferService($container, AccountSql::class);
        $permissions = new SqlPermissionRepository($writer);

        return new AuthoritativePrincipalResolver(
            new SqlUserRepository($writer),
            new SqlRefreshSessionRepository($writer),
            new SqlRoleRepository($writer, $permissions),
            $permissions,
            $clock
        );
    }

    /**
     * Composes ordinary issuance on the same writer and delivery key used for account setup
     */
    private function invitePendingUserHandler(
        SqlUserRepository $users,
        SqlActivationGrantRepository $grants,
        PolicyTransaction $transaction,
        Clock $clock,
        EventDispatcher $events,
        SqlAuditEvidenceRepository $audit,
        SqlRoleRepository $roles
    ): InvitePendingUserHandler {
        $policy = (string) $this->readFile('config/account-policy.json');
        $definition = json_decode($policy, true, flags: JSON_THROW_ON_ERROR);
        $credentials = new LocalInvitationCredentials(fn (): string|false => $this->readFile('var/invitation.key'));
        $credentials->requireKey();

        return new InvitePendingUserHandler(
            $users,
            $grants,
            $transaction,
            $credentials,
            $credentials,
            $clock,
            $events,
            $audit,
            ManagedPolicy::fromArray((array) $definition),
            $roles
        );
    }

    /**
     * Resolves the reset encryption prerequisite only when the admitted command is dispatched
     */
    private function resetRequestHandler(
        AccountSql $sql,
        PolicyTransaction $transaction,
        LocalInvitationCredentials $cipher,
        EventDispatcher $eventDispatcher,
        PasswordResetGrantRepository $passwordResetGrantRepository
    ): RequestPasswordResetHandler {
        $cipher->requireKey();

        return new RequestPasswordResetHandler(
            new SqlUserRepository($sql),
            $passwordResetGrantRepository,
            $transaction,
            new RandomPasswordResetCredentials(),
            $cipher,
            new UtcClock(),
            $eventDispatcher,
            new SqlAuditEvidenceRepository($sql)
        );
    }

    /**
     * Creates a JWT decoder that initializes only after the bearer format is checked
     */
    private function accountTokenDecoder(): JwtDecoder
    {
        return $this->defer(JwtDecoder::class, fn (): JwtDecoder => new JwtDecoder($this->accountJwtKey()));
    }

    /**
     * Creates a lazy service so fallible setup runs at the original admission point
     *
     * @template T of object
     *
     * @phpstan-param class-string<T> $class
     * @phpstan-param Closure(): T $initialize
     * @phpstan-return T
     */
    private function defer(string $class, Closure $initialize): object
    {
        return new ReflectionClass($class)->newLazyProxy($initialize);
    }

    /**
     * Creates a writer-bound service proxy for use after admission
     *
     * @template T of object
     * @phpstan-param class-string<T> $class
     * @phpstan-return T
     */
    private function deferService(ContainerInterface $container, string $class): object
    {
        return $this->defer($class, static fn () => $container->get($class));
    }

    /**
     * Creates one connection; callers can intentionally obtain an independent budget connection
     */
    private function connection(): Connection
    {
        return AccountSql::connect($this->readFile('var/postgresql.password'));
    }

    /**
     * Reads an owned account input without relying on working-directory state
     */
    private function readFile(string $relative): string|false
    {
        if ($this->readAccountFile !== null) {
            return ($this->readAccountFile)($relative);
        }
        $path = $this->context->root.'/'.$relative;

        return is_file($path) && is_readable($path) ? file_get_contents($path) : false;
    }

    /**
     * Resolves the installation-specific signing key without using another credential's key
     */
    private function accountJwtKey(): string
    {
        $parameters = $this->context->parameters;
        $key = $parameters['app.account_jwt_key'];
        if (
            !is_string($key) || preg_match('/\A[a-f0-9]{64}\z/', $key) !== 1
            || $key === $parameters['app.account_csrf_key']
            || $key === strtolower((string) $parameters['app.jwt_secret_hex'])
            || $key === strtolower((string) $parameters['app.hmac_private_hex'])
        ) {
            throw new LogicException('Account access requires its own private signing key.');
        }

        return $key;
    }
}
