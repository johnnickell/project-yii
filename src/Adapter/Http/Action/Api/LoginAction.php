<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api;

use App\Adapter\Http\Account\AccountOperation;
use App\Adapter\Http\Middleware\Account\CheckedAccountInput;
use App\Adapter\Http\Responder\Api\AccountSessionResponder;
use App\Adapter\Persistence\Account\AccountAttemptBudget;
use Fight\AccessControl\Application\AccessControl\User\Authentication\UserAuthentication;
use Fight\Common\Application\Attribute\Validation;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;

/**
 * Class LoginAction
 *
 * Signs in after same-origin and CSRF admission, without an existing principal.
 */
final readonly class LoginAction
{
    /**
     * Constructs LoginAction
     */
    public function __construct(
        private AccountSessionResponder $responder,
        private AccountAttemptBudget $budget,
        private UserAuthentication $authentication
    ) {
    }

    /**
     * Creates one authenticated session with the selected persistence policy
     */
    #[AccountOperation('Sign in', 'Access', [400, 401, 403, 429], [200])]
    #[Validation('login')]
    public function handle(#[SensitiveParameter] ServerRequestInterface $request): ResponseInterface
    {
        /** @var array{email: string, password: string, remember: bool} $input */
        $input = CheckedAccountInput::from($request);
        $this->budget->admit('login', $request->getServerParams()['REMOTE_ADDR'] ?? null);
        $tokens = $this->authentication->login($input['email'], $input['password'], $input['remember']);

        return $this->responder->tokens($tokens, true);
    }
}
