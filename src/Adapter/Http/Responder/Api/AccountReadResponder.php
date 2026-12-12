<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api;

use App\Adapter\Http\Account\AccountTransport;
use App\Adapter\Http\Action\Api\Password\RequestPasswordResetAction;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalPermission;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalRole;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\Common\Adapter\Http\Psr17\JSendResponseFactory;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Http\JSend\JSendEnvelope;
use Fight\Common\Application\Validation\RulesParser;
use Psr\Http\Message\ResponseInterface;
use ReflectionMethod;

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
        $fields = match ($name) {
            'login' => ['email' => $this->field('email', 1, 254), 'password' => $this->field('password', 1, 128)],
            'password_reset_request' => $this->passwordResetFields(),
            'invitation_activation', 'password_reset_completion' => $this->replacement(),
            'password_change' => [
                'current_password' => $this->field('currentPassword', 1, 128), ...$this->replacement()
            ],
            default => throw new ResourceNotFound(),
        };
        $schema = ['schema_version' => 1, 'form_name' => $name, 'fields' => $fields];
        $schema['revision'] = hash('sha256', json_encode($schema, JSON_THROW_ON_ERROR));

        return $this->respond(new AccountResponse($schema));
    }

    /**
     * Projects the reset request's declared public rules into the existing client schema
     *
     * @return array<string, array{client_field: string, rules: list<array<string, mixed>>}>
     */
    private function passwordResetFields(): array
    {
        $method = new ReflectionMethod(RequestPasswordResetAction::class, 'handle');
        $validation = $method->getAttributes(Validation::class)[0]->newInstance();
        $fields = [];
        foreach (RulesParser::parse($validation->rules()) as $field => $rules) {
            $fields[$field] = ['client_field' => $field, 'rules' => []];
            foreach ($rules as $rule) {
                if (in_array($rule['type'], ['Required', 'Type', 'MinLength', 'MaxLength'], true)) {
                    $fields[$field]['rules'][] = [
                        'type'       => $rule['type'],
                        'args'       => $rule['args'],
                        'message'    => $rule['error'],
                        'depends_on' => []
                    ];
                }
            }
        }

        return $fields;
    }

    /**
     * Describes the replacement and confirmation fields without credential-link inputs
     *
     * @return array<string, array{client_field: string, rules: list<array<string, mixed>>}>
     */
    private function replacement(): array
    {
        $confirmation = $this->field('passwordConfirmation', 8, 128);
        $confirmation['rules'][] = [
            'type'       => 'Same',
            'args'       => ['password'],
            'message'    => 'The passwords must match.',
            'depends_on' => ['password']
        ];

        return ['password' => $this->field('password', 8, 128), 'password_confirmation' => $confirmation];
    }

    /**
     * Describes the public string validation rules
     *
     * @return array{client_field: string, rules: list<array<string, mixed>>}
     */
    private function field(string $name, int $min, int $max): array
    {
        $minimum = $min === 1 ? 'Enter your '.$name.'.' : 'Enter at least '.$min.' characters.';

        return ['client_field' => $name, 'rules' => [
            ['type' => 'Required', 'args' => [], 'message' => 'Enter your '.$name.'.', 'depends_on' => []],
            ['type' => 'Type', 'args' => ['string'], 'message' => 'Enter text.', 'depends_on' => []],
            ['type' => 'MinLength', 'args' => [(string) $min], 'message' => $minimum, 'depends_on' => []],
            [
                'type'       => 'MaxLength',
                'args'       => [(string) $max],
                'message'    => 'Enter no more than '.$max.' characters.',
                'depends_on' => []
            ]
        ]];
    }
}
