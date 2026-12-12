<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence;

use App\Adapter\Http\Account\AccountTransport;
use App\Adapter\Http\Account\BearerAccountContext;
use App\Adapter\Http\Action\Api\AccountIdentityAction;
use App\Adapter\Http\Responder\Api\AccountReadResponder;
use App\Adapter\Persistence\Account\Repository\PermissionCatalog;
use App\Adapter\Persistence\Account\Repository\RoleCatalog;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\Common\Adapter\Auth\Security\JwtDecoder;
use Fight\Common\Adapter\Auth\Security\JwtEncoder;
use Fight\Common\Adapter\Http\Psr17\JSendResponseFactory;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Yiisoft\Db\Driver\Pdo\PdoCommandInterface;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;
use Yiisoft\Db\Transaction\TransactionInterface;

/**
 * Class AccountIdentityTest
 */
#[CoversClass(AccountIdentityAction::class)]
#[CoversClass(AccountReadResponder::class)]
#[CoversClass(BearerAccountContext::class)]
#[CoversClass(RoleCatalog::class)]
#[CoversClass(PermissionCatalog::class)]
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
            static fn (): JwtDecoder => new JwtDecoder(str_repeat($rotated ? '2b' : '1a', 32)),
            static fn (): PdoConnectionInterface => $db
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
