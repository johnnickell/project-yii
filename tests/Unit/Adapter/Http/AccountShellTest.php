<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http;

use App\Adapter\Bootstrap\ConfiguredApplicationFactory;
use App\Adapter\Http\Action\Web\ConsoleDocumentAction;
use App\Adapter\Http\Responder\Web\AccountShellResponder;
use Closure;
use Fight\Common\Adapter\Http\Psr17\JSendResponseFactory;
use Fight\Common\Application\Templating\TemplateEngine;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Class AccountShellTest
 */
#[CoversClass(AccountShellResponder::class)]
#[CoversClass(ConsoleDocumentAction::class)]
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
        $request = new ServerRequest('GET', '/account', ['Accept' => 'Text/HTML, application/json;q=0.5']);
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
        $head = $shell->handle(new ServerRequest('HEAD', '/activate'));
        self::assertSame(200, $head->getStatusCode());
        self::assertSame('', (string) $head->getBody());
        self::assertSame(404, $shell->handle(new ServerRequest('GET', '/activate', [
            'Sec-Fetch-Dest' => 'script'
        ]))->getStatusCode());
    }

    /**
     * Tests that matching HTML wins on quality or on an HTML-first tie
     */
    #[DataProvider('matchingHtmlRanges')]
    public function testMatchingHtmlCharsetParticipatesInRanking(string $html): void
    {
        $response = $this->shell(static fn (): false => false)->handle(new ServerRequest('GET', '/notapage', [
            'Accept' => $html.', application/json;q=0.4'
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/html; charset=utf-8', $response->getHeaderLine('Content-Type'));
    }

    /** @return iterable<string, array{string}> */
    public static function matchingHtmlRanges(): iterable
    {
        yield 'charset first' => ['text/html;charset=utf-8;q=0.9'];
        yield 'quality first' => ['text/html;q=0.9;charset=utf-8'];
        yield 'quoted-pair hyphen' => ['text/html;charset="utf\-8";q=0.9'];
        yield 'mixed-case quoted pairs on a tie' => ['text/html;q=0.4;charset="\Ut\F-\8"'];
    }

    /**
     * Tests that quoted separators and escapes cannot add or hide a JSON range
     */
    #[DataProvider('quotedAcceptRanges')]
    public function testQuotedAcceptSeparators(string $accept, int $status, string $type): void
    {
        $response = $this->shell(static fn (): false => false)->handle(new ServerRequest('GET', '/notapage', [
            'Accept' => $accept
        ]));

        self::assertSame($status, $response->getStatusCode());
        self::assertSame($type, $response->getHeaderLine('Content-Type'));
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function quotedAcceptRanges(): iterable
    {
        $quoted = 'text/plain;note="x,application/json,y"';
        $html = 'text/html; charset=utf-8';
        yield 'default HTML' => [$quoted, 200, $html];
        yield 'explicit HTML' => [$quoted.', text/html;q=0.9', 200, $html];
        yield 'escaped quote' => ['text/html;note="x; \",application/json,y"', 200, $html];
        yield 'real JSON after quoted text' => [$quoted.', application/json;q=0.8', 404, 'application/json'];
        yield 'real JSON after escaped backslash' => [
            'text/plain;note="x; \\\\", application/json;q=0.8', 404, 'application/json'
        ];
        yield 'unclosed quote cannot manufacture JSON' => ['text/plain;note="x,application/json,y', 200, $html];
    }

    /**
     * Negotiates true route misses regardless of namespace, without rendering a rejected document.
     */
    #[DataProvider('misses')]
    public function testMissResponse(string $method, string $path, string $accept, ?string $type): void
    {
        $shell = $this->shell(static fn (): never => self::fail('Manifest should not be read.'));
        $response = $shell->handle(new ServerRequest($method, $path, ['Accept' => $accept]));
        self::assertSame(404, $response->getStatusCode());
        self::assertSame($type ?? '', $response->getHeaderLine('Content-Type'));
        $json = '{"status":"fail","data":{"message":"Resource not found."}}';
        $body = $method === 'HEAD' || $type === null ? '' : $json;
        self::assertSame($body, (string) $response->getBody());
    }

    /** @return iterable<string, array{string, string, string, ?string}> */
    public static function misses(): iterable
    {
        yield 'JSON outside API' => ['GET', '/notapage', 'text/html;q=0.2, application/json;q=0.8', 'application/json'];
        yield 'incompatible HTML charset' => [
            'GET', '/notapage', 'text/html;charset=iso-8859-1;q=1, application/json;q=0.4', 'application/json'
        ];
        yield 'incompatible quoted charset' => [
            'GET', '/notapage', 'text/html;charset="iso\-8859-1";q=1, application/json;q=0.4', 'application/json'
        ];
        yield 'quoted backslash is not decoded twice' => [
            'GET', '/notapage', 'text/html;charset="utf\\\\-8";q=1, application/json;q=0.4', 'application/json'
        ];
        yield 'malformed quoted charset with trailing text' => [
            'GET', '/notapage', 'text/html;charset="utf\-8"x;q=1, application/json;q=0.4', 'application/json'
        ];
        yield 'unquoted escape is not decoded' => [
            'GET', '/notapage', 'text/html;charset=utf\-8;q=1, application/json;q=0.4', 'application/json'
        ];
        yield 'JSON HEAD' => ['HEAD', '/api/v1/not/a/real/route', 'application/json', 'application/json'];
        yield 'JSON first on tie' => ['GET', '/notapage', 'application/json, text/html', 'application/json'];
        yield 'non-document method' => ['POST', '/notapage', '*/*', null];
        yield 'non-document JSON method' => ['OPTIONS', '/notapage', 'application/json', 'application/json'];
        yield 'reserved asset' => ['GET', '/dist/no.js', '*/*', null];
        yield 'private report path' => ['GET', '/openapi.json', 'text/html', null];
    }

    /**
     * Builds a shell using the configured Twig view and a manifest fixture
     *
     * @phpstan-param Closure(): (string|false) $readManifest
     */
    private function shell(Closure $readManifest): ConsoleDocumentAction
    {
        $container = new ConfiguredApplicationFactory(dirname(__DIR__, 4))->createContainer();
        $factory = new Psr17Factory();

        $shell = new AccountShellResponder($container->get(TemplateEngine::class), $factory, $factory, $readManifest);

        return new ConsoleDocumentAction($shell, $factory, $factory, new JSendResponseFactory($factory, $factory));
    }
}
