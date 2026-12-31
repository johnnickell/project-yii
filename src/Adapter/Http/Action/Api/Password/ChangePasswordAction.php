<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\Password;

use App\Adapter\Http\Account\AccountFormRules;
use App\Adapter\Http\Account\AccountOperation;
use App\Adapter\Http\Account\AccountPasswordPolicy;
use App\Adapter\Http\Middleware\Account\CheckedAccountInput;
use App\Adapter\Http\Middleware\Account\PasswordChangeAdmission;
use App\Adapter\Http\Responder\Api\AccountSessionResponder;
use Fight\AccessControl\Application\AccessControl\User\PasswordManagement;
use Fight\AccessControl\Domain\AccessControl\User\Exception\CurrentPasswordMismatch;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\StateConflict;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;

/**
 * Class ChangePasswordAction
 *
 * Changes only the live bearer principal's password, with no named permission or client-supplied target.
 */
final readonly class ChangePasswordAction
{
    /**
     * Constructs ChangePasswordAction
     */
    public function __construct(
        private AccountSessionResponder $response,
        private AccountPasswordPolicy $passwordPolicy,
        private PasswordManagement $passwordManagement
    ) {
    }

    /**
     * Exchanges the current password for the admitted replacement
     */
    #[AccountOperation('Change a password', 'PasswordChanged', [400, 401, 403, 409, 422, 429], [200])]
    #[Validation('password_change', rules: [
        [
            'field'  => 'current_password',
            'label'  => 'currentPassword',
            'rules'  => 'required|type[string]|min_length[1]|max_length[128]',
            'errors' => [
                'required'   => 'Enter your currentPassword.',
                'type'       => 'Enter text.',
                'min_length' => 'Enter your currentPassword.',
                'max_length' => 'Enter no more than 128 characters.'
            ]
        ],
        ...AccountFormRules::REPLACEMENT
    ])]
    public function handle(#[SensitiveParameter] ServerRequestInterface $request): ResponseInterface
    {
        $userId = $request->getAttribute(PasswordChangeAdmission::class);
        if (!$userId instanceof UserId) {
            throw new AuthenticationRequired();
        }

        /** @var array{currentPassword: string, newPassword: string} $input */
        $input = CheckedAccountInput::from($request);
        if (!$this->passwordPolicy->accepts($input['newPassword'])) {
            return $this->response->passwordRefused();
        }

        try {
            $this->passwordManagement->changePassword($userId, $input['currentPassword'], $input['newPassword']);
        } catch (CurrentPasswordMismatch) {
            throw new StateConflict();
        }

        return $this->response->acknowledged('changed', true);
    }
}
