<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Adapter\Bootstrap\ConfiguredApplicationFactory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Class AccountShellJourneyTest
 */
#[CoversNothing]
final class AccountShellJourneyTest extends TestCase
{
    /**
     * Tests document fallback through the configured application
     */
    #[DataProvider('requests')]
    public function testConsoleBoundary(string $method, string $path, string $accept, int $status): void
    {
        $application = new ConfiguredApplicationFactory(dirname(__DIR__, 2))->createApplication();
        $response = $application->handle(new ServerRequest($method, 'https://yii.example.test'.$path, [
            'Accept' => $accept
        ]));
        self::assertSame($status, $response->getStatusCode());

        if ($status === 200) {
            self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
            self::assertSame('no-referrer', $response->getHeaderLine('Referrer-Policy'));
            if ($method === 'HEAD') {
                self::assertSame('', (string) $response->getBody());
            } else {
                self::assertStringContainsString('id="account-app"', (string) $response->getBody());
            }
        } else {
            self::assertFalse($response->hasHeader('Allow'));
        }
    }

    /**
     * Lists document requests, refused requests and normal errors outside the console
     *
     * @return iterable<string, array{string, string, string, int}>
     */
    public static function requests(): iterable
    {
        yield 'login' => ['GET', '/login', 'text/html', 200];
        yield 'protected deep link' => ['GET', '/account', 'text/html', 200];
        yield 'invitation deep link' => ['GET', '/activate', 'text/html', 200];
        yield 'HEAD' => ['HEAD', '/account', 'text/html', 200];
        yield 'root document' => ['GET', '/', 'text/html', 200];
        yield 'root without an Accept preference' => ['GET', '/', '', 200];
        yield 'former SPA route wrong method' => ['POST', '/login', 'text/html', 404];
        yield 'former SPA route options' => ['OPTIONS', '/login', 'text/html', 404];
        yield 'non-document' => ['GET', '/account', 'application/json', 404];
        yield 'no positive supported preference' => ['GET', '/account', 'text/html;q=0, */*;q=1', 200];
        yield 'undeclared page' => ['GET', '/notapage', 'text/html', 200];
        yield 'undeclared API-shaped page' => ['GET', '/api/v1/not/a/real/route', 'text/html', 200];
        yield 'HEAD for API-shaped page' => ['HEAD', '/api/v1/not/a/real/route', 'text/html', 200];
        yield 'JSON preferred' => ['GET', '/notapage', 'application/json, text/html;q=0.5', 404];
        yield 'JSON preferred at a deep link' => ['GET', '/account', 'application/json, text/html;q=0.5', 404];
        yield 'wildcard alone' => ['GET', '/notapage', '*/*', 200];
        yield 'unsupported type' => ['GET', '/notapage', 'text/plain', 200];
        yield 'JSON at zero quality' => ['GET', '/notapage', 'application/json;q=0, */*', 200];
        yield 'higher quality HTML' => ['GET', '/notapage', 'application/json;q=0.2, text/html;q=0.8', 200];
        yield 'HTML first on tie' => ['GET', '/notapage', 'text/html, application/json', 200];
        yield 'missing asset' => ['GET', '/dist/nonexistent.js', 'text/html', 404];
        yield 'missing operational route' => ['GET', '/health', 'text/html', 404];
    }
}
