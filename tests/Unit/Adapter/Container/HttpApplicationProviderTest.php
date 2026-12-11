<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Container;

use App\Adapter\Bootstrap\ConfiguredApplicationFactory;
use App\Adapter\Container\HttpApplicationProvider;
use App\Adapter\Container\ProviderContext;
use App\Adapter\Http\Account\AccountApiBoundary;
use App\Adapter\Http\Account\AccountShell;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Yiisoft\Yii\Http\Application;

/**
 * Class HttpApplicationProviderTest
 */
#[CoversClass(HttpApplicationProvider::class)]
#[CoversClass(AccountApiBoundary::class)]
#[CoversClass(AccountShell::class)]
final class HttpApplicationProviderTest extends TestCase
{
    /**
     * Tests configured route dispatch and not-found responses
     */
    public function testItDispatchesTheConfiguredRouteAndReturnsNotFoundElsewhere(): void
    {
        $root = dirname(__DIR__, 4);
        $provider = new HttpApplicationProvider(new ProviderContext(
            $root,
            require $root.'/config/project-runtime.php'
        ));
        self::assertNotEmpty($provider->getDefinitions());
        self::assertSame([], $provider->getExtensions());

        $container = new ConfiguredApplicationFactory($root)->createContainer(providerNames: [
            'routing-policy', 'view-policy', 'http-application', 'fight-common-routing', 'fight-common-view'
        ]);
        $application = $container->get(Application::class);
        $home = $application->handle(new ServerRequest('GET', '/'));
        self::assertSame(200, $home->getStatusCode());
        self::assertFalse($home->hasHeader('Cache-Control'));
        self::assertSame(500, $application->handle(new ServerRequest('GET', '/missing'))->getStatusCode());

        $console = new ConfiguredApplicationFactory($root)->createApplication()
            ->handle(new ServerRequest('GET', '/login', ['Accept' => 'text/html']));
        self::assertSame(200, $console->getStatusCode());
        self::assertStringContainsString('id="account-app"', (string) $console->getBody());
    }
}
