<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api;

use App\Adapter\Http\Account\AccountTransport;
use App\Adapter\Http\ApiOperation;
use App\Adapter\Http\BrowserAdmission;
use App\Adapter\Http\Responder\Api\AccountReadResponder;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Class CsrfProofAction
 *
 * Public operation with no submitted fields or account lookup.
 */
final readonly class CsrfProofAction
{
    /**
     * Constructs CsrfProofAction
     */
    public function __construct(
        private AccountTransport $transport,
        private AccountReadResponder $responder,
        private Clock $clock
    ) {
    }

    /**
     * Issues a nonce-bound proof; the nonce itself is present only in the cookie
     */
    #[ApiOperation('Issue a nonce-bound CSRF proof', 'Csrf', [400, 403], [200])]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        BrowserAdmission::assertRead($request);
        $nonce = $this->transport->nonce($request);
        $newNonce = $nonce === null ? bin2hex(random_bytes(32)) : null;
        $proof = $this->transport->proof($nonce ?? $newNonce, $this->clock->now()->getTimestamp());

        return $this->responder->csrf($proof, $newNonce);
    }
}
