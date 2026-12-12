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
use Fight\Common\Application\Error\Exception\StateConflict;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;
use Throwable;

/**
 * Class LogoutAction
 *
 * Ends only the session identified by the refresh cookie, when present.
 */
final readonly class LogoutAction
{
    /**
     * Constructs LogoutAction
     */
    public function __construct(
        private AccountSessionResponder $responder,
        private AccountAttemptBudget $budget,
        private SessionLifecycle $sessions
    ) {
    }

    /**
     * Ends the presented session without disclosing whether it existed
     */
    #[AccountOperation('Sign out', null, [400, 403, 409, 429], [200, 409, 500])]
    #[Validation('empty_account_mutation')]
    public function handle(#[SensitiveParameter] ServerRequestInterface $request): ResponseInterface
    {
        CheckedAccountInput::from($request);
        try {
            $this->budget->admit('logout', $request->getServerParams()['REMOTE_ADDR'] ?? null);
            $credential = $this->responder->credential($request);
            if ($credential !== null) {
                $this->sessions->logout($credential, AnonymousId::generate());
            }
        } catch (RateLimitExceeded $failure) {
            throw $failure;
        } catch (AuthenticationRequired) {
            // Refusal is indistinguishable from logout of an absent session.
        } catch (StateConflict) {
            return $this->responder->clear(409);
        } catch (Throwable) {
            return $this->responder->clear(500);
        }

        return $this->responder->clear(200);
    }
}
