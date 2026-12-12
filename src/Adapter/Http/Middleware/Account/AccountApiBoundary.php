<?php

declare(strict_types=1);

namespace App\Adapter\Http\Middleware\Account;

use App\Adapter\Http\Account\AccountTransport;
use App\Adapter\Http\Responder\Api\AccountResponse;
use Fight\Common\Adapter\Http\Error\SafeHttpErrorPolicy;
use Fight\Common\Adapter\Http\Error\SafeHttpMetadata;
use Fight\Common\Adapter\Http\Error\SafeHttpPresentation;
use Fight\Common\Adapter\Http\Psr17\JSendResponseFactory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Class AccountApiBoundary
 *
 * Applies shared API transport admission without changing the legacy HTML stack.
 */
final readonly class AccountApiBoundary implements MiddlewareInterface
{
    /**
     * Constructs AccountApiBoundary
     *
     * Constructs the configured API boundary.
     */
    public function __construct(
        private AccountTransport $transport,
        private JSendResponseFactory $responses,
        private LoggerInterface $logger
    ) {
    }

    /**
     * Checks origin only after Yii has selected an account operation and before invoking it
     */
    public function admit(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $this->transport->assertOrigin($request);

        return $handler->handle($request);
    }

    /** @inheritDoc */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        if ($path !== '/api' && !str_starts_with($path, '/api/')) {
            return $handler->handle($request);
        }

        $policy = new SafeHttpErrorPolicy(true);
        try {
            $response = $handler->handle($request);
            if ($response->getStatusCode() === 405) {
                $response = $this->responses->fromEnvelope(
                    AccountResponse::failure('Method not allowed.'),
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
                $this->logger->error('Account API request failed.');
            } catch (Throwable) {
                // A failed diagnostic must not replace the safe response or discard its cookies.
            }
        }

        return $response->withHeader('Cache-Control', 'no-store');
    }
}
