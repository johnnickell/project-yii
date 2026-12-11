<?php

declare(strict_types=1);

namespace App\Adapter\Container;

use App\Adapter\Http\Account\AccountApiBoundary;
use App\Adapter\Http\Account\AccountIdentityAction;
use App\Adapter\Http\Account\AccountShell;
use App\Adapter\Http\Account\AccountTransport;
use App\Adapter\Http\Account\PublicAccountAction;
use App\Adapter\Http\HomeHandler;
use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\UtcClock;
use Fight\Common\Adapter\Auth\Security\JwtDecoder;
use Fight\Common\Adapter\Http\Psr17\JSendResponseFactory;
use Fight\Common\Adapter\Middleware\Psr15\JSendErrorMiddleware;
use Fight\Common\Adapter\Middleware\Psr15\JsonRequestMiddleware;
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
use Yiisoft\View\WebView;
use Yiisoft\Yii\Http\Application;
use Yiisoft\Yii\Http\Handler\NotFoundHandler;

/**
 * Class HttpApplicationProvider
 */
final readonly class HttpApplicationProvider implements ServiceProviderInterface
{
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
            HomeHandler::class              => fn (
                WebView $view,
                ResponseFactoryInterface $responseFactory,
                StreamFactoryInterface $streamFactory
            ): HomeHandler => new HomeHandler(
                $view,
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
            AccountShell::class             => fn (
                WebView $view,
                ResponseFactoryInterface $responses,
                StreamFactoryInterface $streams
            ): AccountShell => new AccountShell(
                $view,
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
            PublicAccountAction::class      => static fn (
                AccountTransport $transport,
                JSendResponseFactory $responses
            ): PublicAccountAction => new PublicAccountAction($transport, $responses, new UtcClock()),
            AccountIdentityAction::class    => fn (
                AccountTransport $transport,
                JSendResponseFactory $responses
            ): AccountIdentityAction => new AccountIdentityAction(
                $transport,
                $responses,
                new UtcClock(),
                fn (): JwtDecoder => new JwtDecoder($this->accountJwtKey()),
                function (): Connection {
                    $path = $this->context->root.'/var/postgresql.password';

                    return AccountSql::connect(is_file($path) && is_readable($path) ? file_get_contents($path) : false);
                }
            ),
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
                    new NotFoundHandler($container->get(ResponseFactoryInterface::class))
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
