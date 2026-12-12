<?php

declare(strict_types=1);

namespace App\Adapter\Container;

use App\Adapter\Http\Account\AccountIdentityAction;
use App\Adapter\Http\Account\AccountMutationAction;
use App\Adapter\Http\Account\AccountShell;
use App\Adapter\Http\Account\PublicAccountAction;
use Fight\Common\Adapter\Middleware\Psr15\JsonRequestMiddleware;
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
        $collector->addRoute(Route::get('/api/v1/auth/csrf')->name('account_csrf')
            ->action([PublicAccountAction::class, 'csrf']));
        $collector->addRoute(Route::get('/api/v1/validations/{formName}')->name('account_form_schema')
            ->action([PublicAccountAction::class, 'form']));
        $collector->addRoute(Route::get('/api/v1/me')->name('account_me')
            ->action([AccountIdentityAction::class, 'handle']));
        foreach (['activate', 'login', 'refresh', 'logout'] as $operation) {
            $collector->addRoute(Route::post('/api/v1/auth/'.$operation)->name('account_'.$operation)
                ->action([AccountMutationAction::class, $operation]));
        }
        foreach (['login', 'activate', 'account'] as $page) {
            $path = '/'.$page;
            if ($path !== $this->context->parameters['app.route_path']) {
                $collector->addRoute(Route::methods(['GET', 'HEAD'], $path)->name('console_'.$page)
                    ->action([AccountShell::class, 'handle']));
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
