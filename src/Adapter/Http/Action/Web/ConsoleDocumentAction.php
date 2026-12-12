<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Web;

use App\Adapter\Http\Responder\Web\AccountShellResponder;
use Fight\Common\Adapter\Http\Error\SafeHttpErrorPolicy;
use Fight\Common\Adapter\Http\Psr17\JSendResponseFactory;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Class ConsoleDocumentAction
 *
 * Selects the account shell for document requests, including true native route misses.
 */
final readonly class ConsoleDocumentAction implements RequestHandlerInterface
{
    private const string VARY = 'Accept, Sec-Fetch-Dest';

    /**
     * Constructs ConsoleDocumentAction
     */
    public function __construct(
        private AccountShellResponder $shell,
        private ResponseFactoryInterface $responses,
        private StreamFactoryInterface $streams,
        private JSendResponseFactory $json
    ) {
    }

    /**
     * Runs only when the native router finds neither an action nor a method mismatch
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $preferred = $this->preferred($request);
        $path = rtrim($request->getUri()->getPath(), '/');
        if (
            str_starts_with($path, '/dist/')
            || in_array(
                $path,
                ['/dist', '/health', '/openapi.json', '/swagger', '/var/reports/account-openapi.json'],
                true
            )
        ) {
            return $this->responses->createResponse(404);
        }

        if ($preferred === 'application/json') {
            [$status, $envelope, $headers] = new SafeHttpErrorPolicy(true)->present(new ResourceNotFound());
            $response = $this->json->fromEnvelope($envelope, $status, $headers)
                ->withHeader('Cache-Control', 'no-store')->withHeader('Vary', self::VARY);

            return $request->getMethod() === 'HEAD' ? $response->withBody($this->streams->createStream()) : $response;
        }

        return $this->documentResponse($request, $preferred === 'text/html');
    }

    /**
     * Handles the original account document routes under their native method boundary
     */
    public function document(ServerRequestInterface $request): ResponseInterface
    {
        return $this->documentResponse($request, $this->acceptsHtml($request));
    }

    /**
     * Checks the original HTML-only route contract without comparing media preferences
     */
    private function acceptsHtml(ServerRequestInterface $request): bool
    {
        foreach (explode(',', $request->getHeaderLine('Accept')) as $range) {
            $parameters = array_map(trim(...), explode(';', strtolower($range)));
            if (array_shift($parameters) !== 'text/html') {
                continue;
            }

            return array_all($parameters, static fn (string $parameter): bool =>
                preg_match('/^q\s*=\s*(?:1(?:\.0{0,3})?|0\.(?!0+$)\d{1,3})$/D', $parameter) === 1);
        }

        return false;
    }

    /**
     * Returns the highest-quality concrete HTML or JSON media range, using header order for ties
     */
    private function preferred(ServerRequestInterface $request): string
    {
        $best = '';
        $quality = 0.0;
        foreach (explode(',', $request->getHeaderLine('Accept')) as $range) {
            $pattern = '~^\s*(text/html|application/json)\s*(?:;\s*q\s*=\s*(0(?:\.\d{0,3})?|1(?:\.0{0,3})?))?\s*$~iD';
            if (preg_match($pattern, $range, $parts) !== 1) {
                continue;
            }

            $weight = (float) ($parts[2] ?? '1');
            if ($weight > $quality) {
                $quality = $weight;
                $best = strtolower($parts[1]);
            }
        }

        return $best;
    }

    /**
     * Returns the shell only for an HTML document request
     */
    private function documentResponse(ServerRequestInterface $request, bool $html): ResponseInterface
    {
        $method = $request->getMethod();
        $destination = $request->getHeaderLine('Sec-Fetch-Dest');
        if (
            $html && ($method === 'GET' || $method === 'HEAD')
            && ($destination === '' || $destination === 'document')
        ) {
            return $this->shell->respond($method === 'HEAD');
        }

        return $this->responses->createResponse(404)->withHeader('Vary', self::VARY);
    }
}
