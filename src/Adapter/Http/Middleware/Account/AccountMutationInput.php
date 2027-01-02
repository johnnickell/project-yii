<?php

declare(strict_types=1);

namespace App\Adapter\Http\Middleware\Account;

use App\Adapter\Http\Account\AccountFormRules;
use App\Adapter\Http\Account\AccountTransport;
use App\Adapter\Http\Action\Api\ActivateInvitationAction;
use App\Adapter\Http\Action\Api\InvitePendingUserAction;
use App\Adapter\Http\Action\Api\LoginAction;
use App\Adapter\Http\Action\Api\Password\ChangePasswordAction;
use App\Adapter\Http\Action\Api\Password\CompletePasswordResetAction;
use App\Adapter\Http\Action\Api\Password\RequestPasswordResetAction;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Validation\Data\JsonObjectDecoder;
use Fight\Common\Application\Validation\Exception\ValidationException;
use Fight\Common\Application\Validation\ValidationService;
use Fight\Common\Domain\Exception\DomainException;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionMethod;
use SensitiveParameter;

/**
 * Class AccountMutationInput
 *
 * Maps bounded, same-origin account input after browser admission.
 */
final readonly class AccountMutationInput
{
    /**
     * Constructs AccountMutationInput
     */
    public function __construct(
        private AccountTransport $transport,
        private Clock $clock,
        private ValidationService $validation = new ValidationService()
    ) {
    }

    /**
     * Runs the matched action's declared validation before handing it the checked input
     *
     * @phpstan-param class-string $action
     */
    public function prepare(
        #[SensitiveParameter] ServerRequestInterface $request,
        string $action
    ): ServerRequestInterface {
        $metadata = new ReflectionMethod($action, 'handle')->getAttributes(Validation::class);
        $declaration = ($metadata[0] ?? throw new LogicException('Account mutation validation is not configured.'))
            ->newInstance();
        if ($action === InvitePendingUserAction::class) {
            $this->transport->assertJsonMutation($request);
        } elseif ($action !== ChangePasswordAction::class) {
            $this->transport->assertMutation($request, $this->clock->now()->getTimestamp());
        }

        $limit = match ($action) {
            ActivateInvitationAction::class, ChangePasswordAction::class, CompletePasswordResetAction::class => 32768,
            default => 2048
        };
        $input = JsonObjectDecoder::decode($this->readBody($request, $limit));
        try {
            $checked = $this->validation->validateDeclared($input, $declaration)->toArray();
        } catch (ValidationException) {
            // Keep the existing generic public error, including for private fields.
            throw new InvalidInput();
        }

        try {
            $mapped = match ($action) {
                LoginAction::class => [
                    'email'    => $this->canonicalEmail($checked['email'])->toString(),
                    'password' => $checked['password'],
                    'remember' => $checked['remember']
                ],
                InvitePendingUserAction::class => [
                    'email' => $this->canonicalEmail($checked['email'], requireCanonical: false)
                ],
                RequestPasswordResetAction::class => ['email' => $this->canonicalEmail($checked['email'])],
                ActivateInvitationAction::class, CompletePasswordResetAction::class => [
                    'user'       => UserId::fromString($checked['user_id']),
                    'credential' => $checked['credential'],
                    'password'   => $checked['password']
                ],
                ChangePasswordAction::class => [
                    'currentPassword' => $checked['current_password'], 'newPassword' => $checked['password']
                ],
                default => $checked
            };
        } catch (DomainException) {
            throw new InvalidInput();
        }

        // The reset proof limit is in bytes rather than Unicode characters.
        if ($action === CompletePasswordResetAction::class && strlen($checked['credential']) > 4096) {
            throw new InvalidInput();
        }

        return $request->withAttribute(Validation::class, $mapped);
    }

    /**
     * Enforces the wire byte limit and returns a validated canonical address
     */
    private function canonicalEmail(#[SensitiveParameter] string $email, bool $requireCanonical = true): EmailAddress
    {
        if (strlen($email) > AccountFormRules::EMAIL_LIMIT) {
            throw new InvalidInput();
        }
        $address = EmailAddress::fromString($email);
        $canonical = $address->canonical();
        if ($requireCanonical && $canonical !== $email) {
            throw new InvalidInput();
        }

        return $canonical === $email ? $address : EmailAddress::fromString($canonical);
    }

    /**
     * Reads up to one byte beyond the host's limit without trusting the advertised size
     */
    private function readBody(#[SensitiveParameter] ServerRequestInterface $request, int $limit): string
    {
        $stream = $request->getBody();
        $body = '';
        while (!$stream->eof() && strlen($body) <= $limit) {
            $chunk = $stream->read($limit + 1 - strlen($body));
            if ($chunk === '') {
                break;
            }

            $body .= $chunk;
        }

        if (strlen($body) > $limit || !$stream->eof()) {
            throw new InvalidInput();
        }

        return $body;
    }
}
