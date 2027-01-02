<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http;

use App\Adapter\Container\HttpApplicationProvider;
use App\Adapter\Container\ProviderContext;
use App\Adapter\Container\RoutingProvider;
use App\Adapter\Http\Action\Api\InvitePendingUserAction;
use App\Adapter\Http\Middleware\Account\AccountMutationInput;
use App\Adapter\Http\Responder\Api\InvitationResponder;
use App\Adapter\Persistence\Account\AccountSql;
use DateInterval;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthoritativePrincipalResolver;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Application\AccessControl\User\Authentication\TokenIssuer;
use Fight\AccessControl\Application\AccessControl\User\CommandHandler\InvitePendingUserHandler;
use Fight\AccessControl\Application\AccessControl\User\Security\AuthenticationTokenPolicy;
use Fight\AccessControl\Domain\AccessControl\Permission\Permission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionRepository;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionTier;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use Fight\AccessControl\Domain\AccessControl\User\Command\InvitePendingUser;
use Fight\AccessControl\Domain\AccessControl\User\PasswordHash;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Adapter\Auth\Security\JwtEncoder;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Templating\TemplateEngine;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;
use Yiisoft\Db\Pgsql\Connection;
use Yiisoft\Di\Container;
use Yiisoft\Di\ContainerConfig;
use Yiisoft\Yii\Http\Application;

/**
 * Class InvitePendingUserActionTest
 */
#[CoversClass(InvitePendingUserAction::class)]
#[CoversClass(InvitationResponder::class)]
#[CoversClass(AccountMutationInput::class)]
#[CoversClass(HttpApplicationProvider::class)]
final class InvitePendingUserActionTest extends TestCase
{
    private const string ORIGIN = 'https://yii.example.test';
    private const string KEY = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
    private const string ACTOR = 'b8cb8d9a-bb1a-42f8-9be1-5d661f8bc1c2';
    private const string INPUT = '{"email":"invitee@example.test"}';

    /**
     * Verifies one dispatch and retains its original identity on confirmation or uncertainty
     */
    #[DataProvider('outcomes')]
    public function testDispatchOutcome(?Throwable $failure, int $status): void
    {
        $userId = null;
        $bus = $this->createMock(CommandBus::class);
        $bus->expects(self::once())->method('execute')->willReturnCallback(
            static function (InvitePendingUser $command) use ($failure, &$userId): void {
                self::assertSame(self::ACTOR, $command->getActorId()->toString());
                self::assertSame('invitee@example.test', $command->getEmail()->toString());
                $userId = $command->getUserId()->toString();
                self::assertNotSame(self::ACTOR, $userId);
                if ($failure !== null) {
                    throw $failure;
                }
            }
        );

        $response = $this->send($bus, 'allowed', self::INPUT);
        self::assertSame($status, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $expected = match ($status) {
            200 => ['status' => 'success', 'data' => ['user_id' => $userId]],
            409 => ['status' => 'fail', 'data' => ['message' => 'State conflict.']],
            default => [
                'status'  => 'error',
                'message' => 'The invitation may have been recorded. Do not resubmit automatically.',
                'data'    => ['user_id' => $userId]
            ]
        };
        self::assertSame($expected, json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{?Throwable, int}> */
    public static function outcomes(): iterable
    {
        yield 'recorded' => [null, 200];
        yield 'known conflict' => [new StateConflict('private state'), 409];
        yield 'unknown dispatch outcome' => [new RuntimeException('private diagnostics'), 500];
    }

    /**
     * Refuses inadmissible principals and invalid forms without dispatch
     */
    #[DataProvider('refusals')]
    public function testRefusal(string $authority, string $input, int $status): void
    {
        $bus = $this->createMock(CommandBus::class);
        $bus->expects(self::never())->method('execute');
        $response = $this->send($bus, $authority, $input);
        self::assertSame($status, $response->getStatusCode());
        if ($status === 401) {
            self::assertSame('Bearer', $response->getHeaderLine('WWW-Authenticate'));
        }
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function refusals(): iterable
    {
        yield 'missing bearer' => ['anonymous', self::INPUT, 401];
        yield 'no current session' => ['inactive', self::INPUT, 401];
        yield 'no invite permission' => ['denied', self::INPUT, 403];
        yield 'invalid email' => ['allowed', '{"email":"not-an-email"}', 400];
        foreach (['actor_id', 'user_id', 'role', 'permission'] as $field) {
            yield $field => ['allowed', '{"email":"invitee@example.test","'.$field.'":"extra"}', 400];
        }
    }

    /**
     * Composes the published handler with an installation's policy, writer and invitation key
     */
    public function testConfiguredInvitationHandlerUsesTheAccountWriter(): void
    {
        $root = sys_get_temp_dir().'/yii-invitation-'.bin2hex(random_bytes(8));
        mkdir($root.'/var', 0700, true);
        mkdir($root.'/config');
        $policy = $root.'/config/account-policy.json';
        $key = $root.'/var/invitation.key';
        try {
            copy(dirname(__DIR__, 4).'/config/account-policy.json', $policy);
            file_put_contents($key, self::KEY);
            $provider = new HttpApplicationProvider(new ProviderContext($root, []));
            $container = new Container(ContainerConfig::create()->withDefinitions([
                ...$provider->getDefinitions(),
                Connection::class => AccountSql::connect(self::KEY)
            ]));
            self::assertInstanceOf(InvitePendingUserHandler::class, $container->get(InvitePendingUserHandler::class));
        } finally {
            unlink($key);
            unlink($policy);
            rmdir($root.'/var');
            rmdir($root.'/config');
            rmdir($root);
        }
    }

    /**
     * Sends a normal request through the matched Yii route with isolated authority and dispatch
     */
    private function send(CommandBus $commands, string $authority, string $body): ResponseInterface
    {
        $now = new DateTimeImmutable();
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn($now);
        $user = User::invite(UserId::fromString(self::ACTOR), EmailAddress::fromString('actor@example.test'), $now);
        $hash = PasswordHash::fromString(password_hash('fixture', PASSWORD_BCRYPT, ['cost' => 4]));
        $user->activate($hash, $now);
        $issuer = new TokenIssuer(
            new JwtEncoder(self::KEY),
            AuthenticationTokenPolicy::starterDefaults(new DateInterval('PT5S'))
        );
        $credential = RefreshCredential::fromString(self::KEY);
        $session = $issuer->startSession($user, $credential, $now, false);
        $permission = Permission::defineManaged(
            PermissionId::generate(),
            PermissionName::fromString('INVITE_USERS'),
            PermissionTier::ADMIN_SAFE,
            $now
        );
        $role = Role::define(RoleId::generate(), RoleName::fromString('ROLE_INVITER'), [$permission->getId()], $now);
        $users = $this->createStub(UserRepository::class);
        $users->method('getById')->willReturn($user);
        $sessions = $this->createStub(RefreshSessionRepository::class);
        $sessions->method('getById')->willReturn($authority === 'inactive' ? null : $session);
        $roles = $this->createStub(RoleRepository::class);
        $permissions = $this->createStub(PermissionRepository::class);
        if ($authority === 'allowed') {
            $user->assignRole($role->getId(), $now);
            $roles->method('getByIds')->willReturn([$role]);
            $permissions->method('getByIds')->willReturn([$permission]);
        }
        $context = new ProviderContext(dirname(__DIR__, 4), [
            'app.route_action'     => null,
            'app.browser_origin'   => self::ORIGIN,
            'app.account_csrf_key' => false,
            'app.account_jwt_key'  => self::KEY,
            'app.jwt_secret_hex'   => false,
            'app.hmac_private_hex' => false
        ]);
        $provider = new HttpApplicationProvider($context);
        $routes = new RoutingProvider($context);
        $container = new Container(ContainerConfig::create()->withDefinitions([
            ...$provider->getDefinitions(),
            ...$routes->getDefinitions(),
            AuthoritativePrincipalResolver::class => new AuthoritativePrincipalResolver(
                $users,
                $sessions,
                $roles,
                $permissions,
                $clock
            ),
            CommandBus::class                     => $commands,
            Clock::class                          => $clock,
            TemplateEngine::class                 => $this->createStub(TemplateEngine::class)
        ]));
        $headers = ['Origin' => self::ORIGIN, 'Content-Type' => 'application/json'];
        if ($authority !== 'anonymous') {
            $token = $issuer->issue($user, $session, $credential, $now)->getAccessToken();
            $headers['Authorization'] = 'Bearer '.$token->toString();
        }

        return $container->get(Application::class)->handle(new ServerRequest(
            'POST',
            self::ORIGIN.'/invitations',
            $headers,
            $body
        ));
    }
}
