<?php

declare(strict_types=1);

namespace App\Adapter\Container;

use App\Adapter\Account\RandomPasswordResetCredentials;
use App\Adapter\Account\RandomRefreshCredentials;
use App\Adapter\Http\Account\AccountPasswordPolicy;
use App\Adapter\Http\Account\AccountTransport;
use App\Adapter\Http\Action\Api\AccountIdentityAction;
use App\Adapter\Http\Action\Api\AccountMutationAction;
use App\Adapter\Http\Action\Api\ChangePasswordAction;
use App\Adapter\Http\Action\Api\PasswordRecoveryAction;
use App\Adapter\Http\Action\Api\PublicAccountAction;
use App\Adapter\Http\Action\Web\ConsoleDocumentAction;
use App\Adapter\Http\Action\Web\HomeAction;
use App\Adapter\Http\Middleware\Account\AccountApiBoundary;
use App\Adapter\Http\Middleware\Account\AccountMutationInput;
use App\Adapter\Http\Responder\Api\AccountReadResponder;
use App\Adapter\Http\Responder\Api\AccountSessionResponder;
use App\Adapter\Http\Responder\Web\AccountShellResponder;
use App\Adapter\Http\Responder\Web\HomeResponder;
use App\Adapter\Persistence\Account\AccountAttemptBudget;
use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\LocalInvitationCredentials;
use App\Adapter\Persistence\Account\PolicyTransaction;
use App\Adapter\Persistence\Account\Repository\AccountRefreshSessions;
use App\Adapter\Persistence\Account\Repository\BootstrapInvitations;
use App\Adapter\Persistence\Account\Repository\PasswordResetGrants;
use App\Adapter\Persistence\Account\Repository\PendingAccountUsers;
use App\Adapter\Persistence\Account\Repository\PolicyAuditRepository;
use App\Adapter\Persistence\Account\UtcClock;
use DateInterval;
use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\CommandHandler\RequestPasswordResetHandler;
use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\RefreshCredentialGenerator;
use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\SessionRevocationService;
use Fight\AccessControl\Application\AccessControl\RefreshSession\SessionLifecycle;
use Fight\AccessControl\Application\AccessControl\User\Authentication\TokenIssuer;
use Fight\AccessControl\Application\AccessControl\User\Authentication\UserAuthentication;
use Fight\AccessControl\Application\AccessControl\User\PasswordManagement;
use Fight\AccessControl\Application\AccessControl\User\Security\AuthenticationTokenPolicy;
use Fight\AccessControl\Domain\AccessControl\User\PasswordHash;
use Fight\Common\Adapter\Auth\Security\JwtDecoder;
use Fight\Common\Adapter\Auth\Security\JwtEncoder;
use Fight\Common\Adapter\Http\Psr17\JSendResponseFactory;
use Fight\Common\Adapter\Messaging\Command\Sync\Routing\InMemoryCommandRouter;
use Fight\Common\Adapter\Messaging\Command\Sync\RoutingCommandBus;
use Fight\Common\Adapter\Messaging\Event\Sync\SimpleEventDispatcher;
use Fight\Common\Adapter\Middleware\Psr15\JSendErrorMiddleware;
use Fight\Common\Adapter\Middleware\Psr15\JsonRequestMiddleware;
use Fight\Common\Adapter\Persistence\Yii\YiiTransactionalUnitOfWork;
use Fight\Common\Application\Auth\Security\PasswordHasher;
use Fight\Common\Application\Auth\Security\PasswordValidator;
use Fight\Common\Application\Messaging\Event\EventDispatcher;
use Fight\Common\Application\Templating\TemplateEngine;
use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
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
     */
    public function __construct(private ProviderContext $context)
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
            HomeAction::class               => HomeAction::class,
            HomeResponder::class            => fn (
                TemplateEngine $templates,
                ResponseFactoryInterface $responseFactory,
                StreamFactoryInterface $streamFactory
            ): HomeResponder => new HomeResponder(
                $templates,
                $this->context->parameters['app.route_name'],
                $responseFactory,
                $streamFactory
            ),
            Psr17Factory::class             => Psr17Factory::class,
            ResponseFactoryInterface::class => fn (Psr17Factory $factory): ResponseFactoryInterface => $factory,
            StreamFactoryInterface::class   => fn (Psr17Factory $factory): StreamFactoryInterface => $factory,
            JSendResponseFactory::class     => JSendResponseFactory::class,
            JsonRequestMiddleware::class    => JsonRequestMiddleware::class,
            JSendErrorMiddleware::class     => JSendErrorMiddleware::class,
            ConsoleDocumentAction::class    => ConsoleDocumentAction::class,
            AccountShellResponder::class    => fn (
                TemplateEngine $templates,
                ResponseFactoryInterface $responses,
                StreamFactoryInterface $streams
            ): AccountShellResponder => new AccountShellResponder(
                $templates,
                $responses,
                $streams,
                function (): string|false {
                    $path = $this->context->root.'/public/dist/.vite/manifest.json';

                    return is_file($path) ? file_get_contents($path) : false;
                }
            ),
            AccountTransport::class         => fn (): AccountTransport => new AccountTransport(
                $this->context->parameters['app.account_origin'],
                $this->context->parameters['app.account_csrf_key']
            ),
            AccountReadResponder::class     => AccountReadResponder::class,
            PublicAccountAction::class      => static fn (
                AccountTransport $transport,
                AccountReadResponder $responder
            ): PublicAccountAction => new PublicAccountAction($transport, $responder, new UtcClock()),
            AccountIdentityAction::class    => fn (
                AccountTransport $transport,
                AccountReadResponder $responder
            ): AccountIdentityAction => new AccountIdentityAction(
                $transport,
                $responder,
                new UtcClock(),
                fn (): JwtDecoder => new JwtDecoder($this->accountJwtKey()),
                $this->connection(...)
            ),
            ...$this->accountMutationDefinitions(),
            ...$this->passwordDefinitions(),
            AccountApiBoundary::class       => static fn (ContainerInterface $container): AccountApiBoundary =>
                new AccountApiBoundary(
                    $container->get(AccountTransport::class),
                    $container->get(JSendResponseFactory::class),
                    $container->has(LoggerInterface::class) ? $container->get(LoggerInterface::class) : new NullLogger()
                ),
            UrlMatcherInterface::class      => fn (RouteCollection $routes): UrlMatcherInterface =>
                new NativeUrlMatcher($routes),
            CurrentRoute::class             => CurrentRoute::class,
            MiddlewareDispatcher::class     => fn (ContainerInterface $container): MiddlewareDispatcher =>
                new MiddlewareDispatcher(new MiddlewareFactory($container))->withMiddlewares([
                    JSendErrorMiddleware::class,
                    AccountApiBoundary::class,
                    Router::class
                ]),
            Application::class              => fn (ContainerInterface $container): Application =>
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
            AccountMutationAction::class      => static fn (
                JSendResponseFactory $responses,
                ContainerInterface $container
            ): AccountMutationAction => new AccountMutationAction(
                new AccountSessionResponder($responses),
                static fn (): AccountAttemptBudget => $container->get(AccountAttemptBudget::class),
                static fn (): AccountPasswordPolicy => $container->get(AccountPasswordPolicy::class),
                static fn (): UserAuthentication => $container->get(UserAuthentication::class),
                static fn (): SessionLifecycle => $container->get(SessionLifecycle::class)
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
            EventDispatcher::class            => SimpleEventDispatcher::class,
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
                new PendingAccountUsers($sql),
                new BootstrapInvitations($sql),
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
                new PolicyAuditRepository($sql)
            ),
            SessionLifecycle::class           => static function (
                AccountSql $sql,
                PolicyTransaction $transaction,
                RefreshCredentialGenerator $credentials,
                TokenIssuer $issuer,
                AuthenticationTokenPolicy $policy,
                EventDispatcher $events
            ): SessionLifecycle {
                $sessions = new AccountRefreshSessions($sql);

                return new SessionLifecycle(
                    new PendingAccountUsers($sql),
                    $sessions,
                    new SessionRevocationService($sessions),
                    $transaction,
                    new UtcClock(),
                    $credentials,
                    $issuer,
                    $policy,
                    $events,
                    new PolicyAuditRepository($sql)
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
            PasswordRecoveryAction::class     => static fn (
                JSendResponseFactory $responses,
                AccountAttemptBudget $budget,
                ContainerInterface $container
            ): PasswordRecoveryAction => new PasswordRecoveryAction(
                new AccountSessionResponder($responses),
                $budget,
                static fn (): RoutingCommandBus => $container->get(RoutingCommandBus::class),
                static fn (): AccountPasswordPolicy => $container->get(AccountPasswordPolicy::class),
                static fn (): PasswordManagement => $container->get(PasswordManagement::class),
                static fn (): AccountRefreshSessions => new AccountRefreshSessions($container->get(AccountSql::class))
            ),
            ChangePasswordAction::class       => fn (
                AccountTransport $transport,
                AccountMutationInput $input,
                JSendResponseFactory $responses,
                AccountAttemptBudget $budget,
                ContainerInterface $container
            ): ChangePasswordAction => new ChangePasswordAction(
                $transport,
                $input,
                new AccountSessionResponder($responses),
                $budget,
                new UtcClock(),
                fn (): JwtDecoder => new JwtDecoder($this->accountJwtKey()),
                static fn (): AccountSql => $container->get(AccountSql::class),
                static fn (): AccountPasswordPolicy => $container->get(AccountPasswordPolicy::class),
                static fn (): PasswordManagement => $container->get(PasswordManagement::class)
            ),
            PasswordManagement::class         => static fn (
                AccountSql $sql,
                PolicyTransaction $transaction,
                PasswordHasher $hasher,
                PasswordValidator $validator,
                EventDispatcher $events
            ): PasswordManagement => new PasswordManagement(
                new PendingAccountUsers($sql),
                new PasswordResetGrants($sql),
                new SessionRevocationService(new AccountRefreshSessions($sql)),
                $transaction,
                new UtcClock(),
                $hasher,
                $validator,
                PasswordHash::fromString(self::DUMMY_PASSWORD_HASH),
                $events,
                new PolicyAuditRepository($sql)
            ),
            LocalInvitationCredentials::class => fn (): LocalInvitationCredentials =>
                new LocalInvitationCredentials(fn (): string|false => $this->readFile('var/password-reset.key')),
            RoutingCommandBus::class          => $this->resetRequestBus(...)
        ];
    }

    /**
     * Registers only the released reset issuance handler in the HTTP command bus
     */
    private function resetRequestBus(
        AccountSql $sql,
        PolicyTransaction $transaction,
        LocalInvitationCredentials $cipher
    ): RoutingCommandBus {
        $cipher->requireKey();
        $router = new InMemoryCommandRouter();
        $router->registerHandler(RequestPasswordResetHandler::commandRegistration(), new RequestPasswordResetHandler(
            new PendingAccountUsers($sql),
            new PasswordResetGrants($sql),
            $transaction,
            new RandomPasswordResetCredentials(),
            $cipher,
            new UtcClock(),
            new SimpleEventDispatcher(),
            new PolicyAuditRepository($sql)
        ));

        return new RoutingCommandBus($router);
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
