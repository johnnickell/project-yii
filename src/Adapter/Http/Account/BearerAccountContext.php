<?php

declare(strict_types=1);

namespace App\Adapter\Http\Account;

use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthenticationContext;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthenticationContextProvider;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Auth\Exception\TokenException;
use Fight\Common\Application\Auth\Security\TokenDecoder;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Domain\Exception\DomainException;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionClass;
use SensitiveParameter;

/**
 * Class BearerAccountContext
 *
 * Supplies verified claims from one request, never a client-supplied authority snapshot.
 */
final class BearerAccountContext implements AuthenticationContextProvider
{
    public const int ACCESS_SECONDS = 900;

    private ?AuthenticationContext $verified = null;

    /**
     * Constructs BearerAccountContext
     */
    public function __construct(
        #[SensitiveParameter] private readonly ServerRequestInterface $request,
        private readonly TokenDecoder $tokenDecoder,
        private readonly Clock $clock
    ) {
    }

    /** @inheritDoc */
    public function getAuthenticationContext(): AuthenticationContext
    {
        return $this->verified ??= $this->verify();
    }

    /**
     * Verifies the signed bearer and checks the exact access-token profile
     */
    private function verify(): AuthenticationContext
    {
        $header = $this->request->getHeader('Authorization');
        $format = '/\ABearer ([A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+)\z/i';
        if (count($header) !== 1 || strlen($header[0]) > 2048 || preg_match($format, $header[0], $m) !== 1) {
            throw new AuthenticationRequired();
        }

        // Keep signing setup failure distinct from an invalid bearer.
        $decoder = new ReflectionClass($this->tokenDecoder)->initializeLazyObject($this->tokenDecoder);
        try {
            $claims = $decoder->decode($m[1]);
        } catch (TokenException) {
            throw new AuthenticationRequired();
        }

        $now = $this->clock->now()->getTimestamp();
        $issued = $claims['iat'] ?? null;
        $expires = $claims['exp'] ?? null;
        $user = $claims['sub'] ?? null;
        $session = $claims['sid'] ?? null;
        $version = $claims['auth_version'] ?? null;
        if (
            ($claims['type'] ?? null) !== 'access' || !$issued instanceof DateTimeImmutable
            || !$expires instanceof DateTimeImmutable || $issued->getTimestamp() > $now
            || $expires->getTimestamp() <= $now
            || $expires->getTimestamp() - $issued->getTimestamp() !== self::ACCESS_SECONDS
            || !is_string($user) || !is_string($session) || !is_int($version) || $version < 1
        ) {
            throw new AuthenticationRequired();
        }

        try {
            return new AuthenticationContext(
                UserId::fromString($user),
                RefreshSessionId::fromString($session),
                $version
            );
        } catch (DomainException) {
            throw new AuthenticationRequired();
        }
    }
}
