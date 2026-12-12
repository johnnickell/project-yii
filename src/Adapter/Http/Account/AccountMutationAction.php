<?php

declare(strict_types=1);

namespace App\Adapter\Http\Account;

use App\Adapter\Persistence\Account\AccountAttemptBudget;
use Closure;
use Fight\AccessControl\Application\AccessControl\RefreshSession\SessionLifecycle;
use Fight\AccessControl\Application\AccessControl\User\Authentication\UserAuthentication;
use Fight\AccessControl\Domain\AccessControl\Audit\AnonymousId;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\RateLimitExceeded;
use Fight\Common\Application\Error\Exception\StateConflict;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;
use Throwable;

/**
 * Class AccountMutationAction
 *
 * Admits each cookie mutation before resolving its released lifecycle service.
 */
final readonly class AccountMutationAction
{
    /**
     * Constructs AccountMutationAction
     *
     * @phpstan-param Closure(): AccountAttemptBudget $budget
     * @phpstan-param Closure(): AccountPasswordPolicy $passwords
     * @phpstan-param Closure(): UserAuthentication $authentication
     * @phpstan-param Closure(): SessionLifecycle $sessions
     */
    public function __construct(
        private AccountMutationInput $input,
        private AccountSessionResponder $sessionResponse,
        private Closure $budget,
        private Closure $passwords,
        private Closure $authentication,
        private Closure $sessions
    ) {
    }

    /**
     * Exchanges a pending invitation for an ordinary authenticated session
     */
    public function activate(#[SensitiveParameter] ServerRequestInterface $request): ResponseInterface
    {
        $input = $this->input->activation($request);
        ($this->budget)()->admit('activate', $request->getServerParams()['REMOTE_ADDR'] ?? null);
        if (!($this->passwords)()->accepts($input['password'])) {
            return $this->sessionResponse->passwordRefused();
        }

        try {
            $tokens = ($this->authentication)()->activate(
                $input['user'],
                $input['credential'],
                $input['password'],
                actorId: AnonymousId::generate()
            );
        } catch (AuthenticationRequired | StateConflict) {
            throw new StateConflict();
        }

        return $this->sessionResponse->tokens($tokens, true);
    }

    /**
     * Creates one authenticated session with the selected persistence policy
     */
    public function login(#[SensitiveParameter] ServerRequestInterface $request): ResponseInterface
    {
        $input = $this->input->login($request);
        ($this->budget)()->admit('login', $request->getServerParams()['REMOTE_ADDR'] ?? null);
        $tokens = ($this->authentication)()->login($input['email'], $input['password'], $input['remember']);

        return $this->sessionResponse->tokens($tokens, true);
    }

    /**
     * Attempts rotation once; a classified concurrent loser never changes cookies
     */
    public function refresh(#[SensitiveParameter] ServerRequestInterface $request): ResponseInterface
    {
        $this->input->emptyMutation($request);
        try {
            ($this->budget)()->admit('refresh', $request->getServerParams()['REMOTE_ADDR'] ?? null);
            $credential = $this->sessionResponse->credential($request);
            if ($credential === null) {
                return $this->sessionResponse->clear(401);
            }

            $tokens = ($this->sessions)()->refresh($credential, AnonymousId::generate())->getTokenSet();

            if ($tokens === null) {
                return $this->sessionResponse->conflict();
            }

            return $this->sessionResponse->tokens($tokens, false);
        } catch (RateLimitExceeded $failure) {
            throw $failure;
        } catch (AuthenticationRequired) {
            return $this->sessionResponse->clear(401);
        } catch (Throwable) {
            return $this->sessionResponse->clear(500);
        }
    }

    /**
     * Ends the presented session without disclosing whether it existed
     */
    public function logout(#[SensitiveParameter] ServerRequestInterface $request): ResponseInterface
    {
        $this->input->emptyMutation($request);
        try {
            ($this->budget)()->admit('logout', $request->getServerParams()['REMOTE_ADDR'] ?? null);
            $credential = $this->sessionResponse->credential($request);
            if ($credential !== null) {
                ($this->sessions)()->logout($credential, AnonymousId::generate());
            }
        } catch (RateLimitExceeded $failure) {
            throw $failure;
        } catch (AuthenticationRequired) {
            // Refusal is indistinguishable from logout of an absent session.
        } catch (StateConflict) {
            return $this->sessionResponse->clear(409);
        } catch (Throwable) {
            return $this->sessionResponse->clear(500);
        }

        return $this->sessionResponse->clear(200);
    }
}
