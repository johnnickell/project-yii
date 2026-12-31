<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\Password;

use App\Adapter\Http\Account\AccountFormRules;
use App\Adapter\Http\Account\AccountOperation;
use App\Adapter\Http\Account\AccountPasswordPolicy;
use App\Adapter\Http\Middleware\Account\CheckedAccountInput;
use App\Adapter\Http\Responder\Api\AccountSessionResponder;
use App\Adapter\Persistence\Account\AccountAttemptBudget;
use Fight\AccessControl\Application\AccessControl\User\PasswordManagement;
use Fight\AccessControl\Domain\AccessControl\Audit\AnonymousId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\StateConflict;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;

/**
 * Class CompletePasswordResetAction
 *
 * Completes recovery using a possession proof, not a bearer or a named permission.
 */
final readonly class CompletePasswordResetAction
{
    /**
     * Constructs CompletePasswordResetAction
     */
    public function __construct(
        private AccountSessionResponder $response,
        private AccountAttemptBudget $budget,
        private AccountPasswordPolicy $passwordPolicy,
        private PasswordManagement $passwordManagement,
        private RefreshSessionRepository $refreshSessionRepository
    ) {
    }

    /**
     * Completes recovery and clears only the target's browser session
     */
    #[AccountOperation('Complete a password reset', 'ResetCompleted', [400, 403, 409, 422, 429], [200])]
    #[Validation('password_reset_completion', rules: [
        ...AccountFormRules::REPLACEMENT,
        [
            'field'      => 'user_id',
            'label'      => 'User',
            'rules'      => 'required|type[string]|exact_length[36]',
            'serverOnly' => true
        ],
        [
            'field'      => 'credential',
            'label'      => 'Credential',
            'rules'      => 'required|type[string]|min_length[1]',
            'serverOnly' => true
        ]
    ])]
    public function handle(#[SensitiveParameter] ServerRequestInterface $request): ResponseInterface
    {
        /** @var array{user: UserId, credential: string, password: string} $input */
        $input = CheckedAccountInput::from($request);
        $this->budget->admit('password_reset_complete', $request->getServerParams()['REMOTE_ADDR'] ?? null);
        if (!$this->passwordPolicy->accepts($input['password'])) {
            return $this->response->passwordRefused();
        }

        $credential = $this->response->credential($request);
        $clear = false;
        if ($credential !== null) {
            $refreshCredential = RefreshCredential::fromString($credential);
            $currentSession = $this->refreshSessionRepository->getByCredential($refreshCredential);
            $session = $currentSession ?? $this->refreshSessionRepository->getByUsedCredential($refreshCredential);
            $clear = $session?->getUserId()->equals($input['user']) === true;
        }

        try {
            $this->passwordManagement->resetPassword(
                $input['user'],
                $input['credential'],
                $input['password'],
                AnonymousId::generate()
            );
        } catch (AuthenticationRequired | StateConflict) {
            throw new StateConflict();
        }

        return $this->response->acknowledged('completed', $clear);
    }
}
