<?php

declare(strict_types=1);

namespace App\Adapter\Http\Account;

use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\Common\Adapter\Http\Psr17\JSendResponseFactory;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Http\JSend\JSendEnvelope;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Router\CurrentRoute;

/**
 * Class PublicAccountAction
 *
 * Reads public account metadata without performing account lookup or writes.
 */
final readonly class PublicAccountAction
{
    /**
     * Constructs PublicAccountAction
     */
    public function __construct(
        private AccountTransport $transport,
        private JSendResponseFactory $responses,
        private Clock $clock
    ) {
    }

    /**
     * Issues a nonce-bound proof; the nonce itself is present only in the cookie
     */
    public function csrf(ServerRequestInterface $request): ResponseInterface
    {
        $this->transport->assertRead($request);
        $nonce = $this->transport->nonce($request);
        $headers = [];
        if ($nonce === null) {
            $nonce = bin2hex(random_bytes(32));
            $attributes = '; Path=/api/v1/auth; Secure; HttpOnly; SameSite=Strict';
            $headers['Set-Cookie'] = AccountTransport::NONCE_COOKIE.'='.$nonce.$attributes;
        }

        $proof = $this->transport->proof($nonce, $this->clock->now()->getTimestamp());

        return $this->responses->fromEnvelope(JSendEnvelope::success(new AccountResponse($proof)), 200, $headers);
    }

    /**
     * Returns only the named public form contract
     */
    public function form(ServerRequestInterface $request, CurrentRoute $route): ResponseInterface
    {
        $this->transport->assertRead($request);
        $name = $route->getArgument('formName');
        $fields = match ($name) {
            'login' => ['email' => $this->field('email', 1, 254), 'password' => $this->field('password', 1, 128)],
            'password_reset_request' => ['email' => $this->field('email', 1, 254)],
            'invitation_activation', 'password_reset_completion' => $this->replacement(),
            'password_change' => [
                'current_password' => $this->field('currentPassword', 1, 128), ...$this->replacement()
            ],
            default => throw new ResourceNotFound(),
        };
        $schema = ['schema_version' => 1, 'form_name' => $name, 'fields' => $fields];
        $schema['revision'] = hash('sha256', json_encode($schema, JSON_THROW_ON_ERROR));

        return $this->responses->fromEnvelope(JSendEnvelope::success(new AccountResponse($schema)), 200);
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
