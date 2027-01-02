<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Container;

use App\Adapter\Account\RandomRefreshCredentials;
use App\Adapter\Bootstrap\ConfiguredApplicationFactory;
use App\Adapter\Container\HttpApplicationProvider;
use App\Adapter\Container\ProviderContext;
use App\Adapter\Http\Account\AccountPasswordPolicy;
use App\Adapter\Http\Account\BearerAccountContext;
use App\Adapter\Http\Action\Api\AccountIdentityAction;
use App\Adapter\Http\Action\Api\Password\ChangePasswordAction;
use App\Adapter\Http\Action\Web\ConsoleDocumentAction;
use App\Adapter\Http\Middleware\ApiBoundary;
use App\Adapter\Http\Responder\Api\AccountReadResponder;
use App\Adapter\Http\Responder\Web\AccountShellResponder;
use App\Adapter\Persistence\Account\AccountSql;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\RefreshCredentialGenerator;
use Fight\AccessControl\Application\AccessControl\RefreshSession\SessionLifecycle;
use Fight\AccessControl\Application\AccessControl\User\Authentication\UserAuthentication;
use Fight\AccessControl\Application\AccessControl\User\CommandHandler\InvitePendingUserHandler;
use Fight\AccessControl\Application\AccessControl\User\PasswordManagement;
use Fight\AccessControl\Application\AccessControl\User\Security\AuthenticationTokenPolicy;
use Fight\AccessControl\Domain\AccessControl\User\Command\InvitePendingUser;
use Fight\Common\Adapter\Auth\Security\JwtEncoder;
use Fight\Common\Adapter\Auth\Security\PhpPasswordHasher;
use Fight\Common\Adapter\Auth\Security\PhpPasswordValidator;
use Fight\Common\Adapter\Http\Psr17\JSendResponseFactory;
use Fight\Common\Adapter\Messaging\Command\Sync\Routing\CommandRouter;
use Fight\Common\Adapter\Middleware\Psr15\SafeJSendErrorMiddleware;
use Fight\Common\Application\Auth\Security\PasswordHasher;
use Fight\Common\Application\Auth\Security\PasswordValidator;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Yiisoft\Db\Pgsql\Connection;
use Yiisoft\Di\Container;
use Yiisoft\Di\ContainerConfig;
use Yiisoft\Yii\Http\Application;

/**
 * Class HttpApplicationProviderTest
 */
#[CoversClass(HttpApplicationProvider::class)]
#[CoversClass(ApiBoundary::class)]
#[CoversClass(AccountIdentityAction::class)]
#[CoversClass(ChangePasswordAction::class)]
#[CoversClass(BearerAccountContext::class)]
#[CoversClass(AccountShellResponder::class)]
#[CoversClass(ConsoleDocumentAction::class)]
#[CoversClass(RandomRefreshCredentials::class)]
final class HttpApplicationProviderTest extends TestCase
{
    /**
     * Refuses anonymous identity requests before loading signing or storage configuration
     */
    public function testMeRejectsAnonymousBeforeLoadingAccountConfiguration(): void
    {
        $origin = 'https://yii.example.test';
        $application = new ConfiguredApplicationFactory(dirname(__DIR__, 4))->createApplication([
            'app.browser_origin'  => $origin,
            'app.account_jwt_key' => false
        ]);
        $response = $application->handle(new ServerRequest('GET', $origin.'/api/v1/me'));
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('Bearer', $response->getHeaderLine('WWW-Authenticate'));
        self::assertStringNotContainsString('signing key', (string) $response->getBody());
    }

    /**
     * The outer error boundary reports only a fixed diagnostic and returns a redacted response
     */
    public function testReportIsRedactedBeforeReachingTheLogger(): void
    {
        $root = dirname(__DIR__, 4);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with('HTTP request failed.', []);
        $context = new ProviderContext($root, require $root.'/config/project-runtime.php');
        $provider = new HttpApplicationProvider($context);
        $container = new Container(ContainerConfig::create()->withDefinitions([
            ...$provider->getDefinitions(), LoggerInterface::class => $logger
        ]));
        $errorBoundary = $container->get(SafeJSendErrorMiddleware::class);
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException(new ResourceNotFound('private fixture name'));

        $response = $errorBoundary->process(new ServerRequest('GET', 'https://yii.example.test/fixture'), $handler);

        self::assertSame(404, $response->getStatusCode());
        self::assertStringNotContainsString('private fixture name', (string) $response->getBody());
    }

    /**
     * Rejects password change without bearer before loading unavailable account configuration
     */
    public function testPasswordChangeRejectsAnonymousBeforeLoadingAccountConfiguration(): void
    {
        $origin = 'https://yii.example.test';
        $application = new ConfiguredApplicationFactory(dirname(__DIR__, 4))->createApplication([
            'app.browser_origin'  => $origin,
            'app.account_jwt_key' => false
        ]);
        $response = $application->handle(new ServerRequest('POST', $origin.'/api/v1/auth/password/change', [], '{'));
        self::assertSame(401, $response->getStatusCode());
        self::assertSame([], $response->getHeader('Set-Cookie'));
    }

    /**
     * Refuses a misconfigured route that bypasses live principal admission
     */
    public function testPasswordChangeCannotRunWithoutItsAdmissionHook(): void
    {
        $action = new ConfiguredApplicationFactory(dirname(__DIR__, 4))->createContainer()
            ->get(ChangePasswordAction::class);

        $this->expectException(\Fight\Common\Application\Error\Exception\AuthenticationRequired::class);
        $action->handle(new ServerRequest('POST', 'https://yii.example.test/api/v1/auth/password/change'));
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
        $action = $definition(new AccountReadResponder(new JSendResponseFactory($factory, $factory)));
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
     * Resolves the released lifecycle services and explicit Yii lifetime policy without opening the database
     */
    public function testInstallsTheOwnedAccountMutationBindings(): void
    {
        $root = dirname(__DIR__, 4);
        $provider = new HttpApplicationProvider(new ProviderContext($root, [
            ...require $root.'/config/project-runtime.php',
            'app.account_jwt_key'  => str_repeat('66', 32),
            'app.account_csrf_key' => str_repeat('ab', 32)
        ]));
        $container = new Container(ContainerConfig::create()->withDefinitions([
            ...$provider->getDefinitions(),
            Connection::class        => AccountSql::connect(str_repeat('43', 32)),
            PasswordHasher::class    => new PhpPasswordHasher(PASSWORD_ARGON2ID),
            PasswordValidator::class => new PhpPasswordValidator(PASSWORD_ARGON2ID)
        ]));
        self::assertInstanceOf(UserAuthentication::class, $container->get(UserAuthentication::class));
        self::assertInstanceOf(SessionLifecycle::class, $container->get(SessionLifecycle::class));
        self::assertInstanceOf(PasswordManagement::class, $container->get(PasswordManagement::class));
        self::assertInstanceOf(AccountPasswordPolicy::class, $container->get(AccountPasswordPolicy::class));

        $policy = $container->get(AuthenticationTokenPolicy::class);
        $now = new DateTimeImmutable('2026-01-31T10:01:00+00:00');
        self::assertEquals($now->modify('+15 minutes'), $policy->accessExpiresAt($now));
        self::assertEquals($now->modify('+1 day'), $policy->refreshIdleExpiresAt($now, false));
        self::assertEquals($now->modify('+2 days'), $policy->refreshAbsoluteExpiresAt($now, false));
        self::assertEquals($now->modify('+30 days'), $policy->refreshIdleExpiresAt($now, true));
        self::assertEquals($now->modify('+1 year'), $policy->refreshAbsoluteExpiresAt($now, true));
        self::assertSame(5, $policy->refreshConflictWindow()->s);

        $generator = $container->get(RefreshCredentialGenerator::class);
        $credential = $generator->generate();
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $credential->toString());
        self::assertNotSame($credential->toString(), $generator->generate()->toString());
    }

    /**
     * Resolves ordinary issuance through the registered router and loads only its installation inputs
     */
    public function testOrdinaryInvitationBindingLoadsPolicyAndDeliveryKeyOnResolution(): void
    {
        $reads = [];
        $provider = new HttpApplicationProvider(
            new ProviderContext('/unused', []),
            static function (string $path) use (&$reads): string|false {
                $reads[] = $path;

                return match ($path) {
                    'config/account-policy.json' => <<<'JSON'
                    {"permissions":[],"roles":[{"id":"26ec60d8-150b-4dbf-a403-16bdab6488b4",
                    "name":"ROLE_USER","permission_ids":[]}],"referenced_permission_ids":[]}
                    JSON,
                    'var/invitation.key' => str_repeat('12', 32),
                    default => false
                };
            }
        );
        $container = new Container(ContainerConfig::create()->withDefinitions([
            ...$provider->getDefinitions(),
            Connection::class => AccountSql::connect(str_repeat('43', 32))
        ]));
        $router = $container->get(CommandRouter::class);
        self::assertSame([], $reads);

        $handler = $router->getHandler(InvitePendingUser::class);

        self::assertSame($container->get(InvitePendingUserHandler::class), $handler);
        self::assertSame(['config/account-policy.json', 'var/invitation.key'], $reads);
    }

    /**
     * Tests that the configured application serves the shell on a document miss
     */
    public function testItServesTheShellOnDocumentMisses(): void
    {
        $root = dirname(__DIR__, 4);
        $provider = new HttpApplicationProvider(new ProviderContext(
            $root,
            require $root.'/config/project-runtime.php'
        ));
        self::assertNotEmpty($provider->getDefinitions());
        self::assertSame([], $provider->getExtensions());

        $container = new ConfiguredApplicationFactory($root)->createContainer(
            ['app.templates_path' => 'tests/Fixture/Http/configured-templates'],
            ['routing-policy', 'view-policy', 'http-application', 'fight-common-routing', 'fight-common-view']
        );
        $application = $container->get(Application::class);
        $home = $application->handle(new ServerRequest('GET', '/', ['Accept' => 'text/html']));
        self::assertSame(200, $home->getStatusCode());
        self::assertSame('no-store', $home->getHeaderLine('Cache-Control'));
        self::assertSame(200, $container->get(ConsoleDocumentAction::class)
            ->handle(new ServerRequest('GET', '/missing'))->getStatusCode());

        $console = new ConfiguredApplicationFactory($root)->createApplication()
            ->handle(new ServerRequest('GET', '/login', ['Accept' => 'text/html']));
        self::assertSame(200, $console->getStatusCode());
        self::assertStringContainsString('id="account-app"', (string) $console->getBody());
    }

    /**
     * Former document routes and unknown paths negotiate identically after a route miss
     */
    public function testFormerDocumentRouteAndUnknownPathNegotiateIdentically(): void
    {
        $factory = new ConfiguredApplicationFactory(dirname(__DIR__, 4));
        $headers = ['Accept' => 'Text/HTML;q=0.5, application/json'];
        $origin = 'https://yii.example.test';

        $deepLink = $factory->createApplication()->handle(new ServerRequest('GET', $origin.'/account', $headers));
        $missed = $factory->createApplication()->handle(new ServerRequest('GET', $origin.'/notapage', $headers));
        self::assertSame(404, $missed->getStatusCode());
        self::assertSame('application/json', $missed->getHeaderLine('Content-Type'));
        self::assertSame($missed->getStatusCode(), $deepLink->getStatusCode());
        self::assertSame($missed->getHeaders(), $deepLink->getHeaders());
        self::assertSame((string) $missed->getBody(), (string) $deepLink->getBody());

        $head = $factory->createApplication()->handle(new ServerRequest('HEAD', $origin.'/account', $headers));
        self::assertSame(404, $head->getStatusCode());
        self::assertSame('application/json', $head->getHeaderLine('Content-Type'));
        self::assertSame('', (string) $head->getBody());
        $wrongMethod = $factory->createApplication()->handle(new ServerRequest('POST', $origin.'/account', $headers));
        self::assertSame(404, $wrongMethod->getStatusCode());
        self::assertFalse($wrongMethod->hasHeader('Allow'));
    }
}
