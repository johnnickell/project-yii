<?php

declare(strict_types=1);

namespace App\Adapter\Container;

use App\Adapter\Http\Action\Api\AccountIdentityAction;
use App\Adapter\Http\Action\Api\AccountMutationAction;
use App\Adapter\Http\Action\Api\Password\ChangePasswordAction;
use App\Adapter\Http\Action\Api\Password\PasswordRecoveryAction;
use App\Adapter\Http\Action\Api\PublicAccountAction;
use App\Adapter\Http\Action\Web\ConsoleDocumentAction;
use App\Adapter\Http\Middleware\Account\AccountApiBoundary;
use App\Adapter\Http\Middleware\Account\AccountMutationInput;
use Fight\Common\Adapter\Middleware\Psr15\JsonRequestMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\Di\ServiceProviderInterface;
use Yiisoft\Router\CurrentRoute;
use Yiisoft\Router\FastRoute\UrlGenerator as NativeUrlGenerator;
use Yiisoft\Router\Route;
use Yiisoft\Router\RouteCollection;
use Yiisoft\Router\RouteCollector;
use Yiisoft\Router\UrlGeneratorInterface;

/**
 * Class RoutingProvider
 */
final readonly class RoutingProvider implements ServiceProviderInterface
{
    /**
     * Constructs RoutingProvider
     */
    public function __construct(private ProviderContext $context)
    {
    }

    /**
     * Returns configured native route definitions
     *
     * @return array<string, mixed>
     */
    public function getDefinitions(): array
    {
        $collector = new RouteCollector();
        $collector->addRoute(
            Route::methods(
                $this->context->parameters['app.route_methods'],
                $this->context->parameters['app.route_path']
            )
                ->name($this->context->parameters['app.route_name'])
                ->middleware(JsonRequestMiddleware::class)
                ->action($this->context->parameters['app.route_action'])
        );
        $admit = [AccountApiBoundary::class, 'admit'];
        $collector->addRoute(Route::get('/api/v1/auth/csrf')->name('account_csrf')
            ->middleware($admit)->action([PublicAccountAction::class, 'csrf']));
        $collector->addRoute(Route::get('/api/v1/validations/{formName}')->name('account_form_schema')
            ->middleware($admit)->action([PublicAccountAction::class, 'form']));
        $collector->addRoute(Route::get('/api/v1/me')->name('account_me')
            ->middleware($admit)->action([AccountIdentityAction::class, 'handle']));
        foreach (['activate', 'login', 'refresh', 'logout'] as $operation) {
            $collector->addRoute(Route::post('/api/v1/auth/'.$operation)->name('account_'.$operation)
                ->middleware(
                    $admit,
                    static fn (
                        ServerRequestInterface $request,
                        RequestHandlerInterface $handler,
                        AccountMutationInput $input
                    ): ResponseInterface => $handler->handle($input->prepare($request, $operation))
                )->action([AccountMutationAction::class, $operation]));
        }
        $recovery = PasswordRecoveryAction::class;
        foreach (['password-reset' => 'request', 'password-reset/complete' => 'complete'] as $path => $operation) {
            $name = 'account_'.str_replace(['-', '/'], '_', $path);
            $collector->addRoute(Route::post('/api/v1/auth/'.$path)->name($name)
                ->middleware(
                    $admit,
                    static fn (
                        ServerRequestInterface $request,
                        RequestHandlerInterface $handler,
                        AccountMutationInput $input
                    ): ResponseInterface => $handler->handle($input->prepare($request, $operation, $recovery))
                )->action([$recovery, $operation]));
        }
        $collector->addRoute(Route::post('/api/v1/auth/password/change')->name('account_password_change')
            ->middleware($admit)->action([ChangePasswordAction::class, 'handle']));
        foreach (['login', 'activate', 'account'] as $page) {
            $path = '/'.$page;
            if ($path !== $this->context->parameters['app.route_path']) {
                $collector->addRoute(Route::methods(['GET', 'HEAD'], $path)->name('console_'.$page)
                    ->action([ConsoleDocumentAction::class, 'document']));
            }
        }
        $routes = new RouteCollection($collector);

        return [
            RouteCollection::class       => $routes,
            UrlGeneratorInterface::class => static fn (CurrentRoute $currentRoute): UrlGeneratorInterface =>
                new NativeUrlGenerator($routes, $currentRoute),
            CurrentRoute::class          => CurrentRoute::class
        ];
    }

    /**
     * Returns no routing extensions
     *
     * @return array<string, mixed>
     */
    public function getExtensions(): array
    {
        return [];
    }
}
