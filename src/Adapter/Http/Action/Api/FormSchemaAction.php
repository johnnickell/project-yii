<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api;

use App\Adapter\Http\ApiOperation;
use App\Adapter\Http\BrowserAdmission;
use App\Adapter\Http\Responder\Api\ApiResponseData;
use Fight\Common\Adapter\Http\Psr17\JSendResponseFactory;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Http\JSend\JSendEnvelope;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Router\CurrentRoute;

/**
 * Class FormSchemaAction
 *
 * Public metadata lookup. Only packaged forms are available; there is no submitted body.
 */
final readonly class FormSchemaAction
{
    /**
     * Constructs FormSchemaAction
     */
    public function __construct(
        private JSendResponseFactory $responses,
        private CurrentRoute $route,
        private string $directory
    ) {
    }

    /**
     * Returns only the named public form contract
     */
    #[ApiOperation('Read public form metadata', 'Form', [400, 403, 404])]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        BrowserAdmission::assertRead($request);
        $name = $this->route->getArgument('formName');
        if ($name === null || !preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $name)) {
            throw new ResourceNotFound();
        }
        $file = $this->directory.'/'.$name.'.validations.json';
        if (!is_file($file)) {
            throw new ResourceNotFound();
        }

        $schema = json_decode(@file_get_contents($file) ?: '', true, flags: JSON_THROW_ON_ERROR);

        return $this->responses->fromEnvelope(JSendEnvelope::success(new ApiResponseData($schema)), 200);
    }
}
