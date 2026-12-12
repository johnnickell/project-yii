<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api;

use App\Adapter\Http\Account\AccountPasswordPolicy;
use App\Adapter\Http\Account\AccountTransport;
use App\Adapter\Http\Account\BearerAccountContext;
use App\Adapter\Http\Middleware\Account\AccountMutationInput;
use App\Adapter\Http\Responder\Api\AccountSessionResponder;
use App\Adapter\Persistence\Account\AccountAttemptBudget;
use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\Repository\AccountRefreshSessions;
use App\Adapter\Persistence\Account\Repository\PendingAccountUsers;
use App\Adapter\Persistence\Account\Repository\PermissionCatalog;
use App\Adapter\Persistence\Account\Repository\RoleCatalog;
use Closure;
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
     *
     * @phpstan-param Closure(): TokenDecoder $decoder
     * @phpstan-param Closure(): AccountSql $writer
     * @phpstan-param Closure(): AccountPasswordPolicy $policy
     * @phpstan-param Closure(): PasswordManagement $passwords
     */
    public function __construct(
        private AccountTransport $transport,
        private AccountMutationInput $input,
        private AccountSessionResponder $response,
        private AccountAttemptBudget $budget,
        private Clock $clock,
        private Closure $decoder,
        private Closure $writer,
        private Closure $policy,
        private Closure $passwords
    ) {
    }

    /**
     * Checks the live principal before reading submitted credentials
     */
    #[Validation('password_change')]
    public function handle(#[SensitiveParameter] ServerRequestInterface $request): ResponseInterface
    {
        $context = new BearerAccountContext($request, $this->decoder, $this->clock);
        $context->getAuthenticationContext();
        $sql = ($this->writer)();
        $permissions = new PermissionCatalog($sql);
        $principals = new CurrentPrincipalProvider($context, new AuthoritativePrincipalResolver(
            new PendingAccountUsers($sql),
            new AccountRefreshSessions($sql),
            new RoleCatalog($sql, $permissions),
            $permissions,
            $this->clock
        ));

        return $sql->withWriterLock(function () use ($request, $principals): ResponseInterface {
            try {
                $principal = $principals->getCurrentPrincipal();
            } catch (PrincipalResolutionException) {
                throw new AuthenticationRequired();
            }

            $this->transport->assertJsonMutation($request);
            $this->budget->admit('password_change', $request->getServerParams()['REMOTE_ADDR'] ?? null);
            $input = $this->input->changePassword($request);
            if (!($this->policy)()->accepts($input['password'])) {
                return $this->response->passwordRefused();
            }

            try {
                ($this->passwords)()->changePassword($principal->getUserId(), $input['current'], $input['password']);
            } catch (AuthenticationRequired) {
                throw new StateConflict();
            }

            return $this->response->acknowledged('changed', true);
        });
    }
}
