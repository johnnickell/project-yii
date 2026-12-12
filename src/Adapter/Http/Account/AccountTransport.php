<?php

declare(strict_types=1);

namespace App\Adapter\Http\Account;

use App\Adapter\Account\AccountOrigin;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use LogicException;
use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;

/**
 * Class AccountTransport
 *
 * Checks the direct browser origin and issues a short-lived, nonce-bound CSRF proof.
 */
final readonly class AccountTransport
{
    public const string NONCE_COOKIE = '__Secure-yii_account_csrf';
    public const string COOKIE_SCOPE = '; Path=/api/v1/auth; Secure; HttpOnly; SameSite=Strict';

    private const int PROOF_LIFETIME = 900;

    /**
     * Constructs AccountTransport
     *
     * Constructs account transport policy without requiring account settings for non-API routes.
     */
    public function __construct(private string|false $origin, #[SensitiveParameter] private string|false $key)
    {
    }

    /**
     * Sends a browser-session nonce using the authentication cookie scope
     */
    public static function newNonceCookie(#[SensitiveParameter] string $nonce): string
    {
        return self::NONCE_COOKIE.'='.$nonce.self::COOKIE_SCOPE;
    }

    /**
     * Rejects unverified transport before dispatch and never uses forwarding headers as authority
     */
    public function assertOrigin(ServerRequestInterface $request): void
    {
        $uri = $request->getUri();
        if (
            !AccountOrigin::isValid($this->origin)
            || $uri->getScheme() !== 'https'
            || 'https://'.$uri->getAuthority() !== $this->origin
            || $request->getHeader('Host') !== [$uri->getAuthority()]
            || ($request->hasHeader('Origin') && $request->getHeader('Origin') !== [$this->origin])
            || $request->hasHeader('Access-Control-Request-Method')
        ) {
            throw new PermissionDenied();
        }

        foreach (array_keys($request->getHeaders()) as $name) {
            $untrusted = '/\A(?:forwarded|x-forwarded-.*|x-original-.*|x-http-method.*|x-method-override)\z/i';
            if (preg_match($untrusted, $name) === 1) {
                throw new PermissionDenied();
            }
        }
    }

    /**
     * Checks a bodyless account read after shared admission
     */
    public function assertRead(ServerRequestInterface $request): void
    {
        $this->assertFetchMetadata($request);
        if ($request->getMethod() !== 'GET') {
            throw new PermissionDenied();
        }

        if (
            str_contains($request->getRequestTarget(), '?')
            || $request->hasHeader('Content-Type')
            || $request->getBody()->read(1) !== ''
        ) {
            throw new InvalidInput();
        }
    }

    /**
     * Checks a cookie mutation without touching the body or account state
     */
    public function assertMutation(#[SensitiveParameter] ServerRequestInterface $request, int $now): void
    {
        $this->assertJsonMutation($request);
        $proofs = $request->getHeader('X-CSRF-Proof');
        if (
            $request->hasHeader('Authorization') || count($proofs) !== 1
            || preg_match('/\A([1-9][0-9]{0,9})\.[a-f0-9]{64}\z/', $proofs[0], $parts) !== 1
        ) {
            throw new PermissionDenied();
        }

        try {
            $nonce = $this->nonce($request);
        } catch (InvalidInput) {
            throw new PermissionDenied();
        }

        $expires = (int) $parts[1];
        if (
            $nonce === null || $expires <= $now || $expires > $now + self::PROOF_LIFETIME
            || !hash_equals($this->proof($nonce, $expires - self::PROOF_LIFETIME)['proof'], $proofs[0])
        ) {
            throw new PermissionDenied();
        }
    }

    /**
     * Checks shared same-origin JSON rules without treating cookies as bearer authority
     */
    public function assertJsonMutation(#[SensitiveParameter] ServerRequestInterface $request): void
    {
        $this->assertFetchMetadata($request);
        $types = $request->getHeader('Content-Type');
        if (
            $request->getMethod() !== 'POST' || $request->getHeader('Origin') !== [$this->origin]
            || str_contains($request->getRequestTarget(), '?') || $request->hasHeader('Content-Encoding')
            || count($types) !== 1
            || preg_match('/\Aapplication\/json(?:[ \t]*;[ \t]*charset=utf-8)?\z/i', $types[0]) !== 1
        ) {
            throw new PermissionDenied();
        }
    }

    /**
     * Returns a single well-formed nonce, or null for an absent or stale cookie
     */
    public function nonce(ServerRequestInterface $request): ?string
    {
        $cookies = $request->getHeader('Cookie');
        $raw = $cookies[0] ?? '';
        if (count($cookies) > 1 || strlen($raw) > 4096) {
            throw new InvalidInput();
        }

        $name = preg_quote(self::NONCE_COOKIE, '/');
        $pattern = '/(?:\A|;)[ \t]*'.$name.'(?:[ \t]*=([^;]*))?(?=;|\z)/';
        $count = preg_match_all($pattern, $raw, $values, PREG_UNMATCHED_AS_NULL);
        if ($count > 1 || ($count === 1 && $values[1][0] === null)) {
            throw new InvalidInput();
        }

        $nonce = $values[1][0] ?? '';

        return preg_match('/\A[a-f0-9]{64}\z/D', $nonce) === 1 ? $nonce : null;
    }

    /**
     * Creates a proof scoped to this nonce, origin and expiry
     *
     * @return array{proof: string, expires_at: int}
     */
    public function proof(#[SensitiveParameter] string $nonce, int $now): array
    {
        if ($this->key === false || preg_match('/\A[a-f0-9]{64}\z/D', $this->key) !== 1) {
            throw new LogicException('Account CSRF requires a separate private key.');
        }

        $expires = $now + self::PROOF_LIFETIME;

        $mac = hash_hmac('sha256', 'yii-csrf-v1|'.$this->origin.'|'.$nonce.'|'.$expires, $this->key);

        return ['proof' => $expires.'.'.$mac, 'expires_at' => $expires];
    }

    /**
     * Checks optional browser provenance without treating missing metadata as proof
     */
    private function assertFetchMetadata(ServerRequestInterface $request): void
    {
        $allowed = [
            'Sec-Fetch-Site' => ['same-origin'],
            'Sec-Fetch-Mode' => ['cors', 'same-origin'],
            'Sec-Fetch-Dest' => ['empty']
        ];
        foreach ($allowed as $name => $values) {
            $header = $request->getHeader($name);
            if ($header !== [] && (count($header) !== 1 || !in_array($header[0], $values, true))) {
                throw new PermissionDenied();
            }
        }

        if ($request->hasHeader('Sec-Fetch-User')) {
            throw new PermissionDenied();
        }
    }
}
