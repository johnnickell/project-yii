<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Adapter\Bootstrap\ConfiguredApplicationFactory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * Class AccountTransportTest
 *
 * Exercises the API's admission and routing through the configured Yii application.
 */
#[CoversNothing]
final class AccountTransportTest extends TestCase
{
    private const string ORIGIN = 'https://yii.example.test';

    /**
     * Tests that the same-origin client receives only the proof in the response body
     */
    public function testCsrfBootstrapKeepsTheNonceOutOfTheResponseBody(): void
    {
        $response = $this->request('GET', '/api/v1/auth/csrf');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertMatchesRegularExpression(
            '/^__Secure-yii_account_csrf=[a-f0-9]{64}; Path=\/api\/v1\/auth; Secure; HttpOnly; SameSite=Strict$/',
            $response->getHeaderLine('Set-Cookie')
        );
        self::assertMatchesRegularExpression('/"proof":"[0-9]+\.[a-f0-9]{64}"/', (string) $response->getBody());
    }

    /**
     * Tests that another origin cannot bootstrap a nonce or see route-specific errors
     */
    public function testForeignOriginCannotReachTheEndpoint(): void
    {
        $response = $this->request('GET', '/api/v1/auth/csrf', ['Origin' => 'https://elsewhere.example.test']);
        self::assertSame(403, $response->getStatusCode());
        self::assertFalse($response->hasHeader('Set-Cookie'));
    }

    /**
     * Tests that router errors retain their protocol even when a client asks for HTML
     */
    public function testRouteAndMethodErrorsKeepTheirStatusAndAllow(): void
    {
        $headers = ['Accept' => 'text/html'];
        $missing = $this->request('GET', '/api/v1/missing', ['Accept' => 'application/json']);
        $method = $this->request('POST', '/api/v1/auth/csrf', $headers);
        self::assertSame(404, $missing->getStatusCode());
        self::assertSame(405, $method->getStatusCode());
        self::assertSame('GET', $method->getHeaderLine('Allow'));
        self::assertSame('application/json', $missing->getHeaderLine('Content-Type'));
        self::assertSame('{"status":"fail","data":{"message":"Resource not found."}}', (string) $missing->getBody());
        self::assertSame('application/json', $method->getHeaderLine('Content-Type'));
    }

    /**
     * Requires bearer authority only after the router has accepted the exact method
     */
    public function testCurrentIdentityKeepsNativeRoutingAndBearerChallenge(): void
    {
        $anonymous = $this->request('GET', '/api/v1/me');
        self::assertSame(401, $anonymous->getStatusCode());
        self::assertSame('Bearer', $anonymous->getHeaderLine('WWW-Authenticate'));
        self::assertSame('no-store', $anonymous->getHeaderLine('Cache-Control'));
        self::assertFalse($anonymous->hasHeader('Set-Cookie'));

        $wrongMethod = $this->request('POST', '/api/v1/me');
        self::assertSame(405, $wrongMethod->getStatusCode());
        self::assertSame('GET', $wrongMethod->getHeaderLine('Allow'));
    }

    /**
     * Exposes issuance only on native POST and does not expose an inspection operation
     */
    public function testInvitationRouteDoesNotExposeInspection(): void
    {
        $denied = $this->request('POST', '/invitations');
        self::assertSame(401, $denied->getStatusCode());
        self::assertSame('Bearer', $denied->getHeaderLine('WWW-Authenticate'));
        $wrongMethod = $this->request('GET', '/invitations');
        self::assertSame(405, $wrongMethod->getStatusCode());
        self::assertSame('POST', $wrongMethod->getHeaderLine('Allow'));
        $missing = $this->request('GET', '/invitations/648b279a-d4a5-4bd8-8d29-7ff4ea5a0928', [
            'Accept' => 'application/json'
        ]);
        self::assertSame(404, $missing->getStatusCode());
    }

    /**
     * Proves that each configured mutation checks CSRF before parsing and keeps native method errors
     */
    public function testMutationRoutesAdmitBeforeParsing(): void
    {
        $csrf = $this->request('GET', '/api/v1/auth/csrf');
        $headers = [
            'Origin'       => self::ORIGIN,
            'Content-Type' => 'application/json',
            'Cookie'       => explode(';', $csrf->getHeaderLine('Set-Cookie'))[0]
        ];
        $data = json_decode((string) $csrf->getBody(), true, flags: JSON_THROW_ON_ERROR);
        foreach (['activate', 'login', 'refresh', 'logout'] as $operation) {
            $path = '/api/v1/auth/'.$operation;
            $wrongMethod = $this->request('GET', $path);
            self::assertSame(405, $wrongMethod->getStatusCode(), $operation);
            self::assertSame('POST', $wrongMethod->getHeaderLine('Allow'));
            $denied = $this->request('POST', $path, $headers, '{');
            self::assertSame(403, $denied->getStatusCode());
            self::assertFalse($denied->hasHeader('Set-Cookie'));
            $invalid = $this->request('POST', $path, $headers + ['X-CSRF-Proof' => $data['data']['proof']], '{');
            self::assertSame(400, $invalid->getStatusCode());
            self::assertFalse($invalid->hasHeader('Set-Cookie'));
        }
    }

    /**
     * Sends a request through the configured Yii stack
     *
     * @phpstan-param array<string, string> $headers
     */
    private function request(string $method, string $path, array $headers = [], ?string $body = null): ResponseInterface
    {
        $application = new ConfiguredApplicationFactory(dirname(__DIR__, 2))->createApplication([
            'app.browser_origin'   => self::ORIGIN,
            'app.account_csrf_key' => str_repeat('ab', 32)
        ]);

        return $application->handle(new ServerRequest($method, self::ORIGIN.$path, [
            'Host' => 'yii.example.test',
            ...$headers
        ], $body));
    }
}
