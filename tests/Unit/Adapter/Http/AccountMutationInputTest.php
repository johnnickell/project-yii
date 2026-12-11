<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http;

use App\Adapter\Http\Account\AccountMutationInput;
use App\Adapter\Http\Account\AccountTransport;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\PermissionDenied;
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
final class AccountMutationInputTest extends TestCase
{
    private const string ORIGIN = 'https://yii.example.test';
    private const string USER = '26ec60d8-150b-4dbf-a403-16bdab6488b4';
    private const int NOW = 1767261600;

    /**
     * Preserves the submitted password and explicit remember choice
     */
    public function testMapsCheckedCredentials(): void
    {
        $input = $this->input();
        $request = $this->request('{"email":"member@example.test","password":" fixture ","remember":true}');
        $login = $input->login($request);
        self::assertSame(['email' => 'member@example.test', 'password' => ' fixture ', 'remember' => true], $login);
        $activation = $input->activation($this->request(json_encode([
            'user_id'               => self::USER,
            'credential'            => 'fixture',
            'password'              => ' Fixture!99 ',
            'password_confirmation' => ' Fixture!99 '
        ], JSON_THROW_ON_ERROR)));
        self::assertSame(self::USER, $activation['user']->toString());
        self::assertSame('fixture', $activation['credential']);
        self::assertSame(' Fixture!99 ', $activation['password']);
        $input->emptyMutation($this->request('{}'));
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
        $this->input()->emptyMutation($this->request('', $headers)->withBody($body));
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
        $this->input()->emptyMutation($this->request('')->withBody($body));
    }

    /**
     * Rejects malformed or out-of-contract JSON only after successful admission
     */
    #[DataProvider('invalidBodies')]
    public function testAdmittedBodyStillRequiresExactFields(string $method, string $body): void
    {
        $this->expectException(InvalidInput::class);
        $this->input()->$method($this->request($body));
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidBodies(): iterable
    {
        yield 'invalid JSON' => ['emptyMutation', '{'];
        yield 'wrong JSON shape' => ['emptyMutation', '[]'];
        yield 'nonempty cookie mutation' => ['emptyMutation', '{"unexpected":true}'];
        yield 'oversize body' => ['emptyMutation', '{}'.str_repeat(' ', 2047)];
        yield 'duplicate key' => [
            'login', '{"email":"member@example.test","password":"p","remember":true,"remember":false}'
        ];
        yield 'noncanonical email' => ['login', '{"email":"Member@EXAMPLE.TEST","password":"p","remember":false}'];
        yield 'invalid email' => ['login', '{"email":"not-email","password":"p","remember":false}'];
        yield 'nonboolean remember' => ['login', '{"email":"member@example.test","password":"p","remember":0}'];
        yield 'not UUID' => ['activation', json_encode([
            'user_id'               => str_repeat('x', 36),
            'credential'            => 'fixture',
            'password'              => 'a1234567',
            'password_confirmation' => 'a1234567'
        ], JSON_THROW_ON_ERROR)];
        yield 'bad confirmation' => ['activation', json_encode([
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
