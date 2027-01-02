<?php

declare(strict_types=1);

namespace App\Adapter\Http\Middleware;

use App\Adapter\Http\Responder\Api\ApiResponseData;
use App\Adapter\HttpsOrigin;
use Fight\Common\Adapter\Http\Error\SafeHttpErrorPolicy;
use Fight\Common\Adapter\Http\Error\SafeHttpMetadata;
use Fight\Common\Adapter\Http\Error\SafeHttpPresentation;
use Fight\Common\Adapter\Http\Psr17\JSendResponseFactory;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Class ApiBoundary
 *
 * Applies shared API transport admission without changing the legacy HTML stack.
 */
final readonly class ApiBoundary implements MiddlewareInterface
{
    /**
     * Constructs ApiBoundary
     */
    public function __construct(
        private string|false $origin,
        private JSendResponseFactory $responses,
        private LoggerInterface $logger
    ) {
    }

    /**
     * Checks the direct HTTPS origin before invoking a matched operation
     */
    public function admit(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $uri = $request->getUri();
        if (
            !HttpsOrigin::isValid($this->origin)
            || $uri->getScheme() !== 'https'
            || 'https://'.$uri->getAuthority() !== $this->origin
            || $request->getHeader('Host') !== [$uri->getAuthority()]
            || ($request->hasHeader('Origin') && $request->getHeader('Origin') !== [$this->origin])
            || $request->hasHeader('Access-Control-Request-Method')
        ) {
            throw new PermissionDenied();
        }

        foreach (array_keys($request->getHeaders()) as $name) {
            $untrusted = '/\A(?:forwarded|x-forwarded-.*|x-original-.*|x-http-method.*|x-method-override)\z/i';
            if (preg_match($untrusted, $name) === 1) {
                throw new PermissionDenied();
            }
        }

        return $handler->handle($request);
    }

    /** @inheritDoc */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        if ($path !== '/invitations' && $path !== '/api' && !str_starts_with($path, '/api/')) {
            return $handler->handle($request);
        }

        $policy = new SafeHttpErrorPolicy(true);
        try {
            $response = $handler->handle($request);
            if ($response->getStatusCode() === 405) {
                $response = $this->responses->fromEnvelope(
                    ApiResponseData::failure('Method not allowed.'),
                    405,
                    ['Allow' => $response->getHeader('Allow')]
                );
            }
        } catch (Throwable $failure) {
            try {
                $status = $policy->status($failure);
                $challenge = new SafeHttpMetadata(challenge: 'Bearer');
                $presentation = $status === 401 ? new SafeHttpPresentation(metadata: $challenge) : null;
                [$status, $envelope, $headers] = $policy->present($failure, $presentation);
            } catch (Throwable) {
                [$status, $envelope, $headers] = $policy->fallback();
            }

            $response = $this->responses->fromEnvelope($envelope, $status, $headers);
        }

        if ($response->getStatusCode() >= 500) {
            try {
                $this->logger->error('API request failed.');
            } catch (Throwable) {
                // A failed diagnostic must not replace the safe response or discard its cookies.
            }
        }

        return $response->withHeader('Cache-Control', 'no-store');
    }
}
