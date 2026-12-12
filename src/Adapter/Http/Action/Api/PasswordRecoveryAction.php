<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api;

use App\Adapter\Http\Account\AccountPasswordPolicy;
use App\Adapter\Http\Responder\Api\AccountSessionResponder;
use App\Adapter\Persistence\Account\AccountAttemptBudget;
use App\Adapter\Persistence\Account\Repository\AccountRefreshSessions;
use Closure;
use Fight\AccessControl\Application\AccessControl\User\PasswordManagement;
use Fight\AccessControl\Domain\AccessControl\Audit\AnonymousId;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\Command\RequestPasswordReset;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\SynchronousCommandBus;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;

/**
 * Class PasswordRecoveryAction
 *
 * Admits cookie mutations without authenticating the caller as the recovery target.
 */
final readonly class PasswordRecoveryAction
{
    /**
     * Constructs PasswordRecoveryAction
     *
     * @phpstan-param Closure(): SynchronousCommandBus $commands
     * @phpstan-param Closure(): AccountPasswordPolicy $policy
     * @phpstan-param Closure(): PasswordManagement $passwords
     * @phpstan-param Closure(): AccountRefreshSessions $sessions
     */
    public function __construct(
        private AccountSessionResponder $response,
        private AccountAttemptBudget $budget,
        private Closure $commands,
        private Closure $policy,
        private Closure $passwords,
        private Closure $sessions
    ) {
    }

    /**
     * Returns an acknowledgement without exposing whether recovery work was created
     */
    #[Validation('password_reset_request')]
    public function request(#[SensitiveParameter] ServerRequestInterface $request): ResponseInterface
    {
        /** @var array{email: EmailAddress} $input */
        $input = $this->checked($request);
        $this->budget->admit('password_reset', $request->getServerParams()['REMOTE_ADDR'] ?? null, $input['email']);
        $start = hrtime(true);
        try {
            ($this->commands)()->execute(new RequestPasswordReset($input['email']));
        } catch (StateConflict) {
            // A superseded issuance cannot reveal the account's eligibility.
        } finally {
            $remaining = 250_000_000 - max(0, hrtime(true) - $start);
            if ($remaining > 0) {
                usleep((int) ceil($remaining / 1000));
            }
        }

        return $this->response->acknowledged('accepted');
    }

    /**
     * Completes recovery and clears only the target's browser session
     */
    #[Validation('password_reset_completion')]
    public function complete(#[SensitiveParameter] ServerRequestInterface $request): ResponseInterface
    {
        /** @var array{user: UserId, credential: string, password: string} $input */
        $input = $this->checked($request);
        $this->budget->admit('password_reset_complete', $request->getServerParams()['REMOTE_ADDR'] ?? null);
        if (!($this->policy)()->accepts($input['password'])) {
            return $this->response->passwordRefused();
        }

        $credential = $this->response->credential($request);
        $clear = false;
        if ($credential !== null) {
            $sessions = ($this->sessions)();
            $refresh = RefreshCredential::fromString($credential);
            $session = $sessions->getByCredential($refresh) ?? $sessions->getByUsedCredential($refresh);
            $clear = $session?->getUserId()->equals($input['user']) === true;
        }

        try {
            ($this->passwords)()->resetPassword(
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

    /**
     * Fails closed if a route failed to attach checked recovery input
     *
     * @return array<string, mixed>
     */
    private function checked(#[SensitiveParameter] ServerRequestInterface $request): array
    {
        $input = $request->getAttribute(Validation::class);
        if (!is_array($input)) {
            throw new LogicException('The matched recovery action did not run validation.');
        }

        return $input;
    }
}
