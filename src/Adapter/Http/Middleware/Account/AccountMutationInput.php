<?php

declare(strict_types=1);

namespace App\Adapter\Http\Middleware\Account;

use App\Adapter\Http\Account\AccountTransport;
use App\Adapter\Http\Action\Api\AccountMutationAction;
use App\Adapter\Http\Action\Api\Password\PasswordRecoveryAction;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Validation\Exception\ValidationException;
use Fight\Common\Application\Validation\ValidationService;
use Fight\Common\Domain\Exception\DomainException;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use JsonException;
use LogicException;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionMethod;
use SensitiveParameter;
use stdClass;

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
        ServerRequestInterface $request,
        string $operation,
        string $action = AccountMutationAction::class
    ): ServerRequestInterface {
        $metadata = new ReflectionMethod($action, $operation)->getAttributes(Validation::class);
        $validation = ($metadata[0] ?? null)?->newInstance();
        $form = $validation?->formName() ?? '';
        $validators = [
            'login'                     => $this->login(...),
            'invitation_activation'     => $this->activation(...),
            'empty_account_mutation'    => $this->emptyMutation(...),
            'password_change'           => $this->changePassword(...),
            'password_reset_request'    => fn (ServerRequestInterface $input): array =>
                $this->resetRequest($input, $validation?->rules() ?? []),
            'password_reset_completion' => $this->resetCompletion(...)
        ];
        $validate = $validators[$form] ?? throw new LogicException('Account mutation validation is not configured.');

        return $request->withAttribute(Validation::class, $validate($request));
    }

    /**
     * Validates a canonical email, the original password, and an explicit remember choice
     *
     * @return array{email: string, password: string, remember: bool}
     */
    public function login(#[SensitiveParameter] ServerRequestInterface $request): array
    {
        $input = $this->object($request, 2048);
        $email = $input->email ?? null;
        $password = $input->password ?? null;
        $remember = $input->remember ?? null;
        if (
            count(get_object_vars($input)) !== 3 || !is_string($email) || strlen($email) > 254
            || !is_string($password) || $password === '' || mb_strlen($password, 'UTF-8') > 128
            || !is_bool($remember)
        ) {
            throw new InvalidInput();
        }

        try {
            if (EmailAddress::fromString($email)->canonical() !== $email) {
                throw new InvalidInput();
            }
        } catch (DomainException) {
            throw new InvalidInput();
        }

        return ['email' => $email, 'password' => $password, 'remember' => $remember];
    }

    /**
     * Validates an invitation possession proof and a confirmed replacement password
     *
     * @return array{user: UserId, credential: string, password: string}
     */
    public function activation(#[SensitiveParameter] ServerRequestInterface $request): array
    {
        return $this->redemption($this->object($request, 32768), false);
    }

    /**
     * Requires an empty JSON object for a cookie-only operation
     *
     * @return array{}
     */
    public function emptyMutation(#[SensitiveParameter] ServerRequestInterface $request): array
    {
        if (get_object_vars($this->object($request, 2048)) !== []) {
            throw new InvalidInput();
        }

        return [];
    }

    /**
     * Maps a replacement and confirmation after bearer, JSON transport and budget admission
     *
     * @return array{currentPassword: string, newPassword: string}
     */
    private function changePassword(#[SensitiveParameter] ServerRequestInterface $request): array
    {
        $input = $this->decode($request, 32768);
        $currentPassword = $input->current_password ?? null;
        if (
            count(get_object_vars($input)) !== 3 || !is_string($currentPassword) || $currentPassword === ''
            || mb_strlen($currentPassword, 'UTF-8') > 128
        ) {
            throw new InvalidInput();
        }

        return ['currentPassword' => $currentPassword, 'newPassword' => $this->confirmed($input)];
    }

    /**
     * Maps the canonical recovery destination without reading any account state
     *
     * @phpstan-param array<int, array{field: string, label: string, rules: string}> $rules
     *
     * @return array{email: EmailAddress}
     */
    private function resetRequest(#[SensitiveParameter] ServerRequestInterface $request, array $rules): array
    {
        $input = get_object_vars($this->object($request, 2048));
        if (count($input) !== 1 || !array_key_exists('email', $input)) {
            throw new InvalidInput();
        }

        try {
            $this->validation->validate($input, $rules);
        } catch (ValidationException) {
            throw new InvalidInput();
        }
        $email = $input['email'];
        // Common measures characters; the existing wire contract also caps encoded bytes.
        if (!is_string($email) || strlen($email) > PasswordRecoveryAction::RESET_EMAIL_LIMIT) {
            throw new InvalidInput();
        }

        try {
            $canonical = EmailAddress::fromString($email);
        } catch (DomainException) {
            throw new InvalidInput();
        }

        if ($canonical->canonical() !== $email) {
            throw new InvalidInput();
        }

        return ['email' => $canonical];
    }

    /**
     * Maps a reset possession proof after cookie admission
     *
     * @return array{user: UserId, credential: string, password: string}
     */
    private function resetCompletion(#[SensitiveParameter] ServerRequestInterface $request): array
    {
        return $this->redemption($this->object($request, 32768), true);
    }

    /**
     * Maps the common redemption fields with operation-specific credential lengths
     *
     * @return array{user: UserId, credential: string, password: string}
     */
    private function redemption(#[SensitiveParameter] stdClass $input, bool $reset): array
    {
        $id = $input->user_id ?? null;
        $credential = $input->credential ?? null;
        if (
            count(get_object_vars($input)) !== 4 || !is_string($id) || strlen($id) !== 36
            || !is_string($credential) || $credential === ''
            || ($reset ? strlen($credential) > 4096 : mb_strlen($credential, 'UTF-8') > 512)
        ) {
            throw new InvalidInput();
        }

        try {
            $user = UserId::fromString($id);
        } catch (DomainException) {
            throw new InvalidInput();
        }

        return ['user' => $user, 'credential' => $credential, 'password' => $this->confirmed($input)];
    }

    /**
     * Returns the checked candidate exactly as submitted
     */
    private function confirmed(#[SensitiveParameter] stdClass $input): string
    {
        $password = $input->password ?? null;
        if (
            !is_string($password) || ($input->password_confirmation ?? null) !== $password
            || mb_strlen($password, 'UTF-8') < 8 || mb_strlen($password, 'UTF-8') > 128
        ) {
            throw new InvalidInput();
        }

        return $password;
    }

    /**
     * Reads one bounded JSON object with unique property names after CSRF admission
     */
    private function object(#[SensitiveParameter] ServerRequestInterface $request, int $limit): stdClass
    {
        $this->transport->assertMutation($request, $this->clock->now()->getTimestamp());

        return $this->decode($request, $limit);
    }

    /**
     * Decodes one bounded object, rejecting repeated source keys
     */
    private function decode(#[SensitiveParameter] ServerRequestInterface $request, int $limit): stdClass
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

        try {
            $object = json_decode($body, false, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidInput();
        }

        // Count source keys because decoding silently overwrites duplicate keys, including escaped equivalents.
        $stringToken = <<<'REGEX'
        ~"(?:[^"\\]++|\\.)*+"(\s*:)?~s
        REGEX;
        if (
            !$object instanceof stdClass || preg_match_all($stringToken, $body, $tokens) === false
            || count(array_filter($tokens[1])) !== count(get_object_vars($object))
        ) {
            throw new InvalidInput();
        }

        return $object;
    }
}
