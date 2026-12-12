<?php

declare(strict_types=1);

namespace App\Adapter\Http\Middleware\Account;

use App\Adapter\Http\Account\AccountTransport;
use App\Adapter\Http\Action\Api\AccountMutationAction;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\InvalidInput;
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
    public function __construct(private AccountTransport $transport, private Clock $clock)
    {
    }

    /**
     * Runs the matched action's declared validation before handing it the checked input
     */
    public function prepare(ServerRequestInterface $request, string $operation): ServerRequestInterface
    {
        $metadata = new ReflectionMethod(AccountMutationAction::class, $operation)->getAttributes(Validation::class);
        $form = ($metadata[0] ?? null)?->newInstance()->formName() ?? '';
        $validators = [
            'login'                  => $this->login(...),
            'invitation_activation'  => $this->activation(...),
            'empty_account_mutation' => $this->emptyMutation(...)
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
        $input = $this->object($request, 32768);
        $id = $input->user_id ?? null;
        $credential = $input->credential ?? null;
        $password = $input->password ?? null;
        if (
            count(get_object_vars($input)) !== 4 || !is_string($id) || strlen($id) !== 36
            || !is_string($credential) || $credential === '' || mb_strlen($credential, 'UTF-8') > 512
            || !is_string($password) || ($input->password_confirmation ?? null) !== $password
            || mb_strlen($password, 'UTF-8') < 8 || mb_strlen($password, 'UTF-8') > 128
        ) {
            throw new InvalidInput();
        }

        try {
            $user = UserId::fromString($id);
        } catch (DomainException) {
            throw new InvalidInput();
        }

        return ['user' => $user, 'credential' => $credential, 'password' => $password];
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
     * Reads one bounded JSON object with unique property names after CSRF admission
     */
    private function object(#[SensitiveParameter] ServerRequestInterface $request, int $limit): stdClass
    {
        $this->transport->assertMutation($request, $this->clock->now()->getTimestamp());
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
