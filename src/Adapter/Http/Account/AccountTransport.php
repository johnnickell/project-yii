<?php

declare(strict_types=1);

namespace App\Adapter\Http\Account;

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

    /**
     * Constructs AccountTransport
     *
     * Constructs account transport policy without requiring account settings for non-API routes.
     */
    public function __construct(private string|false $origin, #[SensitiveParameter] private string|false $key)
    {
    }

    /**
     * Rejects unverified transport before dispatch and never uses forwarding headers as authority
     */
    public function assertOrigin(ServerRequestInterface $request): void
    {
        $uri = $request->getUri();
        if (
            $this->origin === false
            || preg_match('/\Ahttps:\/\/[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?(?::[1-9][0-9]{0,4})?\z/D', $this->origin) !== 1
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

        if ($request->getMethod() !== 'GET' || $request->hasHeader('Sec-Fetch-User')) {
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
        $count = preg_match_all('/(?:\A|;)[ \t]*'.$name.'(?:[ \t]*=([^;]*))?(?=;|\z)/', $raw, $values);
        if ($count > 1) {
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

        $expires = $now + 900;

        $mac = hash_hmac('sha256', 'yii-csrf-v1|'.$this->origin.'|'.$nonce.'|'.$expires, $this->key);

        return ['proof' => $expires.'.'.$mac, 'expires_at' => $expires];
    }
}
