<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api;

use App\Adapter\Http\Account\AccountTransport;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalPermission;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalRole;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\Common\Adapter\Http\Psr17\JSendResponseFactory;
use Fight\Common\Application\Http\JSend\JSendEnvelope;
use Psr\Http\Message\ResponseInterface;

/**
 * Class AccountReadResponder
 */
final readonly class AccountReadResponder
{
    /**
     * Constructs AccountReadResponder
     */
    public function __construct(private JSendResponseFactory $responses)
    {
    }

    /**
     * Returns a safe read outcome
     *
     * @param ApiResponseData $view
     * @param array<string, string> $headers
     */
    public function respond(ApiResponseData $view, array $headers = []): ResponseInterface
    {
        return $this->responses->fromEnvelope(JSendEnvelope::success($view), 200, $headers);
    }

    /**
     * Returns the proof and sets a nonce cookie only when one was issued
     *
     * @param array{proof: string, expires_at: int} $proof
     */
    public function csrf(array $proof, ?string $newNonce): ResponseInterface
    {
        $headers = $newNonce === null ? [] : ['Set-Cookie' => AccountTransport::newNonceCookie($newNonce)];

        return $this->respond(new ApiResponseData($proof), $headers);
    }

    /**
     * Projects the current package principal without disclosing account internals
     */
    public function identity(User $user, AuthenticatedUserPrincipal $principal): ApiResponseData
    {
        $roles = array_map(
            static fn (PrincipalRole $role): string => $role->getName()->toString(),
            $principal->getRoles()
        );
        $permissions = array_map(
            static fn (PrincipalPermission $permission): string => $permission->getName()->toString(),
            $principal->getPermissions()
        );
        sort($roles, SORT_STRING);
        sort($permissions, SORT_STRING);

        return new ApiResponseData([
            'user_id'     => $user->getId()->toString(),
            'email'       => $user->getEmail()->toString(),
            'roles'       => $roles,
            'permissions' => $permissions
        ]);
    }
}
