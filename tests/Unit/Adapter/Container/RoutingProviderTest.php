<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Container;

use App\Adapter\Bootstrap\ConfiguredApplicationFactory;
use App\Adapter\Container\ProviderContext;
use App\Adapter\Container\RoutingProvider;
use App\Adapter\Http\ApiOperation;
use Fight\Common\Application\Routing\UrlGenerator;
use Nyholm\Psr7\Uri;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Yiisoft\Router\CurrentRoute;
use Yiisoft\Router\RouteCollection;
use Yiisoft\Router\UrlGeneratorInterface;

/**
 * Class RoutingProviderTest
 */
#[CoversClass(RoutingProvider::class)]
#[CoversClass(ApiOperation::class)]
final class RoutingProviderTest extends TestCase
{
    /**
     * Tests configured named-route collection
     */
    public function testItCollectsTheConfiguredNamedRoute(): void
    {
        $root = dirname(__DIR__, 4);
        $provider = new RoutingProvider(new ProviderContext($root, require $root.'/config/project-runtime.php'));
        self::assertNotEmpty($provider->getDefinitions());
        self::assertSame([], $provider->getExtensions());

        $container = new ConfiguredApplicationFactory($root)->createContainer([
            'app.route_action' => static fn (): null => null,
            'app.route_path'   => '/configured',
            'app.route_name'   => 'configured'
        ], providerNames: ['routing-policy', 'fight-common-routing']);
        self::assertSame('/configured', $container->get(UrlGenerator::class)->generate('configured'));
    }

    /**
     * Confirms each default route targets a distinct, documented account operation
     */
    public function testDefaultRoutesHaveNoServerPageRoutes(): void
    {
        $routes = new ConfiguredApplicationFactory(dirname(__DIR__, 4))->createContainer(
            providerNames: ['routing-policy']
        )->get(RouteCollection::class)->getRoutes();
        $actions = [];
        foreach ($routes as $route) {
            $path = $route->getData('pattern');
            if ($path === '/invitations') {
                self::assertSame(['POST'], $route->getData('methods'));
            } else {
                self::assertStringStartsWith('/api/v1/', $path);
            }
            $middlewares = $route->getData('enabledMiddlewares');
            $action = array_last($middlewares);
            self::assertIsArray($action);
            self::assertSame('handle', $action[1]);
            $metadata = new ReflectionMethod($action[0], $action[1])->getAttributes(ApiOperation::class);
            self::assertCount(1, $metadata);
            self::assertContains(403, $metadata[0]->newInstance()->failures);
            $actions[] = $action[0];
        }

        self::assertSame(11, count(array_unique($actions)));
    }

    /**
     * Tests absolute URL generation with the request's actual origin
     */
    public function testItUsesTheCurrentRequestOriginForAbsoluteUrls(): void
    {
        $container = new ConfiguredApplicationFactory(dirname(__DIR__, 4))->createContainer(
            providerNames: ['routing-policy']
        );
        $container->get(CurrentRoute::class)->setUri(new Uri('https://local.example.com/'));

        self::assertSame('https://local.example.com/api/v1/me', $container->get(UrlGeneratorInterface::class)
            ->generateAbsolute('account_me'));
    }
}
