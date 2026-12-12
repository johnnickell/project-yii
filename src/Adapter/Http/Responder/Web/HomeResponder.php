<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Web;

use Fight\Common\Application\Templating\TemplateEngine;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Class HomeResponder
 */
final readonly class HomeResponder
{
    /**
     * Constructs HomeResponder
     */
    public function __construct(
        private TemplateEngine $templates,
        private string $routeName,
        private ResponseFactoryInterface $responseFactory,
        private StreamFactoryInterface $streamFactory
    ) {
    }

    /**
     * Renders the configured home page
     */
    public function respond(): ResponseInterface
    {
        return $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('X-Route-Name', $this->routeName)
            ->withBody($this->streamFactory->createStream($this->templates->render('home.twig')));
    }
}
