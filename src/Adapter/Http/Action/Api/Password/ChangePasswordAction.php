<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\Password;

use App\Adapter\Http\Account\AccountPasswordPolicy;
use App\Adapter\Http\Account\AccountTransport;
use App\Adapter\Http\Account\BearerAccountContext;
use App\Adapter\Http\Middleware\Account\AccountMutationInput;
use App\Adapter\Http\Responder\Api\AccountSessionResponder;
use App\Adapter\Persistence\Account\AccountAttemptBudget;
use App\Adapter\Persistence\Account\AccountSql;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthoritativePrincipalResolver;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\CurrentPrincipalProvider;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Application\AccessControl\User\PasswordManagement;
use Fight\AccessControl\Domain\AccessControl\Authorization\Exception\PrincipalResolutionException;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Auth\Security\TokenDecoder;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\StateConflict;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;

/**
 * Class ChangePasswordAction
 *
 * Changes the password of the live bearer principal, never a browser-provided target.
 */
final readonly class ChangePasswordAction
{
    /**
     * Constructs ChangePasswordAction
     */
    public function __construct(
        private AccountTransport $transport,
        private AccountMutationInput $input,
        private AccountSessionResponder $response,
        private AccountAttemptBudget $budget,
        private Clock $clock,
        private TokenDecoder $tokenDecoder,
        private AccountSql $accountWriter,
        private AuthoritativePrincipalResolver $principalResolver,
        private AccountPasswordPolicy $passwordPolicy,
        private PasswordManagement $passwordManagement
    ) {
    }

    /**
     * Checks the live principal before reading submitted credentials
     */
    #[Validation('password_change')]
    public function handle(#[SensitiveParameter] ServerRequestInterface $request): ResponseInterface
    {
        $context = new BearerAccountContext($request, $this->tokenDecoder, $this->clock);
        $context->getAuthenticationContext();
        $principalProvider = new CurrentPrincipalProvider($context, $this->principalResolver);

        return $this->accountWriter->withWriterLock(function () use ($request, $principalProvider): ResponseInterface {
            try {
                $principal = $principalProvider->getCurrentPrincipal();
            } catch (PrincipalResolutionException) {
                throw new AuthenticationRequired();
            }

            $this->transport->assertJsonMutation($request);
            $this->budget->admit('password_change', $request->getServerParams()['REMOTE_ADDR'] ?? null);
            /** @var array{currentPassword: string, newPassword: string} $passwordChange */
            $passwordChange = $this->input->prepare($request, 'handle', self::class)->getAttribute(Validation::class);
            if (!$this->passwordPolicy->accepts($passwordChange['newPassword'])) {
                return $this->response->passwordRefused();
            }

            try {
                $this->passwordManagement->changePassword(
                    $principal->getUserId(),
                    $passwordChange['currentPassword'],
                    $passwordChange['newPassword']
                );
            } catch (AuthenticationRequired) {
                throw new StateConflict();
            }

            return $this->response->acknowledged('changed', true);
        });
    }
}
