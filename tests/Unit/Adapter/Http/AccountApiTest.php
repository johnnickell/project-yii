<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http;

use App\Adapter\Bootstrap\ConfiguredApplicationFactory;
use App\Adapter\Container\HttpApplicationProvider;
use App\Adapter\Http\Account\AccountTransport;
use App\Adapter\Http\Action\Api\CsrfProofAction;
use App\Adapter\Http\Action\Api\FormSchemaAction;
use App\Adapter\Http\BrowserAdmission;
use App\Adapter\Http\Middleware\ApiBoundary;
use App\Adapter\Http\Responder\Api\AccountReadResponder;
use App\Adapter\Http\Responder\Api\ApiResponseData;
use App\Adapter\HttpsOrigin;
use Fight\Common\Adapter\Http\Error\SafeHttpFailure;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * Class AccountApiTest
 */
#[CoversClass(ApiBoundary::class)]
#[CoversClass(ApiResponseData::class)]
#[CoversClass(BrowserAdmission::class)]
#[CoversClass(HttpsOrigin::class)]
#[CoversClass(AccountTransport::class)]
#[CoversClass(CsrfProofAction::class)]
#[CoversClass(FormSchemaAction::class)]
#[CoversClass(AccountReadResponder::class)]
#[CoversClass(HttpApplicationProvider::class)]
final class AccountApiTest extends TestCase
{
    private const string HOST = 'yii.example.test';
    private const string ORIGIN = 'https://'.self::HOST;
    private const string CSRF = '/api/v1/auth/csrf';
    private const string FORM = '/api/v1/validations/';

    /**
     * Tests each public form shape without account or credential lookup
     */
    #[DataProvider('forms')]
    public function testFormMetadata(string $name, string $expectedFields): void
    {
        $response = $this->send(new ServerRequest('GET', self::ORIGIN.self::FORM.$name));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertFalse($response->hasHeader('Set-Cookie'));
        $envelope = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('success', $envelope['status']);
        $schema = $envelope['data'];
        self::assertSame($name, $schema['form_name']);
        self::assertSame($expectedFields, implode(',', array_keys($schema['fields'])));
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $schema['revision']);
    }

    /**
     * Serves one generated generation, including the confirmation dependency used by Formik
     */
    public function testFormMetadataSharesTheExportRevision(): void
    {
        $login = $this->send(new ServerRequest('GET', self::ORIGIN.self::FORM.'login'));
        $reset = $this->send(new ServerRequest('GET', self::ORIGIN.self::FORM.'password_reset_completion'));
        $baseline = json_decode((string) $login->getBody(), true, flags: JSON_THROW_ON_ERROR)['data'];
        $schema = json_decode((string) $reset->getBody(), true, flags: JSON_THROW_ON_ERROR)['data'];

        self::assertSame($baseline['revision'], $schema['revision']);
        $confirmation = $schema['fields']['password_confirmation'];
        self::assertSame('passwordConfirmation', $confirmation['client_field']);
        self::assertContains([
            'type'       => 'Same',
            'args'       => ['password'],
            'message'    => 'The passwords must match.',
            'depends_on' => ['password']
        ], $confirmation['rules']);
    }

    /**
     * Preserves the reset form's public contract in its packaged schema
     */
    public function testResetRequestExportsClientSafeValidation(): void
    {
        $response = $this->send(new ServerRequest('GET', self::ORIGIN.self::FORM.'password_reset_request'));
        $schema = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertSame(1, $schema['schema_version']);
        self::assertSame('email', $schema['fields']['email']['client_field']);
        self::assertSame([
            ['type' => 'Required', 'args' => [], 'message' => 'Enter your email.', 'depends_on' => []],
            ['type' => 'Type', 'args' => ['string'], 'message' => 'Enter text.', 'depends_on' => []],
            ['type' => 'MinLength', 'args' => ['1'], 'message' => 'Enter your email.', 'depends_on' => []],
            [
                'type'       => 'MaxLength',
                'args'       => ['254'],
                'message'    => 'Enter no more than 254 characters.',
                'depends_on' => []
            ]
        ], $schema['fields']['email']['rules']);
    }

    /**
     * Lists the existing account forms and their expected public fields
     *
     * @return iterable<string, array{string, string}>
     */
    public static function forms(): iterable
    {
        yield 'login' => ['login', 'email,password'];
        yield 'invite' => ['invitation_activation', 'password,password_confirmation'];
        yield 'issue invitation' => ['invitation_issuance', 'email'];
        yield 'reset request' => ['password_reset_request', 'email'];
        yield 'reset completion' => ['password_reset_completion', 'password,password_confirmation'];
        yield 'password change' => ['password_change', 'current_password,password,password_confirmation'];
    }

    /**
     * Tests that a first-time browser gets a scoped nonce cookie and the matching proof
     */
    public function testProofIssuesANonceOnlyInTheCookie(): void
    {
        $response = $this->send(new ServerRequest('GET', self::ORIGIN.self::CSRF));
        $cookie = $response->getHeaderLine('Set-Cookie');
        $scope = '; Path=/api/v1/auth; Secure; HttpOnly; SameSite=Strict';
        $pattern = '/\A__Secure-yii_account_csrf=([a-f0-9]{64})'.preg_quote($scope, '/').'\z/';
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, preg_match($pattern, $cookie, $match));
        $body = (string) $response->getBody();
        $proof = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertStringNotContainsString($match[1], $body);
        $expires = $proof['expires_at'];
        $message = 'yii-csrf-v1|'.self::ORIGIN.'|'.$match[1].'|'.$expires;
        self::assertSame($expires.'.'.hash_hmac('sha256', $message, str_repeat('ab', 32)), $proof['proof']);
    }

    /**
     * Tests that valid nonce reuse does not overwrite the cookie and binds the proof to the nonce
     */
    public function testProofUsesTheExistingNonce(): void
    {
        $nonce = str_repeat('12', 32);
        $key = str_repeat('ab', 32);
        $request = new ServerRequest('GET', self::ORIGIN.self::CSRF, [
            'Cookie' => AccountTransport::NONCE_COOKIE.'='.$nonce
        ]);
        $response = $this->send($request);
        $data = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)['data'];
        $expires = $data['expires_at'];
        self::assertFalse($response->hasHeader('Set-Cookie'));
        self::assertSame(
            $expires.'.'.hash_hmac('sha256', 'yii-csrf-v1|'.self::ORIGIN.'|'.$nonce.'|'.$expires, $key),
            $data['proof']
        );
    }

    /**
     * Tests transport denial and native route outcomes without returning sensitive request data
     */
    #[DataProvider('denials')]
    public function testDeniedReadsAreNotCacheable(ServerRequest $request, int $status): void
    {
        $response = $this->send($request);
        self::assertSame($status, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertFalse($response->hasHeader('Set-Cookie'));
        self::assertStringNotContainsString('private-fixture', (string) $response->getBody());
    }

    /**
     * Lists separate reasons a public read can be denied
     *
     * @return iterable<string, array{ServerRequest, int}>
     */
    public static function denials(): iterable
    {
        $form = self::FORM.'login';
        yield 'schema without HTTPS' => [new ServerRequest('GET', 'http://'.self::HOST.$form), 403];
        yield 'forwarding context' => [new ServerRequest('GET', self::ORIGIN.self::CSRF, [
            'X-Forwarded-Proto' => 'https'
        ]), 403];
        yield 'schema fetch metadata' => [new ServerRequest('GET', self::ORIGIN.$form, [
            'Sec-Fetch-Site' => 'cross-site'
        ]), 403];
        yield 'document navigation' => [new ServerRequest('GET', self::ORIGIN.self::CSRF, [
            'Sec-Fetch-User' => '?1'
        ]), 403];
        yield 'schema request body' => [new ServerRequest('GET', self::ORIGIN.$form, [], 'private-fixture'), 400];
        $cookie = AccountTransport::NONCE_COOKIE.'='.str_repeat('12', 32);
        yield 'duplicate nonce' => [new ServerRequest('GET', self::ORIGIN.self::CSRF, ['Cookie' => "$cookie; $cookie"]),
            400];
        yield 'oversize cookie' => [
            new ServerRequest('GET', self::ORIGIN.self::CSRF, ['Cookie' => str_repeat('a', 4097)]), 400
        ];
        yield 'unknown form' => [new ServerRequest('GET', self::ORIGIN.self::FORM.'unknown_form'), 404];
        yield 'invalid form name' => [new ServerRequest('GET', self::ORIGIN.self::FORM.'private-fixture'), 404];
        yield 'missing path preferred as JSON' => [new ServerRequest('GET', self::ORIGIN.'/api/private-fixture', [
            'Accept' => 'application/json'
        ]), 404];
        yield 'schema wrong method' => [new ServerRequest('POST', self::ORIGIN.$form), 405];
    }

    /**
     * Refuses a non-GET method even if the router selected the read handler
     */
    public function testReadAdmissionRequiresGet(): void
    {
        $this->expectException(\Fight\Common\Application\Error\Exception\PermissionDenied::class);
        BrowserAdmission::assertRead(new ServerRequest('HEAD', self::ORIGIN.self::FORM.'login'));
    }

    /**
     * Tests that missing CSRF configuration returns a redacted operational failure with no cookie
     */
    public function testMissingCsrfKeyFailsClosed(): void
    {
        $response = $this->send(new ServerRequest('GET', self::ORIGIN.self::CSRF), ['app.account_csrf_key' => false]);
        self::assertSame(500, $response->getStatusCode());
        self::assertSame('{"status":"error","message":"Internal server error."}', (string) $response->getBody());
        self::assertFalse($response->hasHeader('Set-Cookie'));
    }

    /**
     * Falls back to a redacted error when an adapter omits required method metadata and diagnostics fail
     */
    public function testInvalidErrorPresentationStillReturnsARedactedFailureWhenLoggingFails(): void
    {
        $target = new ConfiguredApplicationFactory(dirname(__DIR__, 4));
        $container = $target->createContainer(['app.browser_origin' => self::ORIGIN]);
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with('API request failed.')
            ->willThrowException(new RuntimeException('private-fixture'));
        $middleware = new ApiBoundary(
            self::ORIGIN,
            $container->get(\Fight\Common\Adapter\Http\Psr17\JSendResponseFactory::class),
            $logger
        );
        $handler = $this->createMock(\Psr\Http\Server\RequestHandlerInterface::class);
        $handler->expects(self::once())->method('handle')->willThrowException(SafeHttpFailure::fromNative(405));

        $response = $middleware->process(new ServerRequest('GET', self::ORIGIN.self::CSRF), $handler);
        self::assertSame(500, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertFalse($response->hasHeader('Allow'));
        self::assertSame('{"status":"error","message":"Internal server error."}', (string) $response->getBody());
    }

    /**
     * Sends the request with the test application's configured trusted origin
     *
     * @phpstan-param array<string, mixed> $overrides
     */
    private function send(ServerRequest $request, array $overrides = []): ResponseInterface
    {
        $application = new ConfiguredApplicationFactory(dirname(__DIR__, 4))->createApplication([
            'app.browser_origin'   => self::ORIGIN,
            'app.account_csrf_key' => str_repeat('ab', 32),
            ...$overrides
        ]);

        return $application->handle($request);
    }
}
