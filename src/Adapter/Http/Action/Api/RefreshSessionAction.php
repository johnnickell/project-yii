<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api;

use App\Adapter\Http\Account\AccountOperation;
use App\Adapter\Http\Middleware\Account\CheckedAccountInput;
use App\Adapter\Http\Responder\Api\AccountSessionResponder;
use App\Adapter\Persistence\Account\AccountAttemptBudget;
use Fight\AccessControl\Application\AccessControl\RefreshSession\SessionLifecycle;
use Fight\AccessControl\Domain\AccessControl\Audit\AnonymousId;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\RateLimitExceeded;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;
use Throwable;

/**
 * Class RefreshSessionAction
 *
 * Rotates the session identified by the refresh cookie, not a named permission.
 */
final readonly class RefreshSessionAction
{
    /**
     * Constructs RefreshSessionAction
     */
    public function __construct(
        private AccountSessionResponder $responder,
        private AccountAttemptBudget $budget,
        private SessionLifecycle $sessions
    ) {
    }

    /**
     * Attempts rotation once; a classified concurrent loser never changes cookies
     */
    #[AccountOperation('Rotate refresh credential', 'Access', [400, 401, 403, 409, 429], [200, 401, 500])]
    #[Validation('empty_account_mutation')]
    public function handle(#[SensitiveParameter] ServerRequestInterface $request): ResponseInterface
    {
        CheckedAccountInput::from($request);
        try {
            $this->budget->admit('refresh', $request->getServerParams()['REMOTE_ADDR'] ?? null);
            $credential = $this->responder->credential($request);
            if ($credential === null) {
                return $this->responder->clear(401);
            }

            $tokens = $this->sessions->refresh($credential, AnonymousId::generate())->getTokenSet();

            if ($tokens === null) {
                return $this->responder->conflict();
            }

            return $this->responder->tokens($tokens, false);
        } catch (RateLimitExceeded $failure) {
            throw $failure;
        } catch (AuthenticationRequired) {
            return $this->responder->clear(401);
        } catch (Throwable) {
            return $this->responder->clear(500);
        }
    }
}
