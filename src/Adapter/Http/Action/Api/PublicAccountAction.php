<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api;

use App\Adapter\Http\Account\AccountTransport;
use App\Adapter\Http\Responder\Api\AccountReadResponder;
use App\Adapter\Http\Responder\Api\AccountResponse;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Router\CurrentRoute;

/**
 * Class PublicAccountAction
 *
 * Reads public account metadata without performing account lookup or writes.
 */
final readonly class PublicAccountAction
{
    /**
     * Constructs PublicAccountAction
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
    public function csrf(ServerRequestInterface $request): ResponseInterface
    {
        $this->transport->assertRead($request);
        $nonce = $this->transport->nonce($request);
        $headers = [];
        if ($nonce === null) {
            $nonce = bin2hex(random_bytes(32));
            $headers['Set-Cookie'] = AccountTransport::newNonceCookie($nonce);
        }

        $proof = $this->transport->proof($nonce, $this->clock->now()->getTimestamp());

        return $this->responder->respond(new AccountResponse($proof), $headers);
    }

    /**
     * Returns only the named public form contract
     */
    public function form(ServerRequestInterface $request, CurrentRoute $route): ResponseInterface
    {
        $this->transport->assertRead($request);

        return $this->responder->form($route->getArgument('formName'));
    }
}
