<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api;

use App\Adapter\Http\Account\AccountOperation;
use App\Adapter\Http\Account\AccountTransport;
use App\Adapter\Http\Responder\Api\AccountReadResponder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Router\CurrentRoute;

/**
 * Class FormSchemaAction
 *
 * Public metadata lookup. The responder allows only supported form names; there is no submitted body.
 */
final readonly class FormSchemaAction
{
    /**
     * Constructs FormSchemaAction
     */
    public function __construct(
        private AccountReadResponder $responder,
        private AccountTransport $transport,
        private CurrentRoute $route
    ) {
    }

    /**
     * Returns only the named public form contract
     */
    #[AccountOperation('Read public form metadata', 'Form', [400, 403, 404])]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->transport->assertRead($request);

        return $this->responder->form($this->route->getArgument('formName'));
    }
}
