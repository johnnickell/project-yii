<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Container;

use App\Adapter\Bootstrap\ConfiguredApplicationFactory;
use App\Adapter\Container\HttpApplicationProvider;
use App\Adapter\Container\ProviderContext;
use App\Adapter\Http\Account\AccountApiBoundary;
use App\Adapter\Http\Account\AccountIdentityAction;
use App\Adapter\Http\Account\AccountShell;
use App\Adapter\Http\Account\AccountTransport;
use App\Adapter\Http\Account\BearerAccountContext;
use DateTimeImmutable;
use Fight\Common\Adapter\Auth\Security\JwtEncoder;
use Fight\Common\Adapter\Http\Psr17\JSendResponseFactory;
use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Yiisoft\Yii\Http\Application;

/**
 * Class HttpApplicationProviderTest
 */
#[CoversClass(HttpApplicationProvider::class)]
#[CoversClass(AccountApiBoundary::class)]
#[CoversClass(AccountIdentityAction::class)]
#[CoversClass(BearerAccountContext::class)]
#[CoversClass(AccountShell::class)]
final class HttpApplicationProviderTest extends TestCase
{
    /**
     * Refuses anonymous identity requests before loading signing or storage configuration
     */
    public function testMeRejectsAnonymousBeforeLoadingAccountConfiguration(): void
    {
        $origin = 'https://yii.example.test';
        $application = new ConfiguredApplicationFactory(dirname(__DIR__, 4))->createApplication([
            'app.account_origin'  => $origin,
            'app.account_jwt_key' => false
        ]);
        $response = $application->handle(new ServerRequest('GET', $origin.'/api/v1/me'));
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('Bearer', $response->getHeaderLine('WWW-Authenticate'));
        self::assertStringNotContainsString('signing key', (string) $response->getBody());
    }

    /**
     * Defers signing and storage setup until a bearer is presented and fails closed if setup is absent
     */
    #[DataProvider('identityPrerequisites')]
    public function testIdentityPrerequisites(string|false $key, string $hint): void
    {
        $root = dirname(__DIR__, 4);
        $csrf = str_repeat('ab', 32);
        $origin = 'https://yii.example.test';
        $provider = new HttpApplicationProvider(new ProviderContext($root.'/tests/bootstrap.php', [
            ...require $root.'/config/project-runtime.php',
            'app.account_jwt_key'  => $key,
            'app.account_csrf_key' => $csrf
        ]));
        $definition = $provider->getDefinitions()[AccountIdentityAction::class];
        self::assertIsCallable($definition);
        $factory = new Psr17Factory();
        $action = $definition(new AccountTransport($origin, $csrf), new JSendResponseFactory($factory, $factory));
        self::assertInstanceOf(AccountIdentityAction::class, $action);
        $now = new DateTimeImmutable();
        $token = new JwtEncoder(str_repeat('66', 32))->encode([
            'sub'          => '648b279a-d4a5-4bd8-8d29-7ff4ea5a0928',
            'sid'          => '4bc61b29-bc1c-48d7-aa8c-187844f8361a',
            'type'         => 'access',
            'auth_version' => 1,
            'iat'          => $now->getTimestamp()
        ], $now->modify('+900 seconds'));
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($hint);
        $action->handle(new ServerRequest('GET', $origin.'/api/v1/me', ['Authorization' => 'Bearer '.$token]));
    }

    /** @return iterable<string, array{string|false, string}> */
    public static function identityPrerequisites(): iterable
    {
        yield 'no signing key' => [false, 'own private signing key'];
        yield 'reused CSRF key' => [str_repeat('ab', 32), 'own private signing key'];
        yield 'missing database setup' => [str_repeat('66', 32), 'Prepare var/postgresql.password'];
    }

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
