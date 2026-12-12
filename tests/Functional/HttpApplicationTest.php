<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Adapter\Bootstrap\ConfiguredApplicationFactory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Class HttpApplicationTest
 */
#[CoversNothing]
final class HttpApplicationTest extends TestCase
{
    /**
     * Tests the configured home document request
     */
    public function testAConfiguredDocumentRequestReachesTheShell(): void
    {
        $response = new ConfiguredApplicationFactory(dirname(__DIR__, 2))
            ->createApplication()
            ->handle(new ServerRequest('GET', 'http://localhost/', ['Accept' => 'text/html']));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('id="account-app"', (string) $response->getBody());
    }
}
