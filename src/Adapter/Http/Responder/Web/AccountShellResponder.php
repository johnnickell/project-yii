<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Web;

use Closure;
use Fight\Common\Application\Templating\TemplateEngine;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Class AccountShellResponder
 *
 * Renders the console document without deciding which request gets it.
 */
final readonly class AccountShellResponder
{
    public const string TEMPLATE = 'account.twig';

    /**
     * Constructs AccountShellResponder
     *
     * @phpstan-param Closure(): (string|false) $readManifest
     */
    public function __construct(
        private TemplateEngine $templates,
        private ResponseFactoryInterface $responses,
        private StreamFactoryInterface $streams,
        private Closure $readManifest
    ) {
    }

    /**
     * Returns the account document, without rendering a body for HEAD
     */
    public function respond(bool $headersOnly): ResponseInterface
    {
        $response = $this->responses->createResponse(200)
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Vary', 'Accept, Sec-Fetch-Dest');
        if ($headersOnly) {
            return $response;
        }

        $html = $this->templates->render(self::TEMPLATE, $this->assets());

        return $response->withBody($this->streams->createStream($html));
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
