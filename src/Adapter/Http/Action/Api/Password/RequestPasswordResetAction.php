<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\Password;

use App\Adapter\Http\Account\AccountOperation;
use App\Adapter\Http\Middleware\Account\CheckedAccountInput;
use App\Adapter\Http\Responder\Api\AccountSessionResponder;
use App\Adapter\Persistence\Account\AccountAttemptBudget;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\Command\RequestPasswordReset;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;

/**
 * Class RequestPasswordResetAction
 *
 * Requests recovery without authenticating the caller as the target.
 */
final readonly class RequestPasswordResetAction
{
    public const int RESET_EMAIL_LIMIT = 254;

    /**
     * Constructs RequestPasswordResetAction
     */
    public function __construct(
        private AccountSessionResponder $response,
        private AccountAttemptBudget $budget,
        private CommandBus $commandBus
    ) {
    }

    /**
     * Returns an acknowledgement without exposing whether recovery work was created
     */
    #[AccountOperation('Acknowledge a reset request', 'ResetAccepted', [400, 403, 429])]
    #[Validation('password_reset_request', rules: [[
        'field'  => 'email',
        'label'  => 'email',
        'rules'  => 'required|type[string]|min_length[1]|max_length['.self::RESET_EMAIL_LIMIT.']',
        'errors' => [
            'required'   => 'Enter your email.',
            'type'       => 'Enter text.',
            'min_length' => 'Enter your email.',
            'max_length' => 'Enter no more than '.self::RESET_EMAIL_LIMIT.' characters.'
        ]
    ]])]
    public function handle(#[SensitiveParameter] ServerRequestInterface $request): ResponseInterface
    {
        /** @var array{email: EmailAddress} $input */
        $input = CheckedAccountInput::from($request);
        $this->budget->admit('password_reset', $request->getServerParams()['REMOTE_ADDR'] ?? null, $input['email']);
        $startedAtNanoseconds = hrtime(true);
        try {
            $this->commandBus->execute(new RequestPasswordReset($input['email']));
        } catch (StateConflict) {
            // A superseded issuance cannot reveal the account's eligibility.
        } finally {
            $remainingNanoseconds = 250_000_000 - max(0, hrtime(true) - $startedAtNanoseconds);
            if ($remainingNanoseconds > 0) {
                usleep((int) ceil($remainingNanoseconds / 1000));
            }
        }

        return $this->response->acknowledged('accepted');
    }
}
