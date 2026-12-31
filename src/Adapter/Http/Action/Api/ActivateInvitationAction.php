<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api;

use App\Adapter\Http\Account\AccountFormRules;
use App\Adapter\Http\Account\AccountOperation;
use App\Adapter\Http\Account\AccountPasswordPolicy;
use App\Adapter\Http\Middleware\Account\CheckedAccountInput;
use App\Adapter\Http\Responder\Api\AccountSessionResponder;
use App\Adapter\Persistence\Account\AccountAttemptBudget;
use Fight\AccessControl\Application\AccessControl\User\Authentication\UserAuthentication;
use Fight\AccessControl\Domain\AccessControl\Audit\AnonymousId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\StateConflict;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;

/**
 * Class ActivateInvitationAction
 *
 * Redeems a possession proof, without an existing principal.
 */
final readonly class ActivateInvitationAction
{
    /**
     * Constructs ActivateInvitationAction
     */
    public function __construct(
        private AccountSessionResponder $responder,
        private AccountAttemptBudget $budget,
        private AccountPasswordPolicy $passwordPolicy,
        private UserAuthentication $authentication
    ) {
    }

    /**
     * Exchanges a pending invitation for an ordinary authenticated session
     */
    #[AccountOperation('Activate an invitation', 'Access', [400, 403, 409, 422, 429], [200])]
    #[Validation('invitation_activation', rules: [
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
            'rules'      => 'required|type[string]|min_length[1]|max_length[512]',
            'serverOnly' => true
        ]
    ])]
    public function handle(#[SensitiveParameter] ServerRequestInterface $request): ResponseInterface
    {
        /** @var array{user: UserId, credential: string, password: string} $input */
        $input = CheckedAccountInput::from($request);
        $this->budget->admit('activate', $request->getServerParams()['REMOTE_ADDR'] ?? null);
        if (!$this->passwordPolicy->accepts($input['password'])) {
            return $this->responder->passwordRefused();
        }

        try {
            $tokens = $this->authentication->activate(
                $input['user'],
                $input['credential'],
                $input['password'],
                actorId: AnonymousId::generate()
            );
        } catch (AuthenticationRequired | StateConflict) {
            throw new StateConflict();
        }

        return $this->responder->tokens($tokens, true);
    }
}
