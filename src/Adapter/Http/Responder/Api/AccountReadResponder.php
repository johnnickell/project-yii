<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api;

use App\Adapter\Http\Account\AccountTransport;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalPermission;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalRole;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\Common\Adapter\Http\Psr17\JSendResponseFactory;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Http\JSend\JSendEnvelope;
use Psr\Http\Message\ResponseInterface;

/**
 * Class AccountReadResponder
 */
final readonly class AccountReadResponder
{
    public const string FORM_DIRECTORY = 'resources/validations';

    /**
     * Constructs AccountReadResponder
     */
    public function __construct(private JSendResponseFactory $responses)
    {
    }

    /**
     * Returns a safe read outcome
     *
     * @param AccountResponse $view
     * @param array<string, string> $headers
     */
    public function respond(AccountResponse $view, array $headers = []): ResponseInterface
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

        return $this->respond(new AccountResponse($proof), $headers);
    }

    /**
     * Projects the current package principal without disclosing account internals
     */
    public function identity(User $user, AuthenticatedUserPrincipal $principal): AccountResponse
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

        return new AccountResponse([
            'user_id'     => $user->getId()->toString(),
            'email'       => $user->getEmail()->toString(),
            'roles'       => $roles,
            'permissions' => $permissions
        ]);
    }

    /**
     * Returns only a known public form schema
     */
    public function form(?string $name): ResponseInterface
    {
        if ($name === null || !preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $name)) {
            throw new ResourceNotFound();
        }
        $file = dirname(__DIR__, 5).'/'.self::FORM_DIRECTORY.'/'.$name.'.validations.json';
        if (!is_file($file)) {
            throw new ResourceNotFound();
        }

        return $this->respond(new AccountResponse(json_decode(
            @file_get_contents($file) ?: '',
            true,
            flags: JSON_THROW_ON_ERROR
        )));
    }
}
