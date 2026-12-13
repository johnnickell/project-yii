<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http;

use App\Adapter\Container\HttpApplicationProvider;
use App\Adapter\Container\ProviderContext;
use App\Adapter\Http\Account\AccountPasswordPolicy;
use App\Adapter\Http\Account\AccountTransport;
use App\Adapter\Http\Action\Api\ActivateInvitationAction;
use App\Adapter\Http\Action\Api\LoginAction;
use App\Adapter\Http\Action\Api\LogoutAction;
use App\Adapter\Http\Action\Api\RefreshSessionAction;
use App\Adapter\Http\Middleware\Account\AccountApiBoundary;
use App\Adapter\Http\Middleware\Account\AccountMutationInput;
use App\Adapter\Http\Middleware\Account\CheckedAccountInput;
use App\Adapter\Http\Responder\Api\AccountSessionResponder;
use App\Adapter\Persistence\Account\AccountAttemptBudget;
use App\Adapter\Persistence\Account\UtcClock;
use App\Tests\Unit\Adapter\Persistence\AccountDatabaseTestCase;
use DateInterval;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\RefreshCredentialGenerator;
use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\SessionRevocationService;
use Fight\AccessControl\Application\AccessControl\RefreshSession\SessionLifecycle;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Application\AccessControl\User\Authentication\TokenIssuer;
use Fight\AccessControl\Application\AccessControl\User\Authentication\UserAuthentication;
use Fight\AccessControl\Application\AccessControl\User\Security\AuthenticationTokenPolicy;
use Fight\AccessControl\Application\AccessControl\User\Service\LoginThrottle;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationCredential;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\AccessControl\Domain\AccessControl\User\PasswordHash;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Adapter\Auth\Security\JwtEncoder;
use Fight\Common\Adapter\Http\Psr17\JSendResponseFactory;
use Fight\Common\Adapter\Messaging\Event\Sync\SimpleEventDispatcher;
use Fight\Common\Application\Auth\Security\PasswordHasher;
use Fight\Common\Application\Auth\Security\PasswordValidator;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\RateLimitExceeded;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Stringable;
use Throwable;

/**
 * Class AccountMutationActionTest
 */
#[CoversClass(AccountApiBoundary::class)]
#[CoversClass(ActivateInvitationAction::class)]
#[CoversClass(LoginAction::class)]
#[CoversClass(LogoutAction::class)]
#[CoversClass(RefreshSessionAction::class)]
#[CoversClass(CheckedAccountInput::class)]
#[CoversClass(AccountMutationInput::class)]
#[CoversClass(AccountPasswordPolicy::class)]
#[CoversClass(AccountSessionResponder::class)]
#[CoversClass(HttpApplicationProvider::class)]
final class AccountMutationActionTest extends AccountDatabaseTestCase
{
    private const string ORIGIN = 'https://yii.example.test';
    private const string KEY = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
    private const string PASSWORD = 'Synthetic7!Only';
    private const string EMAIL = 'member@example.test';

    /**
     * Verifies activation presents an ordinary session and login presents remembered access
     */
    #[DataProvider('authenticationCases')]
    public function testAuthenticationIssuesAccessAndRotatesBothCookies(string $operation): void
    {
        $authentication = $this->authentication($operation);
        $action = $this->action($operation, $authentication);
        $request = $this->request($operation, self::credentials($operation));
        $reply = $action->handle($request);

        self::assertSame(200, $reply->getStatusCode());
        $data = self::data($reply);
        self::assertSame(['access_token', 'issued_at', 'expires_at'], array_keys($data['data']));
        self::assertSame(900, $data['data']['expires_at'] - $data['data']['issued_at']);
        $cookies = $reply->getHeader('Set-Cookie');
        self::assertCount(2, $cookies);
        self::assertSame($operation === 'login', str_contains($cookies[0], 'Expires='));
        self::assertStringStartsWith('__Secure-yii_account_refresh=', $cookies[0]);
        self::assertStringStartsWith('__Secure-yii_account_csrf=', $cookies[1]);
        foreach ($cookies as $cookie) {
            self::assertStringEndsWith('; Path=/api/v1/auth; Secure; HttpOnly; SameSite=Strict', $cookie);
            self::assertStringNotContainsString('Domain=', $cookie);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function authenticationCases(): iterable
    {
        yield 'ordinary activation' => ['activate'];
        yield 'remembered login' => ['login'];
    }

    /**
     * Turns a missing, expired or already used invitation into one state-conflict outcome
     */
    public function testActivationRefusalDoesNotDiscloseInvitationState(): void
    {
        $authentication = $this->authentication('activate', new AuthenticationRequired('private reason'));
        $this->expectException(StateConflict::class);
        $this->expectExceptionMessageMatches('/^(?!.*private reason)/');
        $this->action('activate', $authentication)->handle($this->request('activate', self::credentials('activate')));
    }

    /**
     * Rejects an unsuitable replacement before resolving lifecycle services
     */
    #[DataProvider('refusedPasswords')]
    public function testPasswordRefusalContainsOnlyFieldGuidance(string $password): void
    {
        $input = self::credentials('activate');
        $input['password'] = $input['password_confirmation'] = $password;
        $reply = $this->action('activate')->handle($this->request('activate', $input));

        self::assertSame(422, $reply->getStatusCode());
        self::assertSame(['status' => 'fail', 'data' => [
            'fields' => ['body.password' => [AccountPasswordPolicy::GUIDANCE]]
        ]], self::data($reply));
        self::assertFalse($reply->hasHeader('Set-Cookie'));
    }

    /** @return iterable<string, array{string}> */
    public static function refusedPasswords(): iterable
    {
        yield 'common corpus match' => ['Common123!'];
        yield 'missing character categories' => ['onlylowercase'];
    }

    /**
     * Fails closed if the versioned password corpus cannot be verified
     */
    public function testInvalidPasswordCorpusIsNotAnEmptyAllowlist(): void
    {
        $this->expectException(LogicException::class);
        new AccountPasswordPolicy(false, hash('sha256', ''));
    }

    /**
     * Refuses to resolve the budget or lifecycle when route validation was not run.
     */
    public function testActionFailsClosedWithoutMatchedValidation(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('did not run its validation middleware');
        $this->action('refresh')->handle(new ServerRequest('POST', self::ORIGIN.'/api/v1/auth/refresh'));
    }

    /**
     * Distinguishes rotation, contention and terminal failure without exposing credentials
     */
    #[DataProvider('refreshCases')]
    public function testRefreshCookieChangesMatchTheReleasedOutcome(string $case, int $status, int $cookies): void
    {
        $sessions = $case === 'missing' ? null : $this->lifecycle($case);
        $request = $this->request('refresh', [], $case !== 'missing');
        $reply = $this->action('refresh', sessions: $sessions)->handle($request);

        self::assertSame($status, $reply->getStatusCode());
        self::assertCount($cookies, $reply->getHeader('Set-Cookie'));
        self::assertSame($status === 401 ? 'Bearer' : '', $reply->getHeaderLine('WWW-Authenticate'));
        self::assertStringNotContainsString('private reason', (string) $reply->getBody());
        if ($status === 200) {
            self::assertStringStartsWith('__Secure-yii_account_refresh=', $reply->getHeader('Set-Cookie')[0]);
        } elseif ($cookies === 2) {
            foreach ($reply->getHeader('Set-Cookie') as $cookie) {
                self::assertStringContainsString(
                    '; Max-Age=0; Path=/api/v1/auth; Secure; HttpOnly; SameSite=Strict',
                    $cookie
                );
            }
        }
    }

    /** @return iterable<string, array{string, int, int}> */
    public static function refreshCases(): iterable
    {
        yield 'winner' => ['winner', 200, 1];
        yield 'conflict' => ['conflict', 409, 0];
        yield 'missing' => ['missing', 401, 2];
        yield 'refused' => ['refused', 401, 2];
        yield 'uncertain' => ['unexpected', 500, 2];
    }

    /**
     * Clears both cookies after admitted logout, but never turns a server error into success
     */
    #[DataProvider('logoutCases')]
    public function testLogoutResponseDoesNotDiscloseTheCurrentSession(string $case, int $status): void
    {
        $sessions = $case === 'missing' ? null : $this->lifecycle($case);
        $request = $this->request('logout', [], $case !== 'missing');
        $reply = $this->action('logout', sessions: $sessions)->handle($request);

        self::assertSame($status, $reply->getStatusCode());
        self::assertCount(2, $reply->getHeader('Set-Cookie'));
        self::assertStringNotContainsString('private reason', (string) $reply->getBody());
        if ($status === 200) {
            self::assertSame(['status' => 'success', 'data' => null], self::data($reply));
        }
    }

    /** @return iterable<string, array{string, int}> */
    public static function logoutCases(): iterable
    {
        yield 'active' => ['winner', 200];
        yield 'absent' => ['missing', 200];
        yield 'inactive' => ['refused', 200];
        yield 'concurrent write' => ['state changed', 409];
        yield 'uncertain' => ['unexpected', 500];
    }

    /**
     * Reports a failed lifecycle resolution without leaking request or exception details
     */
    #[DataProvider('cookieOnlyOperations')]
    public function testUnexpectedSessionFailureIsLoggedWithNoContext(string $operation): void
    {
        $action = $this->action($operation);
        $request = $this->request($operation, [], withRefresh: true);
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects(self::once())->method('handle')->willReturnCallback($action->handle(...));
        $logged = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(
            static function (string | Stringable $message, array $context = []) use (&$logged): void {
                $logged[] = [$message, $context];
                throw new RuntimeException('private logging sink detail');
            }
        );
        $psr = new Psr17Factory();
        $boundary = new AccountApiBoundary(
            new AccountTransport(self::ORIGIN, self::KEY),
            new JSendResponseFactory($psr, $psr),
            $logger
        );

        $response = $boundary->process($request, $handler);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame(['status' => 'error', 'message' => 'Internal server error.'], self::data($response));
        $scope = '; Path=/api/v1/auth; Secure; HttpOnly; SameSite=Strict';
        $clearing = '=; Expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0'.$scope;
        self::assertSame([
            '__Secure-yii_account_refresh'.$clearing,
            '__Secure-yii_account_csrf'.$clearing
        ], $response->getHeader('Set-Cookie'));
        self::assertSame([['Account API request failed.', []]], $logged);
    }

    /**
     * Preserves a declared admission limit instead of converting it to cookie clearing or a server error
     */
    #[DataProvider('cookieOnlyOperations')]
    public function testSessionOperationDoesNotClearCookiesOnAdmissionRefusal(string $operation): void
    {
        $request = $this->request($operation, [], peer: null);
        $this->expectException(RateLimitExceeded::class);
        $this->action($operation)->handle($request);
    }

    /** @return iterable<string, array{string}> */
    public static function cookieOnlyOperations(): iterable
    {
        yield 'refresh' => ['refresh'];
        yield 'logout' => ['logout'];
    }

    /**
     * Builds the provider's entry action using isolated released services and an in-memory database double
     */
    private function action(
        string $operation,
        ?UserAuthentication $authentication = null,
        ?SessionLifecycle $sessions = null
    ): ActivateInvitationAction | LoginAction | RefreshSessionAction | LogoutAction {
        [$db, $sql] = $this->database(false);
        $sql->method('queryScalar')->willReturn(false);
        $budget = new AccountAttemptBudget(static fn () => $db, $this->clock(), self::KEY);
        $digest = hash('sha256', 'common123!')."\n";
        $policy = new AccountPasswordPolicy($digest, hash('sha256', $digest));
        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')->willReturnCallback(static fn (string $id) => match ($id) {
            UserAuthentication::class => $authentication ?? throw new LogicException('Unexpected authentication.'),
            SessionLifecycle::class    => $sessions ?? throw new LogicException('Unexpected session lifecycle.'),
            AccountAttemptBudget::class => $budget,
            AccountPasswordPolicy::class => $policy,
            default => throw new LogicException('Unexpected service.'),
        });
        $provider = new HttpApplicationProvider(new ProviderContext(dirname(__DIR__, 4), []));
        $definition = $provider->getDefinitions()[self::actionClass($operation)];
        self::assertIsCallable($definition);
        $psr = new Psr17Factory();

        return $definition(new AccountSessionResponder(new JSendResponseFactory($psr, $psr)), $container);
    }

    /** @return class-string<ActivateInvitationAction | LoginAction | RefreshSessionAction | LogoutAction> */
    private static function actionClass(string $operation): string
    {
        return match ($operation) {
            'activate' => ActivateInvitationAction::class,
            'login'    => LoginAction::class,
            'refresh'  => RefreshSessionAction::class,
            'logout'   => LogoutAction::class,
            default    => throw new LogicException('Unknown fixture operation.')
        };
    }

    /**
     * Composes a released authentication service around isolated repositories
     */
    private function authentication(string $operation, ?Throwable $failure = null): UserAuthentication
    {
        $user = User::invite($this->userId(), EmailAddress::fromString(self::EMAIL), self::time());
        $users = $this->createMock(UserRepository::class);
        $grants = $this->createMock(ActivationGrantRepository::class);
        $grant = ActivationGrant::issue(
            ActivationOrigin::PRIVATE_INVITATION,
            $user->getId(),
            ActivationCredential::fromString(self::KEY),
            self::time(),
            self::time()->modify('+1 day'),
            $user->getEmail(),
            'fixture envelope'
        );
        if ($failure === null) {
            if ($operation === 'activate') {
                $users->expects(self::once())->method('getById')->with($user->getId())->willReturn($user);
                $grants->expects(self::once())->method('getLatestByUserId')->willReturn($grant);
                $grants->expects(self::once())->method('replace')->willReturn(true);
            } else {
                $user->activate(self::hash(), self::time());
                $users->expects(self::once())->method('getByEmail')->with($user->getEmail())->willReturn($user);
            }
            $users->expects(self::once())->method('replaceAuthenticationAuthorityAndAddRefreshSession')
                ->willReturn(true);
        } else {
            $users->expects(self::never())->method('replaceAuthenticationAuthorityAndAddRefreshSession');
        }
        $hasher = $this->createStub(PasswordHasher::class);
        $hasher->method('hash')->willReturn(self::hash()->toString());
        $validator = $this->createStub(PasswordValidator::class);
        $validator->method('validate')->willReturn(true);
        $throttle = $this->createStub(LoginThrottle::class);
        $throttle->method('allows')->willReturn(true);

        return new UserAuthentication(
            $users,
            $grants,
            $this->transaction($failure),
            $this->clock(),
            $throttle,
            $this->credentialGenerator(),
            $hasher,
            $validator,
            new TokenIssuer(new JwtEncoder(self::KEY), self::lifetimes()),
            self::hash(),
            new SimpleEventDispatcher()
        );
    }

    /**
     * Composes the released refresh service with one isolated session and one live owner
     */
    private function lifecycle(string $case): SessionLifecycle
    {
        $now = self::time();
        $user = User::invite($this->userId(), EmailAddress::fromString(self::EMAIL), $now);
        $user->activate(self::hash(), $now);
        $users = $this->createStub(UserRepository::class);
        $users->method('getById')->willReturn($user);
        $issuer = new TokenIssuer(new JwtEncoder(self::KEY), self::lifetimes());
        $current = $issuer->startSession($user, RefreshCredential::fromString(self::KEY), $now, false);
        $credentials = $this->credentialGenerator();
        $sessions = $this->createMock(RefreshSessionRepository::class);
        if ($case === 'winner') {
            $sessions->expects(self::once())->method('getByCredential')->willReturn($current);
            $sessions->expects(self::once())->method('replace')->willReturn(true);
        } elseif ($case === 'conflict') {
            $sessions->expects(self::once())->method('getByUsedCredential')->willReturn(
                $current->rotate($credentials->generate(), $now, $now->modify('+1 day'))
            );
            $sessions->expects(self::never())->method('replace');
        } else {
            $sessions->expects(self::never())->method('replace');
        }
        $failure = match ($case) {
            'unexpected' => new RuntimeException('private reason'),
            'state changed' => new StateConflict('private reason'),
            default => null,
        };

        return new SessionLifecycle(
            $users,
            $sessions,
            new SessionRevocationService($sessions),
            $this->transaction($failure),
            $this->clock(),
            $credentials,
            $issuer,
            self::lifetimes(),
            new SimpleEventDispatcher()
        );
    }

    /** @return array<string, scalar> */
    private static function credentials(string $operation): array
    {
        return $operation === 'login' ? ['email' => self::EMAIL, 'password' => self::PASSWORD, 'remember' => true] : [
            'user_id'               => '648b279a-d4a5-4bd8-8d29-7ff4ea5a0928',
            'credential'            => self::KEY,
            'password'              => self::PASSWORD,
            'password_confirmation' => self::PASSWORD
        ];
    }

    /**
     * Creates an admitted browser request with only the selected credential cookies
     *
     * @phpstan-param array<string, scalar> $fields
     */
    private function request(
        string $operation,
        array $fields,
        bool $withRefresh = false,
        ?string $peer = '192.0.2.4'
    ): ServerRequestInterface {
        $proof = new AccountTransport(self::ORIGIN, self::KEY)->proof(self::KEY, time());
        $cookie = AccountTransport::NONCE_COOKIE.'='.self::KEY;
        if ($withRefresh) {
            $cookie .= '; __Secure-yii_account_refresh='.self::KEY;
        }

        $request = new ServerRequest('POST', self::ORIGIN.'/api/v1/auth/'.$operation, [
            'Cookie'       => $cookie,
            'Origin'       => self::ORIGIN,
            'Content-Type' => 'application/json',
            'X-CSRF-Proof' => $proof['proof']
        ], json_encode((object) $fields, JSON_THROW_ON_ERROR), '1.1', ['REMOTE_ADDR' => $peer]);

        return new AccountMutationInput(new AccountTransport(self::ORIGIN, self::KEY), new UtcClock())
            ->prepare($request, self::actionClass($operation));
    }

    /**
     * Decodes the public response in the fixture
     *
     * @return array<string, mixed>
     */
    private static function data(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Returns the fixture's released token policy
     */
    private static function lifetimes(): AuthenticationTokenPolicy
    {
        return AuthenticationTokenPolicy::starterDefaults(new DateInterval('PT5S'));
    }

    /**
     * Returns the fixture's stable user identifier
     */
    private function userId(): UserId
    {
        return UserId::fromString('648b279a-d4a5-4bd8-8d29-7ff4ea5a0928');
    }

    /**
     * Returns a fixed valid Argon2id fixture hash
     */
    private static function hash(): PasswordHash
    {
        return PasswordHash::fromString(
            '$argon2id$v=19$m=65536,t=4,p=1$bC8ycFFROHJvZ0RoOTNuMA$FiDiHEgyRp21uATF2XFQ5FML6w2q3VhUbBxg/yTXGmw'
        );
    }

    /**
     * Returns the isolated transaction boundary, optionally refusing or failing before repository work
     */
    private function transaction(?Throwable $failure): TransactionalUnitOfWork
    {
        $transaction = $this->createStub(TransactionalUnitOfWork::class);
        $run = static function (callable $work) use ($failure): mixed {
            if ($failure !== null) {
                throw $failure;
            }

            return $work();
        };
        $transaction->method('commitTransactional')->willReturnCallback($run);

        return $transaction;
    }

    /**
     * Returns a fresh credential different from the presented one
     */
    private function credentialGenerator(): RefreshCredentialGenerator
    {
        $credentials = $this->createStub(RefreshCredentialGenerator::class);
        $credentials->method('generate')->willReturn(RefreshCredential::fromString(str_repeat('a', 64)));

        return $credentials;
    }

    /**
     * Returns the lifecycle's fixed clock
     */
    private function clock(): Clock
    {
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn(self::time());

        return $clock;
    }
}
