<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http;

use App\Adapter\Http\RequestTransport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Class RequestTransportTest
 */
#[CoversClass(RequestTransport::class)]
final class RequestTransportTest extends TestCase
{
    private const string HOST = 'task-00016-123456789a.local.example.com';
    private const string PEER = '192.0.2.4';
    private const array IDENTITY = ['host' => self::HOST, 'relay_ip' => self::PEER, 'relay_dns' => 'aabbcc112233'];

    /**
     * Tests transport using native TLS or the exact enrolled authority and a live owned relay
     *
     * @param array<string, string> $server
     * @param array<string, mixed>|null $identity
     *
     * @phpstan-param list<string>|null $addresses
     */
    #[DataProvider('transports')]
    public function testItRecognizesSecureTransport(
        array $server,
        ?array $identity,
        ?array $addresses,
        bool $expected
    ): void {
        $resolve = static function (string $name) use ($addresses): array|false {
            self::assertSame('aabbcc112233.', $name);
            self::assertNotNull($addresses, 'Only matching relay evidence may trigger resolution');

            return $addresses ?: false;
        };

        self::assertSame($expected, RequestTransport::isSecure($server, $identity, $resolve));
    }

    /**
     * Supplies distinct trust and refusal cases
     *
     * @return iterable<string, array{array<string, string>, ?array<string, mixed>, ?list<string>, bool}>
     */
    public static function transports(): iterable
    {
        $preview = ['HTTP_HOST' => self::HOST, 'REMOTE_ADDR' => self::PEER];
        $headers = [
            'HTTP_FORWARDED'         => 'proto=https',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_FOR'   => self::PEER
        ];

        yield 'native TLS without identity' => [['HTTPS' => 'on'], null, null, true];
        yield 'unbound even with matching peer and headers' => [$preview + $headers, null, null, false];
        yield 'enrolled' => [$preview, self::IDENTITY, [self::PEER], true];
        yield 'ordinary peer with headers' => [
            array_replace($preview, ['REMOTE_ADDR' => '192.0.2.1']) + $headers,
            self::IDENTITY,
            null,
            false
        ];
        yield 'different authority on relay' => [
            array_replace($preview, ['HTTP_HOST' => self::HOST.':443']), self::IDENTITY, null, false
        ];
        yield 'legacy record is not accepted' => [
            $preview, ['host' => self::HOST, 'peer' => self::PEER, 'alias' => 'aabbcc112233'], null, false
        ];
        yield 'non-string DNS name' => [
            $preview, array_replace(self::IDENTITY, ['relay_dns' => ['aabbcc112233']]), null, false
        ];
        yield 'DNS name is not a local label' => [
            $preview, array_replace(self::IDENTITY, ['relay_dns' => 'aabbcc112233.example.com']), null, false
        ];
        yield 'IPv6 is not a relay address in this contract' => [
            array_replace($preview, ['REMOTE_ADDR' => '2001:db8::4']),
            array_replace(self::IDENTITY, ['relay_ip' => '2001:db8::4']),
            null,
            false
        ];
        yield 'malformed hostname' => [
            array_replace($preview, ['HTTP_HOST' => self::HOST.':443']),
            array_replace(self::IDENTITY, ['host' => self::HOST.':443']),
            null,
            false
        ];
        yield 'stale relay name' => [$preview, self::IDENTITY, [], false];
        yield 'ambiguous relay name' => [$preview, self::IDENTITY, [self::PEER, '192.0.2.5'], false];
        yield 'address changed' => [$preview, self::IDENTITY, ['192.0.2.5'], false];
    }
}
