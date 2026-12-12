<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api;

use App\Adapter\Http\Account\AccountPasswordPolicy;
use App\Adapter\Http\Account\AccountTransport;
use DateTimeZone;
use Fight\AccessControl\Application\AccessControl\User\Security\TokenSet;
use Fight\Common\Adapter\Http\Psr17\JSendResponseFactory;
use Fight\Common\Application\Http\JSend\JSendEnvelope;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;

/**
 * Class AccountSessionResponder
 */
final readonly class AccountSessionResponder
{
    private const string REFRESH_COOKIE = '__Secure-yii_account_refresh';

    /**
     * Constructs AccountSessionResponder
     */
    public function __construct(private JSendResponseFactory $responses)
    {
    }

    /**
     * Reads the exact refresh cookie only after the action's admission
     */
    public function credential(#[SensitiveParameter] ServerRequestInterface $request): ?string
    {
        $cookie = $request->getHeaderLine('Cookie');
        $name = preg_quote(self::REFRESH_COOKIE, '/');
        $pattern = '/(?:\A|;)[ \t]*'.$name.'(?:[ \t]*=([^;]*))?(?=;|\z)/';
        if (
            preg_match_all($pattern, $cookie, $matches) !== 1
            || preg_match('/\A[a-f0-9]{64}\z/', $matches[1][0]) !== 1
        ) {
            return null;
        }

        return $matches[1][0];
    }

    /**
     * Returns memory access data and sets only the cookies needed for this successful operation
     */
    public function tokens(#[SensitiveParameter] TokenSet $tokens, bool $rotateNonce): ResponseInterface
    {
        $expiry = $tokens->getAccessTokenExpiresAt()->getTimestamp();
        $refresh = self::REFRESH_COOKIE.'='.$tokens->getRefreshCredential()->toString();
        if ($tokens->isRemembered()) {
            $refresh .= '; Expires='.$tokens->getRefreshExpiresAt()->setTimezone(new DateTimeZone('UTC'))
                ->format('D, d M Y H:i:s').' GMT';
        }

        $cookies = [$refresh.AccountTransport::COOKIE_SCOPE];
        if ($rotateNonce) {
            $cookies[] = AccountTransport::newNonceCookie(bin2hex(random_bytes(32)));
        }

        return $this->responses->fromEnvelope(JSendEnvelope::success(new AccountResponse([
            'access_token' => $tokens->getAccessToken()->toString(),
            'issued_at'    => $expiry - 900,
            'expires_at'   => $expiry
        ])), 200, ['Set-Cookie' => $cookies]);
    }

    /**
     * Returns a fixed response and expires both cookies without claiming server revocation
     *
     * @phpstan-param 200|401|409|500 $status
     */
    public function clear(int $status): ResponseInterface
    {
        $envelope = match ($status) {
            200 => JSendEnvelope::success(),
            401 => AccountResponse::failure('Authentication required.'),
            409 => AccountResponse::failure('State conflict.'),
            500 => JSendEnvelope::error('Internal server error.'),
        };
        $headers = ['Set-Cookie' => $this->expiredCookies()];
        if ($status === 401) {
            $headers['WWW-Authenticate'] = 'Bearer';
        }

        return $this->responses->fromEnvelope($envelope, $status, $headers);
    }

    /**
     * Returns only the documented password-operation acknowledgement
     *
     * @phpstan-param 'accepted'|'changed'|'completed' $field
     */
    public function acknowledged(string $field, bool $clear = false): ResponseInterface
    {
        return $this->responses->fromEnvelope(
            JSendEnvelope::success(new AccountResponse([$field => true])),
            200,
            $clear ? ['Set-Cookie' => $this->expiredCookies()] : []
        );
    }

    /**
     * Returns a bounded refresh conflict without changing either cookie
     */
    public function conflict(): ResponseInterface
    {
        return $this->responses->fromEnvelope(AccountResponse::failure('State conflict.'), 409);
    }

    /**
     * Returns only the fixed password field guidance
     */
    public function passwordRefused(): ResponseInterface
    {
        return $this->responses->fromEnvelope(JSendEnvelope::fail(new AccountResponse([
            'fields' => ['body.password' => [AccountPasswordPolicy::GUIDANCE]]
        ])), 422);
    }

    /**
     * Returns expiry headers for the account session and nonce cookies
     *
     * @return list<string>
     */
    private function expiredCookies(): array
    {
        $deletion = '=; Expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0'.AccountTransport::COOKIE_SCOPE;

        return [self::REFRESH_COOKIE.$deletion, AccountTransport::NONCE_COOKIE.$deletion];
    }
}
