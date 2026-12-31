<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Adapter\Bootstrap\ConfiguredApplicationFactory;
use Fight\Common\Adapter\Http\Psr17\JSendResponseFactory;
use Fight\Common\Application\Http\JSend\JSendEnvelope;
use Fight\Common\Application\Routing\UrlGenerator;
use Fight\Common\Application\Templating\TemplateEngine;
use Fight\Common\Domain\Exception\ValidationException;
use Fight\Common\Domain\Type\Arrayable;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\View\View;
use Yiisoft\View\ViewInterface;
use Yiisoft\View\WebView;

/**
 * Class HttpApplicationJourneyTest
 */
#[CoversNothing]
final class HttpApplicationJourneyTest extends TestCase
{
    /**
     * Tests the request lifecycle through the web entrypoint composition
     */
    public function testTheConfiguredFactoryHandlesTheRequestLifecycle(): void
    {
        $factory = new ConfiguredApplicationFactory(dirname(__DIR__, 2));
        $response = $factory->createApplication()->handle(new ServerRequest('GET', 'https://yii.example.test/', [
            'Accept' => 'text/html'
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/html; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertFalse($response->hasHeader('X-Route-Name'));
        self::assertStringContainsString('id="account-app"', (string) $response->getBody());
    }

    /**
     * Tests configured route generation and native view rendering
     */
    public function testConfiguredRoutingAndViewServicesHaveExpectedOutcomes(): void
    {
        $factory = new ConfiguredApplicationFactory(dirname(__DIR__, 2));
        $parameters = [
            'app.route_path'     => '/configured-hello',
            'app.route_name'     => 'configured-hello',
            'app.route_action'   => static fn (
                TemplateEngine $templates,
                \Psr\Http\Message\ResponseFactoryInterface $responses,
                \Psr\Http\Message\StreamFactoryInterface $streams
            ): ResponseInterface => $responses->createResponse(200)
                ->withBody($streams->createStream($templates->render('home.twig'))),
            'app.templates_path' => 'tests/Fixture/Http/configured-templates'
        ];
        $application = $factory->createApplication($parameters);

        $response = $application->handle(new ServerRequest('GET', 'https://yii.example.test/configured-hello'));
        self::assertSame(200, $response->getStatusCode());
        $methodMismatch = $factory->createApplication($parameters)->handle(new ServerRequest(
            'POST',
            'https://yii.example.test/configured-hello',
            ['Accept' => 'text/html']
        ));
        self::assertSame(405, $methodMismatch->getStatusCode());
        self::assertSame('GET', $methodMismatch->getHeaderLine('Allow'));
        self::assertStringContainsString('<h1>Configured Yii request</h1>', (string) $response->getBody());

        $outsideConfiguredRoute = $factory
            ->createApplication($parameters)
            ->handle(new ServerRequest('GET', 'https://yii.example.test/', ['Accept' => 'application/json']));
        self::assertSame(404, $outsideConfiguredRoute->getStatusCode());
        self::assertSame('application/json', $outsideConfiguredRoute->getHeaderLine('Content-Type'));

        $document = $factory->createApplication($parameters)->handle(
            new ServerRequest('GET', 'https://yii.example.test/unlisted')
        );
        self::assertSame(200, $document->getStatusCode());
        self::assertSame('text/html; charset=utf-8', $document->getHeaderLine('Content-Type'));
        self::assertStringContainsString('id="account-app"', (string) $document->getBody());

        $container = $factory->createContainer($parameters);

        self::assertInstanceOf(View::class, $container->get(ViewInterface::class));
        self::assertInstanceOf(WebView::class, $container->get(WebView::class));
        self::assertSame('/configured-hello', $container->get(UrlGenerator::class)->generate('configured-hello'));
        self::assertStringContainsString(
            'Configured Yii request',
            $container->get(TemplateEngine::class)->render('home.twig')
        );
    }

    /**
     * Tests shared JSON and JSend behavior through native routing
     */
    public function testSharedJsonAndJsendMiddlewareExecuteThroughTheYiiRouter(): void
    {
        $factory = new ConfiguredApplicationFactory(dirname(__DIR__, 2));
        $successAction = static function (
            ServerRequestInterface $request,
            JSendResponseFactory $responses
        ): ResponseInterface {
            $data = $request->getParsedBody();

            return $responses->fromEnvelope(
                JSendEnvelope::success(new readonly class ($data) implements Arrayable {
                    /** @param array<string, mixed> $data */
                    public function __construct(private array $data)
                    {
                    }

                    /**
                     * @inheritDoc
                     */
                    public function toArray(): array
                    {
                        return $this->data;
                    }
                }),
                201,
                ['X-Route-Outcome' => 'created']
            );
        };
        $parameters = [
            'app.route_path'    => '/json',
            'app.route_name'    => 'json',
            'app.route_methods' => ['POST'],
            'app.route_action'  => $successAction
        ];

        $response = $factory->createApplication($parameters)->handle(
            new ServerRequest('POST', 'https://yii.example.test/json')
                ->withHeader('Content-Type', 'application/json; charset=utf-8')
                ->withBody(new \Nyholm\Psr7\Factory\Psr17Factory()->createStream('{"role":"editor"}'))
        );
        self::assertSame(201, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('created', $response->getHeaderLine('X-Route-Outcome'));
        self::assertSame(
            ['status' => 'success', 'data' => ['role' => 'editor']],
            json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)
        );

        $validation = $factory->createApplication([
            ...$parameters,
            'app.route_action' => static fn (): never => throw new ValidationException([
                'role' => ['Role is required']
            ])
        ])->handle(new ServerRequest('POST', 'https://yii.example.test/json'));
        self::assertSame(400, $validation->getStatusCode());
        self::assertSame(
            ['status' => 'fail', 'data' => ['message' => 'Invalid input.']],
            json_decode((string) $validation->getBody(), true, flags: JSON_THROW_ON_ERROR)
        );

        $failure = $factory->createApplication([
            ...$parameters,
            'app.route_action' => static fn (): never => throw new \RuntimeException('route failed')
        ])->handle(new ServerRequest('POST', 'https://yii.example.test/json'));
        self::assertSame(500, $failure->getStatusCode());
        self::assertSame(
            ['status' => 'error', 'message' => 'Internal server error.'],
            json_decode((string) $failure->getBody(), true, flags: JSON_THROW_ON_ERROR)
        );

        $malformed = $factory->createApplication($parameters)->handle(
            new ServerRequest('POST', 'https://yii.example.test/json')
                ->withHeader('Content-Type', 'application/json')
                ->withBody(new \Nyholm\Psr7\Factory\Psr17Factory()->createStream('{not-json'))
        );
        self::assertSame(500, $malformed->getStatusCode());
        self::assertSame('application/json', $malformed->getHeaderLine('Content-Type'));
        self::assertSame(
            ['status' => 'error', 'message' => 'Internal server error.'],
            json_decode((string) $malformed->getBody(), true, flags: JSON_THROW_ON_ERROR)
        );
    }
}
