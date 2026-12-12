<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Web;

use App\Adapter\Http\Responder\Web\HomeResponder;
use Psr\Http\Message\ResponseInterface;

/**
 * Class HomeAction
 *
 * Serves the configured starter home page.
 */
final readonly class HomeAction
{
    /**
     * Constructs HomeAction
     */
    public function __construct(private HomeResponder $responder)
    {
    }

    /**
     * Returns the configured starter home page
     */
    public function handle(): ResponseInterface
    {
        return $this->responder->respond();
    }
}
