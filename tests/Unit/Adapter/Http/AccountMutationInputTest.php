<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http;

use App\Adapter\Bootstrap\ConfiguredApplicationFactory;
use App\Adapter\Container\RoutingProvider;
use App\Adapter\Http\Account\AccountTransport;
use App\Adapter\Http\Action\Api\ActivateInvitationAction;
use App\Adapter\Http\Action\Api\CsrfProofAction;
use App\Adapter\Http\Action\Api\LoginAction;
use App\Adapter\Http\Action\Api\LogoutAction;
use App\Adapter\Http\Action\Api\Password\ChangePasswordAction;
use App\Adapter\Http\Action\Api\Password\CompletePasswordResetAction;
use App\Adapter\Http\Action\Api\Password\RequestPasswordResetAction;
use App\Adapter\Http\Middleware\Account\AccountMutationInput;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use LogicException;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;

/**
 * Class AccountMutationInputTest
 */
#[CoversClass(AccountMutationInput::class)]
#[CoversClass(AccountTransport::class)]
#[CoversClass(RoutingProvider::class)]
final class AccountMutationInputTest extends TestCase
{
    private const string ORIGIN = 'https://yii.example.test';
    private const string USER = '26ec60d8-150b-4dbf-a403-16bdab6488b4';
    private const int NOW = 1767261600;

    /**
     * Refuses to prepare an action that has no declared validation.
     */
    public function testMissingValidationDeclarationIsAConfigurationError(): void
    {
        $this->expectException(LogicException::class);
        $this->input()->prepare($this->request('{}'), CsrfProofAction::class);
    }

    /**
     * Sends a validly admitted but invalid cookie-only request through the registered middleware.
     */
    #[DataProvider('rejectedSubmissions')]
    public function testMatchedMiddlewareRefusesInvalidFieldsBeforeTheAction(string $path, string $body): void
    {
        $nonce = str_repeat('12', 32);
        $proof = self::transport()->proof($nonce, time())['proof'];
        $request = $this->request($body, ['X-CSRF-Proof' => $proof]);
        $application = new ConfiguredApplicationFactory(dirname(__DIR__, 4))->createApplication([
            'app.browser_origin'   => self::ORIGIN,
            'app.account_csrf_key' => str_repeat('ab', 32)
        ]);

        $response = $application->handle($request->withUri($request->getUri()->withPath('/api/v1/auth/'.$path)));
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('{"status":"fail","data":{"message":"Invalid input."}}', (string) $response->getBody());
        self::assertFalse($response->hasHeader('Set-Cookie'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function rejectedSubmissions(): iterable
    {
        yield 'unexpected logout field' => ['logout', '{"unexpected":true}'];
        yield 'unconfirmed reset password' => ['password-reset/complete', json_encode([
            'user_id'               => self::USER,
            'credential'            => 'fixture',
            'password'              => 'RecoveryFixture9!',
            'password_confirmation' => 'RecoveryFixture8!'
        ], JSON_THROW_ON_ERROR)];
    }

    /**
     * Preserves the submitted password and explicit remember choice
     */
    public function testMapsCheckedCredentials(): void
    {
        $input = $this->input();
        $request = $this->request('{"email":"member@example.test","password":" fixture ","remember":true}');
        $login = $input->prepare($request, LoginAction::class)->getAttribute(Validation::class);
        self::assertSame(['email' => 'member@example.test', 'password' => ' fixture ', 'remember' => true], $login);
        $activation = $input->prepare($this->request(json_encode([
            'user_id'               => self::USER,
            'credential'            => 'fixture',
            'password'              => ' Fixture!99 ',
            'password_confirmation' => ' Fixture!99 '
        ], JSON_THROW_ON_ERROR)), ActivateInvitationAction::class)->getAttribute(Validation::class);
        self::assertSame(self::USER, $activation['user']->toString());
        self::assertSame('fixture', $activation['credential']);
        self::assertSame(' Fixture!99 ', $activation['password']);
        $logout = $input->prepare($this->request('{}'), LogoutAction::class);
        self::assertSame([], $logout->getAttribute(Validation::class));
    }

    /**
     * Applies the same CSRF-first admission to both recovery routes
     */
    public function testRecoveryRoutesRejectMissingProofBeforeReadingJson(): void
    {
        foreach (['password-reset', 'password-reset/complete'] as $operation) {
            $application = new ConfiguredApplicationFactory(dirname(__DIR__, 4))->createApplication([
                'app.browser_origin'   => self::ORIGIN,
                'app.account_csrf_key' => str_repeat('ab', 32)
            ]);
            $request = $this->request('{', ['X-CSRF-Proof' => 'missing']);
            $uri = $request->getUri()->withPath('/api/v1/auth/'.$operation);
            $response = $application->handle($request->withUri($uri));
            self::assertSame(403, $response->getStatusCode());
            self::assertFalse($response->hasHeader('Set-Cookie'));
        }
    }

    /**
     * Preserves checked values for all three password operations
     */
    public function testPasswordInputUsesItsDeclaredWireFields(): void
    {
        $input = $this->input();
        $request = $this->request('{"email":"member@example.test"}');
        $reset = $input->prepare($request, RequestPasswordResetAction::class);
        self::assertSame('member@example.test', $reset->getAttribute(Validation::class)['email']->canonical());
        $confirmed = ['password' => ' New fixture!98 ', 'password_confirmation' => ' New fixture!98 '];
        $redemption = $this->request(json_encode([
            ...$confirmed, 'user_id' => self::USER, 'credential' => str_repeat('x', 4096)
        ], JSON_THROW_ON_ERROR));
        $complete = $input->prepare($redemption, CompletePasswordResetAction::class);
        self::assertSame(str_repeat('x', 4096), $complete->getAttribute(Validation::class)['credential']);
        $changeRequest = $this->request(json_encode([
            ...$confirmed, 'current_password' => 'current fixture'
        ], JSON_THROW_ON_ERROR))->withoutHeader('X-CSRF-Proof')->withoutHeader('Cookie');
        $change = $input->prepare($changeRequest, ChangePasswordAction::class);
        self::assertSame(
            ['currentPassword' => 'current fixture', 'newPassword' => ' New fixture!98 '],
            $change->getAttribute(Validation::class)
        );
    }

    /**
     * Rejects invalid input rather than accepting arbitrary email destinations or change targets
     */
    #[DataProvider('invalidPasswordInputs')]
    public function testRejectsUnacceptedPasswordInput(string $operation, string $body): void
    {
        $this->expectException(InvalidInput::class);
        $input = $this->input();
        $action = match ($operation) {
            'change'   => ChangePasswordAction::class,
            'complete' => CompletePasswordResetAction::class,
            default    => RequestPasswordResetAction::class,
        };
        $input->prepare($this->request($body), $action);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidPasswordInputs(): iterable
    {
        yield 'missing address' => ['request', '{}'];
        yield 'blank address' => ['request', '{"email":""}'];
        yield 'non-string address' => ['request', '{"email":123}'];
        yield 'email exceeds byte limit' => ['request', '{"email":"'.str_repeat('é', 128).'@example.test"}'];
        yield 'invalid address' => ['request', '{"email":"not-email"}'];
        yield 'noncanonical address' => ['request', '{"email":"Member@EXAMPLE.TEST"}'];
        yield 'body-supplied target' => ['change', '{"user_id":"fixture"}'];
        $oversized = json_encode([
            'user_id'               => self::USER,
            'credential'            => str_repeat('é', 2049),
            'password'              => 'SyntheticFixture99!',
            'password_confirmation' => 'SyntheticFixture99!'
        ], JSON_THROW_ON_ERROR);
        yield 'reset credential outside bound' => ['complete', $oversized];
    }

    /**
     * Rejects invalid provenance before any body stream read
     *
     * @param array<string, string> $headers
     */
    #[DataProvider('denials')]
    public function testDenialPrecedesBodyRead(array $headers): void
    {
        $body = $this->createMock(StreamInterface::class);
        $body->expects(self::never())->method('read');
        $body->expects(self::never())->method('eof');
        $this->expectException(PermissionDenied::class);
        $this->input()->prepare($this->request('', $headers)->withBody($body), LogoutAction::class);
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function denials(): iterable
    {
        yield 'foreign origin' => [['Origin' => 'https://other.example.test']];
        yield 'missing exact origin' => [['Origin' => '']];
        yield 'old nonce' => [['Cookie' => AccountTransport::NONCE_COOKIE.'='.str_repeat('43', 32)]];
        yield 'repeated cookie' => [['Cookie' => str_repeat(AccountTransport::NONCE_COOKIE.'=stale; ', 2)]];
        yield 'malformed proof' => [['X-CSRF-Proof' => 'missing']];
        yield 'expired proof' => [['X-CSRF-Proof' => self::NOW.'.'.str_repeat('a', 64)]];
        yield 'proof too far ahead' => [['X-CSRF-Proof' => (self::NOW + 901).'.'.str_repeat('a', 64)]];
        yield 'encoding' => [['Content-Encoding' => 'gzip']];
        yield 'not JSON' => [['Content-Type' => 'text/plain']];
        yield 'alternate credential' => [['Authorization' => 'Bearer fixture']];
        yield 'cross-site metadata' => [['Sec-Fetch-Site' => 'cross-site']];
    }

    /**
     * Refuses a stream that stops delivering bytes before its declared end
     */
    public function testInterruptedStreamIsNotAnEmptyMutation(): void
    {
        $body = $this->createMock(StreamInterface::class);
        $body->method('eof')->willReturn(false);
        $body->expects(self::once())->method('read')->willReturn('');
        $this->expectException(InvalidInput::class);
        $this->input()->prepare($this->request('')->withBody($body), LogoutAction::class);
    }

    /**
     * Rejects malformed or out-of-contract JSON only after successful admission
     *
     * @phpstan-param class-string $action
     */
    #[DataProvider('invalidBodies')]
    public function testAdmittedBodyStillRequiresExactFields(string $action, string $body): void
    {
        $this->expectException(InvalidInput::class);
        $this->input()->prepare($this->request($body), $action);
    }

    /** @return iterable<string, array{class-string, string}> */
    public static function invalidBodies(): iterable
    {
        yield 'invalid JSON' => [LogoutAction::class, '{'];
        yield 'wrong JSON shape' => [LogoutAction::class, '[]'];
        yield 'nonempty cookie mutation' => [LogoutAction::class, '{"unexpected":true}'];
        yield 'oversize body' => [LogoutAction::class, '{}'.str_repeat(' ', 2047)];
        yield 'duplicate key' => [
            LoginAction::class, '{"email":"member@example.test","password":"p","remember":true,"remember":false}'
        ];
        yield 'noncanonical email' => [
            LoginAction::class, '{"email":"Member@EXAMPLE.TEST","password":"p","remember":false}'
        ];
        yield 'invalid email' => [LoginAction::class, '{"email":"not-email","password":"p","remember":false}'];
        yield 'nonboolean remember' => [
            LoginAction::class, '{"email":"member@example.test","password":"p","remember":0}'
        ];
        yield 'not UUID' => [ActivateInvitationAction::class, json_encode([
            'user_id'               => str_repeat('x', 36),
            'credential'            => 'fixture',
            'password'              => 'a1234567',
            'password_confirmation' => 'a1234567'
        ], JSON_THROW_ON_ERROR)];
        yield 'bad confirmation' => [ActivateInvitationAction::class, json_encode([
            'user_id'               => self::USER,
            'credential'            => 'fixture',
            'password'              => 'a1234567',
            'password_confirmation' => 'b1234567'
        ], JSON_THROW_ON_ERROR)];
    }

    /**
     * Provides the same clock and transport for proof issue and admission
     */
    private function input(): AccountMutationInput
    {
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('@'.self::NOW));

        return new AccountMutationInput(self::transport(), $clock);
    }

    /**
     * Composes the fixture transport
     */
    private static function transport(): AccountTransport
    {
        return new AccountTransport(self::ORIGIN, str_repeat('ab', 32));
    }

    /**
     * Creates a request with normally admitted browser provenance
     *
     * @phpstan-param array<string, string> $overrides
     */
    private function request(string $body, array $overrides = []): ServerRequest
    {
        $nonce = str_repeat('12', 32);
        $proof = self::transport()->proof($nonce, self::NOW)['proof'];

        return new ServerRequest('POST', self::ORIGIN.'/api/v1/auth/login', [
            'Origin'       => self::ORIGIN,
            'Content-Type' => 'application/json; charset=utf-8',
            'Cookie'       => AccountTransport::NONCE_COOKIE.'='.$nonce,
            'X-CSRF-Proof' => $proof,
            ...$overrides
        ], $body);
    }
}
