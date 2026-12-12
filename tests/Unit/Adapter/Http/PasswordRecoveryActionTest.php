<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http;

use App\Adapter\Account\RandomPasswordResetCredentials;
use App\Adapter\Container\HttpApplicationProvider;
use App\Adapter\Container\ProviderContext;
use App\Adapter\Container\RoutingProvider;
use App\Adapter\Http\Account\AccountPasswordPolicy;
use App\Adapter\Http\Account\AccountTransport;
use App\Adapter\Http\Action\Api\Password\CompletePasswordResetAction;
use App\Adapter\Http\Action\Api\Password\RequestPasswordResetAction;
use App\Adapter\Http\Middleware\Account\CheckedAccountInput;
use App\Adapter\Http\Responder\Api\AccountSessionResponder;
use App\Adapter\Persistence\Account\AccountAttemptBudget;
use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\LocalInvitationCredentials;
use App\Adapter\Persistence\Account\PolicyTransaction;
use App\Adapter\Persistence\Account\Repository\SqlRefreshSessionRepository;
use App\Tests\Unit\Adapter\Persistence\AccountDatabaseTestCase;
use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\SessionRevocationService;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Application\AccessControl\User\PasswordManagement;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\Command\RequestPasswordReset;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetCredential;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrant;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrantRepository;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\AccessControl\Domain\AccessControl\User\PasswordHash;
use Fight\AccessControl\Domain\AccessControl\User\RecoveryAuthority;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Adapter\Http\Psr17\JSendResponseFactory;
use Fight\Common\Adapter\Messaging\Command\Sync\RoutingCommandBus;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Auth\Security\PasswordHasher;
use Fight\Common\Application\Auth\Security\PasswordValidator;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Command\SynchronousCommandBus;
use Fight\Common\Application\Messaging\Event\EventDispatcher;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Fight\Common\Application\Templating\TemplateEngine;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Yiisoft\Di\Container;
use Yiisoft\Di\ContainerConfig;
use Yiisoft\Yii\Http\Application;

/**
 * Class PasswordRecoveryActionTest
 */
#[CoversClass(CompletePasswordResetAction::class)]
#[CoversClass(RequestPasswordResetAction::class)]
#[CoversClass(CheckedAccountInput::class)]
#[CoversClass(RandomPasswordResetCredentials::class)]
#[CoversClass(HttpApplicationProvider::class)]
#[CoversClass(LocalInvitationCredentials::class)]
#[CoversClass(AccountSessionResponder::class)]
#[CoversClass(AccountAttemptBudget::class)]
final class PasswordRecoveryActionTest extends AccountDatabaseTestCase
{
    /**
     * Gives the same acknowledgement whether or not package issuance loses a race
     */
    #[DataProvider('conflicts')]
    public function testGenericAcknowledgement(bool $conflict): void
    {
        $email = EmailAddress::fromString('member@example.test');
        $commands = $this->createMock(CommandBus::class);
        $execution = $commands->expects(self::once())->method('execute')->with(new RequestPasswordReset($email));
        if ($conflict) {
            $execution->willThrowException(new StateConflict());
        }

        $origin = 'https://yii.example.test';
        $nonce = str_repeat('12', 32);
        $proof = new AccountTransport($origin, str_repeat('ab', 32))->proof($nonce, time());
        $request = new ServerRequest('POST', $origin.'/api/v1/auth/password-reset', [
            'Origin'       => $origin,
            'Content-Type' => 'application/json',
            'X-CSRF-Proof' => $proof['proof'],
            'Cookie'       => AccountTransport::NONCE_COOKIE.'='.$nonce
        ], '{"email":"member@example.test"}', '1.1', ['REMOTE_ADDR' => '127.0.0.1']);
        $response = $this->actions($commands)->get(Application::class)->handle($request);
        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['status' => 'success', 'data' => ['accepted' => true]], $body);
        self::assertFalse($response->hasHeader('Set-Cookie'));
    }

    /** @return iterable<string, array{bool}> */
    public static function conflicts(): iterable
    {
        yield 'completed' => [false];
        yield 'conflict' => [true];
    }

    /**
     * Refuses a common password without consulting recovery authority
     */
    public function testPasswordPolicyStopsBeforeRecovery(): void
    {
        $response = $this->actions()->get(CompletePasswordResetAction::class)->handle($this->request([
            'user' => UserId::fromString(self::ROLE), 'credential' => 'fixture', 'password' => 'Common123!'
        ]));
        self::assertSame(422, $response->getStatusCode());
        self::assertFalse($response->hasHeader('Set-Cookie'));
    }

    /**
     * Does not use unvalidated transport input as a fallback
     */
    public function testNoValidationDoesNotDispatch(): void
    {
        $this->expectException(LogicException::class);
        $request = new ServerRequest('POST', 'https://yii.example.test/api/v1/auth/password-reset');
        $this->actions()->get(RequestPasswordResetAction::class)->handle($request);
    }

    /**
     * Consumes the grant without clearing an unrelated or unrecognized browser session
     */
    public function testSuccessfulRecoveryDoesNotClearUnrecognizedCookie(): void
    {
        [$db, $command] = $this->database();
        $command->method('queryAll')->willReturn([]);
        $userId = UserId::fromString(self::ROLE);
        $email = EmailAddress::fromString('member@example.test');
        $user = User::invite($userId, $email, self::time());
        $hash = PasswordHash::fromString(password_hash('fixture', PASSWORD_BCRYPT, ['cost' => 4]));
        $user->activate($hash, self::time());
        $credential = PasswordResetCredential::fromString(str_repeat('ab', 32));
        $grant = PasswordResetGrant::issue(
            $userId,
            $credential,
            self::time(),
            self::time()->modify('+1 hour'),
            $email,
            'synthetic-envelope',
            new RecoveryAuthority(1, 0)
        );
        $users = $this->createMock(UserRepository::class);
        $users->method('getById')->willReturn($user);
        $users->method('validateRecoveryAuthority')->willReturn(true);
        $users->expects(self::once())->method('replaceAuthenticationAuthority')->willReturn(true);
        $grants = $this->createMock(PasswordResetGrantRepository::class);
        $grants->method('getLatestByUserId')->willReturn($grant);
        $grants->expects(self::once())->method('replace')->with($grant, self::callback(
            static fn (PasswordResetGrant $replacement): bool => $replacement->isConsumed()
        ))->willReturn(true);
        $transaction = $this->createStub(TransactionalUnitOfWork::class);
        $transaction->method('commitTransactional')->willReturnCallback(static fn (callable $write) => $write());
        $hasher = $this->createStub(PasswordHasher::class);
        $hasher->method('hash')->willReturn($hash->toString());
        $passwords = new PasswordManagement(
            $users,
            $grants,
            new SessionRevocationService($this->createStub(RefreshSessionRepository::class)),
            $transaction,
            $this->clock(),
            $hasher,
            $this->createStub(PasswordValidator::class),
            $hash,
            $this->createStub(EventDispatcher::class)
        );
        $request = $this->request([
            'user' => $userId, 'credential' => $credential->toString(), 'password' => 'NotCommon123!'
        ])->withHeader('Cookie', '__Secure-yii_account_refresh='.str_repeat('a', 64));
        $sessions = new SqlRefreshSessionRepository(new AccountSql($db));
        $response = $this->actions(passwords: $passwords, sessions: $sessions)
            ->get(CompletePasswordResetAction::class)->handle($request);
        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($response->hasHeader('Set-Cookie'));
    }

    /**
     * Maps package refusal to the shared conflict without revealing recovery state
     */
    public function testUnavailableRecoveryAuthorityReturnsConflict(): void
    {
        $users = $this->createStub(UserRepository::class);
        $users->method('getById')->willReturn(null);
        $transaction = $this->createStub(TransactionalUnitOfWork::class);
        $transaction->method('commitTransactional')->willReturnCallback(static fn (callable $write) => $write());
        $passwords = new PasswordManagement(
            $users,
            $this->createStub(PasswordResetGrantRepository::class),
            new SessionRevocationService($this->createStub(RefreshSessionRepository::class)),
            $transaction,
            $this->clock(),
            $this->createStub(PasswordHasher::class),
            $this->createStub(PasswordValidator::class),
            PasswordHash::fromString(password_hash('synthetic-fixture', PASSWORD_BCRYPT, ['cost' => 4])),
            $this->createStub(EventDispatcher::class)
        );
        $this->expectException(StateConflict::class);
        $this->actions(passwords: $passwords)->get(CompletePasswordResetAction::class)->handle($this->request([
            'user' => UserId::fromString(self::ROLE), 'credential' => 'fixture', 'password' => 'NotCommon123!'
        ]));
    }

    /**
     * Routes reset issuance by the released handler, and leaves unknown recipients without work
     */
    public function testConfiguredBusLeavesUnknownRecipientsWithoutWork(): void
    {
        [$db, $command] = $this->database();
        $command->method('queryAll')->willReturn([]);
        $command->expects(self::never())->method('insert');
        $command->expects(self::never())->method('update');
        $transaction = $this->createStub(TransactionalUnitOfWork::class);
        $transaction->method('commitTransactional')->willReturnCallback(static fn (callable $write) => $write());
        $sql = new AccountSql($db);
        $provider = new HttpApplicationProvider(new ProviderContext(dirname(__DIR__, 4), []));
        $container = new Container(ContainerConfig::create()->withDefinitions([
            ...$provider->getDefinitions(),
            AccountSql::class                 => $sql,
            PolicyTransaction::class          => new PolicyTransaction($transaction, $sql),
            LocalInvitationCredentials::class => new LocalInvitationCredentials(
                static fn (): string => str_repeat('1a', 32)
            )
        ]));
        $commandBus = $container->get(CommandBus::class);
        self::assertInstanceOf(RoutingCommandBus::class, $commandBus);
        self::assertSame($commandBus, $container->get(SynchronousCommandBus::class));
        $commandBus->execute(new RequestPasswordReset(EmailAddress::fromString('unlisted@example.test')));
    }

    /**
     * Generates independent opaque material for one separate reset grant at a time
     */
    public function testGeneratedResetCredentialsAreIndependent(): void
    {
        $credentials = new RandomPasswordResetCredentials();
        $first = $credentials->generate()->toString();
        self::assertMatchesRegularExpression('/\\A[a-f0-9]{64}\\z/', $first);
        self::assertNotSame($first, $credentials->generate()->toString());
    }

    /**
     * Composes account behavior with independent budget and lifecycle test collaborators
     */
    private function actions(
        ?CommandBus $commandBus = null,
        ?PasswordManagement $passwords = null,
        ?SqlRefreshSessionRepository $sessions = null
    ): Container {
        [$db, $command] = $this->database(false);
        $command->method('queryScalar')->willReturn(false);
        $digest = hash('sha256', 'common123!')."\n";
        $policy = new AccountPasswordPolicy($digest, hash('sha256', $digest));
        $psr = new Psr17Factory();

        if ($commandBus === null) {
            $commandBus = $this->createMock(CommandBus::class);
            $commandBus->expects(self::never())->method('execute');
        }

        $passwordManagement = $passwords ?? static function (): never {
            throw new LogicException('Unexpected password write.');
        };
        $root = dirname(__DIR__, 4);
        $context = new ProviderContext($root, [
            ...require $root.'/config/project-runtime.php',
            'app.account_origin'   => 'https://yii.example.test',
            'app.account_csrf_key' => str_repeat('ab', 32)
        ]);
        $provider = new HttpApplicationProvider($context);

        return new Container(ContainerConfig::create()->withDefinitions([
            ...$provider->getDefinitions(),
            ...new RoutingProvider($context)->getDefinitions(),
            TemplateEngine::class              => $this->createStub(TemplateEngine::class),
            AccountSessionResponder::class     => new AccountSessionResponder(new JSendResponseFactory($psr, $psr)),
            AccountAttemptBudget::class        => new AccountAttemptBudget(
                static fn () => $db,
                $this->clock(),
                str_repeat('ab', 32)
            ),
            CommandBus::class                  => $commandBus,
            AccountPasswordPolicy::class       => $policy,
            PasswordManagement::class          => $passwordManagement,
            SqlRefreshSessionRepository::class => $sessions ?? new SqlRefreshSessionRepository(new AccountSql($db))
        ]));
    }

    /**
     * Builds a request already admitted by validation middleware
     *
     * @param array<string, mixed> $input
     */
    private function request(array $input): ServerRequest
    {
        return new ServerRequest('POST', 'https://yii.example.test/api/v1/auth/password-reset', [], null, '1.1', [
            'REMOTE_ADDR' => '127.0.0.1'
        ])->withAttribute(Validation::class, $input);
    }

    /**
     * Returns a fixed UTC clock for the test budget and operation
     */
    private function clock(): Clock
    {
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn(self::time());

        return $clock;
    }
}
