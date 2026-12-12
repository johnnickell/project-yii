<?php

declare(strict_types=1);

namespace App\Adapter\Http\Account;

use Closure;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Yiisoft\View\WebView;

/**
 * Class AccountShell
 *
 * Renders the console document for Yii's exact account page routes.
 */
final readonly class AccountShell
{
    /**
     * Constructs AccountShell
     *
     * @phpstan-param Closure(): (string|false) $readManifest
     */
    public function __construct(
        private WebView $view,
        private ResponseFactoryInterface $responses,
        private StreamFactoryInterface $streams,
        private Closure $readManifest
    ) {
    }

    /**
     * Returns the account document only for HTML navigation
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->acceptsDocument($request)) {
            return $this->responses->createResponse(404)->withHeader('Vary', 'Accept, Sec-Fetch-Dest');
        }

        $response = $this->responses->createResponse(200)
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Vary', 'Accept, Sec-Fetch-Dest');
        if ($request->getMethod() === 'HEAD') {
            return $response;
        }

        $html = $this->view->render('//account.twig', $this->assets());

        return $response->withBody($this->streams->createStream($html));
    }

    /**
     * Returns whether the request explicitly accepts an HTML document
     */
    private function acceptsDocument(ServerRequestInterface $request): bool
    {
        $destination = $request->getHeaderLine('Sec-Fetch-Dest');
        if ($destination !== '' && $destination !== 'document') {
            return false;
        }

        foreach (explode(',', $request->getHeaderLine('Accept')) as $mediaRange) {
            $parameters = array_map(trim(...), explode(';', strtolower($mediaRange)));
            if (array_shift($parameters) !== 'text/html') {
                continue;
            }

            return array_all($parameters, static fn (string $parameter): bool =>
                preg_match('/^q\s*=\s*(?:1(?:\.0{0,3})?|0\.(?!0+$)\d{1,3})$/D', $parameter) === 1);
        }

        return false;
    }

    /**
     * Returns only local assets from the explicit client build manifest
     *
     * @return array{entry: ?string, styles: list<string>}
     */
    private function assets(): array
    {
        $manifest = ($this->readManifest)();
        $entry = $manifest === false ? null : (json_decode($manifest, true)['app.tsx'] ?? null);
        $file = $entry['file'] ?? null;
        if (!is_string($file) || preg_match('#^assets/[a-zA-Z0-9_-]+\.js$#D', $file) !== 1) {
            return ['entry' => null, 'styles' => []];
        }

        $styles = [];
        foreach ((array) ($entry['css'] ?? []) as $style) {
            if (is_string($style) && preg_match('#^assets/[a-zA-Z0-9_-]+\.css$#D', $style) === 1) {
                $styles[] = '/dist/'.$style;
            }
        }

        return ['entry' => '/dist/'.$file, 'styles' => $styles];
    }
}
