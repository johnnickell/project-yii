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

        if ($this->preferred($request) === 'application/json') {
            [$status, $envelope, $headers] = new SafeHttpErrorPolicy(true)->present(new ResourceNotFound());
            $response = $this->json->fromEnvelope($envelope, $status, $headers)
                ->withHeader('Cache-Control', 'no-store')->withHeader('Vary', self::VARY);

            return $request->getMethod() === 'HEAD' ? $response->withBody($this->streams->createStream()) : $response;
        }

        return $this->documentResponse($request);
    }

    /**
     * Returns the highest-quality concrete HTML or JSON media range, using header order for ties
     */
    private function preferred(ServerRequestInterface $request): string
    {
        $best = '';
        $quality = 0.0;
        foreach ($this->splitAccept($request->getHeaderLine('Accept'), ',') as $range) {
            $parameters = $this->splitAccept($range, ';');
            if (preg_match('~^\s*(text/html|application/json)\s*$~iD', array_shift($parameters), $parts) !== 1) {
                continue;
            }

            $type = strtolower($parts[1]);
            $weight = $this->weight($parameters, $type === 'text/html');
            if ($weight > $quality) {
                $quality = $weight;
                $best = $type;
            }
        }

        return $best;
    }

    /**
     * Returns raw parts split only outside quoted values
     *
     * @return non-empty-list<string>
     */
    private function splitAccept(string $value, string $separator): array
    {
        $parts = [];
        $quoted = false;
        $start = 0;
        $length = strlen($value);
        for ($i = 0; $i < $length; $i++) {
            $character = $value[$i];
            if ($quoted && $character === '\\') {
                $i++;
            } elseif ($character === '"') {
                $quoted = !$quoted;
            } elseif (!$quoted && $character === $separator) {
                $parts[] = substr($value, $start, $i - $start);
                $start = $i + 1;
            }
        }

        $parts[] = substr($value, $start);

        return $parts;
    }

    /**
     * Returns the weight of a matching range, reading each supported parameter at most once in either order
     *
     * @phpstan-param list<string> $parameters
     */
    private function weight(array $parameters, bool $allowCharset): float
    {
        $weight = null;
        foreach ($parameters as $parameter) {
            if ($allowCharset && $this->matchesHtmlCharset($parameter)) {
                $allowCharset = false;
            } elseif (
                $weight === null
                && preg_match('~^\s*q\s*=\s*(0(?:\.\d{0,3})?|1(?:\.0{0,3})?)\s*$~iD', $parameter, $parts) === 1
            ) {
                $weight = (float) $parts[1];
            } else {
                return 0.0;
            }
        }

        return $weight ?? 1.0;
    }

    /**
     * Matches UTF-8 after interpreting quoted pairs only in a quoted charset value
     */
    private function matchesHtmlCharset(string $parameter): bool
    {
        return preg_match('~^\s*charset\s*=\s*(?:utf-8|"((?:[^"\\\\]|\\\\.)*)")\s*$~iD', $parameter, $parts) === 1
            && strtolower(preg_replace('~\\\\(.)~', '$1', $parts[1] ?? 'utf-8') ?? '') === 'utf-8';
    }

    /**
     * Returns the default shell for eligible document requests
     */
    private function documentResponse(ServerRequestInterface $request): ResponseInterface
    {
        $method = $request->getMethod();
        $destination = $request->getHeaderLine('Sec-Fetch-Dest');
        if (
            ($method === 'GET' || $method === 'HEAD')
            && ($destination === '' || $destination === 'document')
        ) {
            return $this->shell->respond($method === 'HEAD');
        }

        return $this->responses->createResponse(404)->withHeader('Vary', self::VARY);
    }
}
