<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http;

use App\Adapter\Bootstrap\ConfiguredApplicationFactory;
use App\Adapter\Http\Account\AccountShell;
use Closure;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Yiisoft\View\WebView;

/**
 * Class AccountShellTest
 */
#[CoversClass(AccountShell::class)]
final class AccountShellTest extends TestCase
{
    /**
     * Tests that only generated local asset paths are rendered by Twig
     */
    public function testManifestKeepsOnlyLocalAssets(): void
    {
        $shell = $this->shell(static fn (): string => json_encode(['app.tsx' => [
            'file' => 'assets/app-Hash.js',
            'css'  => ['assets/app-Hash.css', 'https://off-origin.example/test.css']
        ]], JSON_THROW_ON_ERROR));
        $request = new ServerRequest('GET', '/account', ['Accept' => 'Text/HTML;q=0.5, application/json']);
        $body = (string) $shell->handle($request)->getBody();
        self::assertStringContainsString('src="/dist/assets/app-Hash.js"', $body);
        self::assertStringContainsString('href="/dist/assets/app-Hash.css"', $body);
        self::assertStringNotContainsString('off-origin.example', $body);
    }

    /**
     * Tests missing or unusable assets without running the client build
     */
    #[DataProvider('unusableManifests')]
    public function testMissingManifestShowsOperatorMessage(string|false $manifest): void
    {
        $shell = $this->shell(static fn (): string|false => $manifest);
        $request = new ServerRequest('GET', '/login', ['Accept' => 'text/html']);
        $body = (string) $shell->handle($request)->getBody();
        self::assertStringContainsString('operator must prepare the console assets', $body);
        self::assertStringNotContainsString('<script', $body);
    }

    /**
     * Lists the states in which the console has no usable assets
     *
     * @return iterable<string, array{string|false}>
     */
    public static function unusableManifests(): iterable
    {
        yield 'missing' => [false];
        yield 'malformed' => ['{'];
        yield 'unsafe entry' => ['{"app.tsx":{"file":"//off-origin.example/test.js"}}'];
    }

    /**
     * Tests content negotiation and that rejected requests and HEAD never read the manifest
     */
    public function testNonDocumentsAndHeadDoNotReadManifest(): void
    {
        $shell = $this->shell(static fn (): never => self::fail('Manifest should not be read.'));
        $accept = ['Accept' => 'text/html'];
        $head = $shell->handle(new ServerRequest('HEAD', '/activate', $accept));
        self::assertSame(200, $head->getStatusCode());
        self::assertSame('', (string) $head->getBody());
        self::assertSame(404, $shell->handle(new ServerRequest('GET', '/activate', [
            ...$accept, 'Sec-Fetch-Dest' => 'script'
        ]))->getStatusCode());
        self::assertSame(404, $shell->handle(new ServerRequest('GET', '/activate', [
            'Accept' => 'application/json, text/html;q=0, */*'
        ]))->getStatusCode());
        self::assertSame(404, $shell->handle(new ServerRequest('GET', '/activate'))->getStatusCode());
    }

    /**
     * Builds a shell using the configured Twig view and a manifest fixture
     *
     * @phpstan-param Closure(): (string|false) $readManifest
     */
    private function shell(Closure $readManifest): AccountShell
    {
        $container = new ConfiguredApplicationFactory(dirname(__DIR__, 4))->createContainer();
        $factory = new Psr17Factory();

        return new AccountShell($container->get(WebView::class), $factory, $factory, $readManifest);
    }
}
