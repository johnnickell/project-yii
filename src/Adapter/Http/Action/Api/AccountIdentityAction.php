<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api;

use App\Adapter\Http\Account\AccountIdentityReader;
use App\Adapter\Http\Account\AccountOperation;
use App\Adapter\Http\Account\AccountTransport;
use App\Adapter\Http\Account\BearerAccountContext;
use App\Adapter\Http\Responder\Api\AccountReadResponder;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\Common\Application\Auth\Security\TokenDecoder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;

/**
 * Class AccountIdentityAction
 *
 * Reads the live bearer principal. No submitted fields or named permission apply.
 */
final readonly class AccountIdentityAction
{
    /**
     * Constructs AccountIdentityAction
     */
    public function __construct(
        private AccountTransport $transport,
        private AccountReadResponder $responder,
        private Clock $clock,
        private TokenDecoder $tokenDecoder,
        private AccountIdentityReader $identity
    ) {
    }

    /**
     * Checks the bearer before opening storage and presents the browser-safe projection
     */
    #[AccountOperation('Read the current principal', 'Principal', [400, 401, 403])]
    public function handle(#[SensitiveParameter] ServerRequestInterface $request): ResponseInterface
    {
        $this->transport->assertRead($request);
        $context = new BearerAccountContext($request, $this->tokenDecoder, $this->clock);
        $context->getAuthenticationContext();
        [$user, $principal] = $this->identity->read($context);

        return $this->responder->respond($this->responder->identity($user, $principal));
    }
}
