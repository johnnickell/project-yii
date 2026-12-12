<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api;

use App\Adapter\Http\Account\AccountPasswordPolicy;
use App\Adapter\Http\Responder\Api\AccountSessionResponder;
use App\Adapter\Persistence\Account\AccountAttemptBudget;
use Closure;
use Fight\AccessControl\Application\AccessControl\RefreshSession\SessionLifecycle;
use Fight\AccessControl\Application\AccessControl\User\Authentication\UserAuthentication;
use Fight\AccessControl\Domain\AccessControl\Audit\AnonymousId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\RateLimitExceeded;
use Fight\Common\Application\Error\Exception\StateConflict;
use LogicException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;
use Throwable;

/**
 * Class AccountMutationAction
 *
 * Dispatches checked cookie mutations to their released lifecycle services.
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
    #[Validation('invitation_activation')]
    public function activate(#[SensitiveParameter] ServerRequestInterface $request): ResponseInterface
    {
        /** @var array{user: UserId, credential: string, password: string} $input */
        $input = $this->validated($request);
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
    #[Validation('login')]
    public function login(#[SensitiveParameter] ServerRequestInterface $request): ResponseInterface
    {
        /** @var array{email: string, password: string, remember: bool} $input */
        $input = $this->validated($request);
        ($this->budget)()->admit('login', $request->getServerParams()['REMOTE_ADDR'] ?? null);
        $tokens = ($this->authentication)()->login($input['email'], $input['password'], $input['remember']);

        return $this->sessionResponse->tokens($tokens, true);
    }

    /**
     * Attempts rotation once; a classified concurrent loser never changes cookies
     */
    #[Validation('empty_account_mutation')]
    public function refresh(#[SensitiveParameter] ServerRequestInterface $request): ResponseInterface
    {
        $this->validated($request);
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
    #[Validation('empty_account_mutation')]
    public function logout(#[SensitiveParameter] ServerRequestInterface $request): ResponseInterface
    {
        $this->validated($request);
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

    /**
     * Returns the checked input or stops a misconfigured route before any writes
     *
     * @return array<string, mixed>
     */
    private function validated(#[SensitiveParameter] ServerRequestInterface $request): array
    {
        $input = $request->getAttribute(Validation::class);
        if (!is_array($input)) {
            throw new LogicException('The matched mutation did not run its validation middleware.');
        }

        return $input;
    }
}
