<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http;

use App\Adapter\Bootstrap\ConfiguredApplicationFactory;
use App\Adapter\Http\Action\Web\HomeAction;
use App\Adapter\Http\Responder\Web\HomeResponder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Class HomeActionTest
 */
#[CoversClass(HomeAction::class)]
#[CoversClass(HomeResponder::class)]
final class HomeActionTest extends TestCase
{
    /**
     * Tests rendered home response content and metadata
     */
    public function testItReturnsTheRenderedHomeResponse(): void
    {
        $action = new ConfiguredApplicationFactory(dirname(__DIR__, 4))->createContainer()->get(HomeAction::class);
        $response = $action->handle();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/html; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('home', $response->getHeaderLine('X-Route-Name'));
        self::assertStringContainsString('Hello, Fight Yii!', (string) $response->getBody());
    }
}
