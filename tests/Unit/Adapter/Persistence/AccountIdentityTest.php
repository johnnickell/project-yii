<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence;

use App\Adapter\Container\HttpApplicationProvider;
use App\Adapter\Container\ProviderContext;
use App\Adapter\Http\Account\AccountIdentityReader;
use App\Adapter\Http\Account\AccountPasswordPolicy;
use App\Adapter\Http\Account\AccountTransport;
use App\Adapter\Http\Account\BearerAccountContext;
use App\Adapter\Http\Action\Api\AccountIdentityAction;
use App\Adapter\Http\Action\Api\Password\ChangePasswordAction;
use App\Adapter\Http\Action\Api\Password\CompletePasswordResetAction;
use App\Adapter\Http\Middleware\Account\AccountApiBoundary;
use App\Adapter\Http\Middleware\Account\AccountMutationInput;
use App\Adapter\Http\Middleware\Account\CheckedAccountInput;
use App\Adapter\Http\Middleware\Account\PasswordChangeAdmission;
use App\Adapter\Http\Responder\Api\AccountReadResponder;
use App\Adapter\Http\Responder\Api\AccountSessionResponder;
use App\Adapter\Persistence\Account\AccountAttemptBudget;
use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\Repository\SqlPermissionRepository;
use App\Adapter\Persistence\Account\Repository\SqlRoleRepository;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\SessionRevocationService;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Application\AccessControl\User\PasswordManagement;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrantRepository;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\AccessControl\Domain\AccessControl\User\PasswordHash;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Adapter\Auth\Security\JwtDecoder;
use Fight\Common\Adapter\Auth\Security\JwtEncoder;
use Fight\Common\Adapter\Http\Psr17\JSendResponseFactory;
use Fight\Common\Application\Auth\Security\PasswordHasher;
use Fight\Common\Application\Auth\Security\PasswordValidator;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Application\Error\Exception\RateLimitExceeded;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Event\EventDispatcher;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Yiisoft\Db\Driver\Pdo\PdoCommandInterface;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;
use Yiisoft\Db\Transaction\TransactionInterface;
use Yiisoft\Di\Container;
use Yiisoft\Di\ContainerConfig;

/**
 * Class AccountIdentityTest
 */
#[CoversClass(AccountIdentityAction::class)]
#[CoversClass(AccountIdentityReader::class)]
#[CoversClass(PasswordChangeAdmission::class)]
#[CoversClass(CheckedAccountInput::class)]
#[CoversClass(ChangePasswordAction::class)]
#[CoversClass(HttpApplicationProvider::class)]
#[CoversClass(AccountSql::class)]
#[CoversClass(AccountSessionResponder::class)]
#[CoversClass(AccountReadResponder::class)]
#[CoversClass(BearerAccountContext::class)]
#[CoversClass(SqlRoleRepository::class)]
#[CoversClass(SqlPermissionRepository::class)]
final class AccountIdentityTest extends AccountDatabaseTestCase
{
    private const string ORIGIN = 'https://yii.example.test';
    private const string USER = '648b279a-d4a5-4bd8-8d29-7ff4ea5a0928';
    private const string SESSION = '4bc61b29-bc1c-48d7-aa8c-187844f8361a';

    /**
     * Projects the role names from the current authority, not the token, and never returns session identifiers
     */
    public function testIdentityReadsCurrentAuthorityAndReturnsOnlyPublicFields(): void
    {
        $action = $this->action($this->connection('authoritative'));
        $response = $action->handle($this->request($this->token()));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['status' => 'success', 'data' => [
            'user_id'     => self::USER,
            'email'       => 'member@example.test',
            'roles'       => ['ROLE_FIXTURE'],
            'permissions' => ['CUSTOM']
        ]], json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * Distinguishes known stale authority from a failed source
     */
    #[DataProvider('authorityCases')]
    public function testLookupDoesNotSilentlyGrantOrDowngradeAuthority(string $case, string $exception): void
    {
        $this->expectException($exception);
        $this->action($this->connection($case))->handle($this->request($this->token()));
    }

    /** @return iterable<string, array{string, class-string<\Throwable>}> */
    public static function authorityCases(): iterable
    {
        yield 'revoked' => ['revoked', AuthenticationRequired::class];
        yield 'expired' => ['expired', AuthenticationRequired::class];
        yield 'disabled' => ['disabled', AuthenticationRequired::class];
        yield 'database failure' => ['failed', RuntimeException::class];
        yield 'inconsistent identity projection' => ['disappeared', LogicException::class];
    }

    /**
     * Rejects invalid, expired or old-key bearer material before an authority read
     *
     * @param array<string, scalar> $claims
     */
    #[DataProvider('badClaims')]
    public function testInvalidBearerNeverStartsTheAuthorityTransaction(array $claims, int $age, bool $rotated): void
    {
        $db = $this->createMock(PdoConnectionInterface::class);
        $db->expects(self::never())->method('transaction');
        $this->expectException(AuthenticationRequired::class);
        $this->action($db, $rotated)->handle($this->request($this->token($claims, $age)));
    }

    /** @return iterable<string, array{array<string, scalar>, int, bool}> */
    public static function badClaims(): iterable
    {
        yield 'old signing key' => [[], 0, true];
        yield 'expired token' => [[], 900, false];
        yield 'future issued token' => [[], -1, false];
        yield 'wrong type' => [['type' => 'refresh'], 0, false];
        yield 'non-identity subject' => [['sub' => 'fixture'], 0, false];
    }

    /**
     * A password change uses only the fresh principal and never clears cookies on refusal
     */
    #[DataProvider('passwordChangeCases')]
    public function testPasswordChangeUsesLivePrincipal(string $case, int $status): void
    {
        [$budgetDb, $budgetQuery] = $this->database(false);
        if (in_array($status, [403, 429], true)) {
            $budgetQuery->expects($status === 429 ? self::once() : self::never())->method('queryScalar')
                ->willReturn(self::time()->getTimestamp());
        }

        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn(self::time());
        $factory = new Psr17Factory();
        $digest = hash('sha256', 'common123!')."\n";
        $transport = new AccountTransport(self::ORIGIN, false);
        $root = dirname(__DIR__, 4);
        $provider = new HttpApplicationProvider(new ProviderContext($root, [
            ...require $root.'/config/project-runtime.php',
            'app.account_jwt_key'  => str_repeat('1a', 32),
            'app.account_csrf_key' => str_repeat('ab', 32)
        ]));
        $container = new Container(ContainerConfig::create()->withDefinitions([
            ...$provider->getDefinitions(),
            Clock::class                   => $clock,
            AccountSql::class              => $this->passwordChangeWriter($case),
            AccountTransport::class        => $transport,
            AccountMutationInput::class    => new AccountMutationInput($transport, $clock),
            AccountSessionResponder::class => new AccountSessionResponder(new JSendResponseFactory($factory, $factory)),
            AccountAttemptBudget::class    => new AccountAttemptBudget(
                static fn () => $budgetDb,
                $clock,
                str_repeat('ab', 32)
            ),
            AccountPasswordPolicy::class   => new AccountPasswordPolicy($digest, hash('sha256', $digest)),
            PasswordManagement::class      => fn (): PasswordManagement => $this->passwords($case, $status)
        ]));
        $action = $container->get(ChangePasswordAction::class);
        $replacement = $case === 'common' ? 'Common123!' : 'SyntheticRecovery99!';
        $request = new ServerRequest('POST', self::ORIGIN.'/api/v1/auth/password/change', [
            'Authorization' => 'Bearer '.$this->token(),
            'Origin'        => self::ORIGIN,
            'Content-Type'  => $status === 403 ? 'text/plain' : 'application/json'
        ], in_array($status, [400, 403, 429], true) ? '{' : json_encode([
            'current_password'      => 'fixture',
            'password'              => $replacement,
            'password_confirmation' => $replacement
        ], JSON_THROW_ON_ERROR), '1.1', ['REMOTE_ADDR' => '127.0.0.1']);
        $exception = match ($status) {
            400 => InvalidInput::class,
            401 => AuthenticationRequired::class,
            403 => PermissionDenied::class,
            409 => StateConflict::class,
            429 => RateLimitExceeded::class,
            default => null
        };
        if ($exception !== null) {
            $this->expectException($exception);
        }

        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturnCallback($action->handle(...));
        $response = $container->get(PasswordChangeAdmission::class)->process($request, $handler);
        self::assertSame($status, $response->getStatusCode());
        self::assertCount($status === 200 ? 2 : 0, $response->getHeader('Set-Cookie'));
    }

    /** @return iterable<string, array{string, int}> */
    public static function passwordChangeCases(): iterable
    {
        yield 'revoked principal' => ['revoked', 401];
        yield 'malformed input with available budget' => ['authoritative', 400];
        yield 'transport refused before budget' => ['authoritative', 403];
        yield 'exhausted budget before malformed input' => ['authoritative', 429];
        yield 'not accepted by password policy' => ['common', 422];
        yield 'current password mismatch' => ['wrong', 409];
        yield 'authority lost inside the password write' => ['lost', 401];
        yield 'changed by current principal' => ['authoritative', 200];
    }

    /**
     * Distinguishes corpus setup failure from weak-password guidance after admission on both paths
     */
    #[DataProvider('weakPasswordCases')]
    public function testWeakPasswordChecksCorpusBeforeRefusal(bool $change, bool $corpusAvailable): void
    {
        [$budgetDb, $budgetQuery] = $this->database(false);
        $budgetQuery->expects(self::exactly(2))->method('queryScalar')->willReturn(false);
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn(self::time());
        $key = str_repeat('ab', 32);
        $transport = new AccountTransport(self::ORIGIN, $key);
        $input = new AccountMutationInput($transport, $clock);
        $factory = new Psr17Factory();
        $responses = new JSendResponseFactory($factory, $factory);
        $root = dirname(__DIR__, 4);
        $provider = new HttpApplicationProvider(new ProviderContext($root, [
            ...require $root.'/config/project-runtime.php',
            'app.account_jwt_key'  => str_repeat('1a', 32),
            'app.account_csrf_key' => $key
        ]));
        $lifecycleResolved = false;
        $digest = hash('sha256', 'common123!')."\n";
        $container = new Container(ContainerConfig::create()->withDefinitions([
            ...$provider->getDefinitions(),
            Clock::class                   => $clock,
            AccountTransport::class        => $transport,
            AccountMutationInput::class    => $input,
            AccountSessionResponder::class => new AccountSessionResponder($responses),
            AccountAttemptBudget::class    => new AccountAttemptBudget(static fn () => $budgetDb, $clock, $key),
            AccountPasswordPolicy::class   => static fn (): AccountPasswordPolicy => new AccountPasswordPolicy(
                $corpusAvailable ? $digest : false,
                hash('sha256', $digest)
            ),
            PasswordManagement::class      => static function () use (&$lifecycleResolved): never {
                $lifecycleResolved = true;
                throw new LogicException('Unexpected password lifecycle.');
            },
            ...($change ? [AccountSql::class => $this->passwordChangeWriter('authoritative')] : [])
        ]));
        $handler = $this->createStub(RequestHandlerInterface::class);
        $headers = ['Origin' => self::ORIGIN, 'Content-Type' => 'application/json'];
        if ($change) {
            $path = '/api/v1/auth/password/change';
            $headers['Authorization'] = 'Bearer '.$this->token();
            $payload = ['current_password' => 'fixture'];
            $admission = $container->get(PasswordChangeAdmission::class);
            $actionHandler = $this->createStub(RequestHandlerInterface::class);
            $actionHandler->method('handle')->willReturnCallback(
                $container->get(ChangePasswordAction::class)->handle(...)
            );
            $handler->method('handle')->willReturnCallback(static fn (ServerRequest $request) =>
                $admission->process($request, $actionHandler));
        } else {
            $path = '/api/v1/auth/password-reset/complete';
            $nonce = str_repeat('12', 32);
            $headers['Cookie'] = AccountTransport::NONCE_COOKIE.'='.$nonce;
            $headers['X-CSRF-Proof'] = $transport->proof($nonce, self::time()->getTimestamp())['proof'];
            $payload = ['user_id' => self::USER, 'credential' => 'synthetic-reset-proof'];
            $action = $container->get(CompletePasswordResetAction::class);
            $handler->method('handle')->willReturnCallback(static fn (ServerRequest $request) =>
                $action->handle($input->prepare($request, CompletePasswordResetAction::class)));
        }
        $body = json_encode($payload + [
            'password' => 'onlylowercase', 'password_confirmation' => 'onlylowercase'
        ], JSON_THROW_ON_ERROR);
        $request = new ServerRequest('POST', self::ORIGIN.$path, $headers, $body, '1.1', [
            'REMOTE_ADDR' => '127.0.0.1'
        ]);
        $boundary = new AccountApiBoundary($transport, $responses, new NullLogger());
        $matched = $this->createStub(RequestHandlerInterface::class);
        $matched->method('handle')->willReturnCallback(static fn (ServerRequest $request) =>
            $boundary->admit($request, $handler));

        $response = $boundary->process($request, $matched);

        self::assertFalse($lifecycleResolved);
        self::assertFalse($response->hasHeader('Set-Cookie'));
        self::assertSame($corpusAvailable ? 422 : 500, $response->getStatusCode());
        self::assertSame($corpusAvailable ? ['status' => 'fail', 'data' => [
            'fields' => ['body.password' => [AccountPasswordPolicy::GUIDANCE]]
        ]] : ['status' => 'error', 'message' => 'Internal server error.'], json_decode(
            (string) $response->getBody(),
            true,
            flags: JSON_THROW_ON_ERROR
        ));
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function weakPasswordCases(): iterable
    {
        yield 'change with valid corpus' => [true, true];
        yield 'change with missing corpus' => [true, false];
        yield 'reset completion with valid corpus' => [false, true];
        yield 'reset completion with missing corpus' => [false, false];
    }

    /**
     * Supplies the current principal while leaving business writes to the separate lifecycle service
     */
    private function passwordChangeWriter(string $case): AccountSql
    {
        $db = $this->createStub(PdoConnectionInterface::class);
        $db->method('createCommand')->willReturnCallback(function (string $statement) use ($case): PdoCommandInterface {
            $command = $this->createStub(PdoCommandInterface::class);
            $command->method('queryAll')->willReturnCallback(fn () => $this->rows($statement, $case, false));

            return $command;
        });

        return new AccountSql($db);
    }

    /**
     * Builds the package password service with one synthetic User and isolated collaborators
     */
    private function passwords(string $case, int $status): PasswordManagement
    {
        $email = EmailAddress::fromString('member@example.test');
        $user = User::invite(UserId::fromString(self::USER), $email, self::time());
        $hash = PasswordHash::fromString(password_hash('fixture', PASSWORD_BCRYPT, ['cost' => 4]));
        $user->activate($hash, self::time());
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::once())->method('getById')->with($user->getId())->willReturn($user);
        $users->expects($status === 200 ? self::once() : self::never())
            ->method('replaceAuthenticationAuthority')->willReturn(true);
        $transaction = $this->createStub(TransactionalUnitOfWork::class);
        $transaction->method('commitTransactional')->willReturnCallback(static fn (callable $fn) => $fn());
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn(self::time());
        $hasher = $this->createStub(PasswordHasher::class);
        $hasher->method('hash')->willReturn($hash->toString());
        $validator = $this->createStub(PasswordValidator::class);
        $validator->method('validate')->willReturn(!in_array($case, ['wrong', 'lost'], true));
        $users->method('validateRecoveryAuthority')->willReturn($case === 'wrong');

        return new PasswordManagement(
            $users,
            $this->createStub(PasswordResetGrantRepository::class),
            new SessionRevocationService($this->createStub(RefreshSessionRepository::class)),
            $transaction,
            $clock,
            $hasher,
            $validator,
            $hash,
            $this->createStub(EventDispatcher::class)
        );
    }

    /**
     * Provides account state reads and verifies no business mutations on the identity route
     */
    private function connection(string $case): PdoConnectionInterface
    {
        $transaction = null;
        $db = $this->createMock(PdoConnectionInterface::class);
        $db->method('getTransaction')->willReturnCallback(static function () use (&$transaction) {
            return $transaction;
        });
        $db->expects(self::once())->method('transaction')->willReturnCallback(
            function (callable $read) use (&$transaction): mixed {
                $transaction = $this->createStub(TransactionInterface::class);

                return $read();
            }
        );
        $calls = [];
        $db->method('createCommand')->willReturnCallback(
            function (string $statement, array $params = []) use (&$calls, $case): PdoCommandInterface {
                $command = $this->createMock(PdoCommandInterface::class);
                $fence = str_starts_with($statement, 'SELECT pg_advisory_xact_lock');
                $lock = str_starts_with($statement, 'LOCK TABLE');
                $command->expects($fence || $lock ? self::once() : self::never())->method('execute')->willReturn(0);
                if (!$fence && !$lock) {
                    self::assertTrue(str_starts_with($calls[0] ?? '', 'SELECT pg_advisory_xact_lock'));
                    if (isset($params['ids'])) {
                        $id = str_contains($statement, 'FROM account_role r') ? self::ROLE : self::PERMISSION;
                        self::assertSame('{'.$id.'}', $params['ids']);
                    }

                    $previous = in_array($statement, $calls, true);
                    $command->method('queryAll')->willReturnCallback(
                        fn (): array => $this->rows($statement, $case, $previous)
                    );
                }

                $calls[] = $statement;

                return $command;
            }
        );

        return $db;
    }

    /**
     * Returns the fixture state for the relevant owned repository query
     *
     * @return list<array<string, scalar>>
     */
    private function rows(string $statement, string $case, bool $previous): array
    {
        if ($case === 'failed') {
            throw new RuntimeException('fixture read failure');
        }

        $at = self::time();
        $now = $at->format(DATE_ATOM);
        $earlier = $at->modify('-2 days')->format(DATE_ATOM);

        return match (true) {
            $previous && $case === 'disappeared' && str_contains($statement, 'FROM account_user WHERE') => [],
            str_contains($statement, 'FROM account_user WHERE') => [[
                'id'                      => self::USER,
                'email'                   => 'member@example.test',
                'state'                   => $case === 'disabled' ? 'disabled' : 'active',
                'created_at'              => $earlier,
                'updated_at'              => $now,
                'password_hash'           => password_hash('fixture', PASSWORD_BCRYPT, ['cost' => 4]),
                'authentication_version'  => 1,
                'authentication_revision' => 1,
                'assignment_revision'     => 1
            ]],
            str_contains($statement, 'FROM account_user_role') => [['role_id' => self::ROLE]],
            str_contains($statement, 'FROM account_refresh_session') => [[
                'id'                     => self::SESSION,
                'user_id'                => self::USER,
                'revoked'                => $case === 'revoked',
                'created_at'             => $earlier,
                'activity_at'            => $earlier,
                'remembered'             => false,
                'idle_expires_at'        => $at->modify($case === 'expired' ? '-1 hour' : '+1 hour')->format(DATE_ATOM),
                'absolute_expires_at'    => $at->modify('+2 hours')->format(DATE_ATOM),
                'digests'                => '["'.str_repeat('a', 64).'"]',
                'authentication_version' => 1,
                'revision'               => $case === 'revoked' ? 1 : 0
            ]],
            str_contains($statement, 'FROM account_role r') =>
                str_contains($statement, 'r.name =') ? [] : [self::roleRow()],
            str_contains($statement, 'FROM account_permission') => [self::permissionRow()],
            default => throw new RuntimeException('Unexpected projection read.')
        };
    }

    /**
     * Creates a request-local action using the installed token codec and account repositories
     */
    private function action(PdoConnectionInterface $db, bool $rotated = false): AccountIdentityAction
    {
        $factory = new Psr17Factory();
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn(self::time());

        return new AccountIdentityAction(
            new AccountTransport(self::ORIGIN, false),
            new AccountReadResponder(new JSendResponseFactory($factory, $factory)),
            $clock,
            new JwtDecoder(str_repeat($rotated ? '2b' : '1a', 32)),
            new AccountIdentityReader($clock, static fn (): PdoConnectionInterface => $db)
        );
    }

    /**
     * Signs fixture claims with the normal profile and a synthetic test key
     *
     * @param array<string, scalar> $claims
     */
    private function token(array $claims = [], int $age = 0): string
    {
        $issued = new DateTimeImmutable('@'.(self::time()->getTimestamp() - $age));

        return new JwtEncoder(str_repeat('1a', 32))->encode([
            'sub'          => self::USER,
            'sid'          => self::SESSION,
            'type'         => 'access',
            'auth_version' => 1,
            'iat'          => $issued->getTimestamp(),
            ...$claims
        ], $issued->modify('+900 seconds'));
    }

    /**
     * Uses one exact bearer header
     */
    private function request(string $token): ServerRequest
    {
        return new ServerRequest('GET', self::ORIGIN.'/api/v1/me', ['Authorization' => 'Bearer '.$token]);
    }
}
