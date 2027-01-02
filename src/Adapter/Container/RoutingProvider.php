<?php

declare(strict_types=1);

namespace App\Adapter\Container;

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
use App\Adapter\Http\Middleware\Account\AccountMutationInput;
use App\Adapter\Http\Middleware\Account\PasswordChangeAdmission;
use App\Adapter\Http\Middleware\ApiBoundary;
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
        $configuredAction = $this->context->parameters['app.route_action'];
        if ($configuredAction !== null) {
            $collector->addRoute(
                Route::methods(
                    $this->context->parameters['app.route_methods'],
                    $this->context->parameters['app.route_path']
                )
                    ->name($this->context->parameters['app.route_name'])
                    ->middleware(JsonRequestMiddleware::class)
                    ->action($configuredAction)
            );
        }
        $admit = [ApiBoundary::class, 'admit'];
        $collector->addRoute(Route::get('/api/v1/auth/csrf')->name('account_csrf')
            ->middleware($admit)->action([CsrfProofAction::class, 'handle']));
        $collector->addRoute(Route::get('/api/v1/validations/{formName}')->name('account_form_schema')
            ->middleware($admit)->action([FormSchemaAction::class, 'handle']));
        $collector->addRoute(Route::get('/api/v1/me')->name('account_me')
            ->middleware($admit)->action([AccountIdentityAction::class, 'handle']));
        foreach (
            [
            'activate'                => ActivateInvitationAction::class,
            'login'                   => LoginAction::class,
            'refresh'                 => RefreshSessionAction::class,
            'logout'                  => LogoutAction::class,
            'password-reset'          => RequestPasswordResetAction::class,
            'password-reset/complete' => CompletePasswordResetAction::class
            ] as $path => $action
        ) {
            $name = 'account_'.str_replace(['-', '/'], '_', $path);
            $collector->addRoute(Route::post('/api/v1/auth/'.$path)->name($name)
                ->middleware(
                    $admit,
                    static fn (
                        ServerRequestInterface $request,
                        RequestHandlerInterface $handler,
                        AccountMutationInput $input
                    ): ResponseInterface => $handler->handle($input->prepare($request, $action))
                )->action([$action, 'handle']));
        }
        $collector->addRoute(Route::post('/api/v1/auth/password/change')->name('account_password_change')
            ->middleware($admit, PasswordChangeAdmission::class)->action([ChangePasswordAction::class, 'handle']));
        $collector->addRoute(Route::post('/invitations')->name('account_invite_pending_user')
            ->middleware($admit)->action([InvitePendingUserAction::class, 'handle']));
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
