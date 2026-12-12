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

    /**
     * Tests transport using native TLS or the exact enrolled authority and a live owned relay
     *
     * @param array<string, string> $server
     *
     * @phpstan-param list<string>|null $addresses
     */
    #[DataProvider('transports')]
    public function testItRecognizesSecureTransport(array $server, ?array $addresses, bool $expected): void
    {
        $resolve = static function (string $name) use ($addresses): array|false {
            self::assertSame('aabbcc112233', $name);
            self::assertNotNull($addresses, 'An unrelated peer must not trigger relay resolution');

            return $addresses ?: false;
        };
        $preview = ['host' => self::HOST, 'peer' => self::PEER, 'alias' => 'aabbcc112233'];

        self::assertSame($expected, RequestTransport::isSecure($server, $preview, $resolve));
    }

    /**
     * Supplies distinct trust and refusal cases
     *
     * @return iterable<string, array{array<string, string>, ?list<string>, bool}>
     */
    public static function transports(): iterable
    {
        $preview = ['HTTP_HOST' => self::HOST, 'REMOTE_ADDR' => self::PEER];
        $headers = ['HTTP_FORWARDED' => 'proto=https', 'HTTP_X_FORWARDED_PROTO' => 'https'];

        yield 'native TLS' => [['HTTPS' => 'on'], null, true];
        yield 'ordinary HTTP' => [['HTTPS' => 'off'], null, false];
        yield 'enrolled' => [$preview + $headers, [self::PEER], true];
        yield 'ordinary peer with headers' => [
            array_replace($preview, ['REMOTE_ADDR' => '192.0.2.1']) + $headers,
            null,
            false
        ];
        yield 'different authority on relay' => [
            array_replace($preview, ['HTTP_HOST' => self::HOST.':443']),
            null,
            false
        ];
        yield 'stale relay name' => [$preview, [], false];
        yield 'ambiguous relay name' => [$preview, [self::PEER, '192.0.2.5'], false];
        yield 'address changed' => [$preview, ['192.0.2.5'], false];
    }

    /**
     * Tests that the native relay identity alone cannot qualify an unenrolled request
     */
    public function testItRequiresAnEnrolledBinding(): void
    {
        self::assertFalse(RequestTransport::isSecure(
            ['HTTP_HOST' => self::HOST, 'REMOTE_ADDR' => self::PEER],
            null,
            static fn (): never => self::fail('Unenrolled HTTP must not resolve a relay')
        ));
    }
}
