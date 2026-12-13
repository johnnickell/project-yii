<?php

declare(strict_types=1);

namespace App\Adapter\Http\Middleware\Account;

use App\Adapter\Http\Account\AccountTransport;
use App\Adapter\Http\Account\BearerAccountContext;
use App\Adapter\Http\Action\Api\Password\ChangePasswordAction;
use App\Adapter\Persistence\Account\AccountAttemptBudget;
use App\Adapter\Persistence\Account\AccountSql;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthoritativePrincipalResolver;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\CurrentPrincipalProvider;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\Authorization\Exception\PrincipalResolutionException;
use Fight\Common\Application\Auth\Security\TokenDecoder;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SensitiveParameter;

/**
 * Class PasswordChangeAdmission
 *
 * Keeps the authenticated target and password write under the same writer lock.
 */
final readonly class PasswordChangeAdmission implements MiddlewareInterface
{
    /**
     * Constructs PasswordChangeAdmission
     */
    public function __construct(
        private AccountTransport $transport,
        private AccountMutationInput $input,
        private AccountAttemptBudget $budget,
        private Clock $clock,
        private TokenDecoder $tokenDecoder,
        private AccountSql $accountWriter,
        private AuthoritativePrincipalResolver $principalResolver
    ) {
    }

    /**
     * Checks the live principal before reading submitted credentials
     */
    public function process(
        #[SensitiveParameter] ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $context = new BearerAccountContext($request, $this->tokenDecoder, $this->clock);
        $context->getAuthenticationContext();
        $principalProvider = new CurrentPrincipalProvider($context, $this->principalResolver);

        $admit = function () use ($request, $principalProvider, $handler): ResponseInterface {
            try {
                $principal = $principalProvider->getCurrentPrincipal();
            } catch (PrincipalResolutionException) {
                throw new AuthenticationRequired();
            }

            $this->transport->assertJsonMutation($request);
            $this->budget->admit('password_change', $request->getServerParams()['REMOTE_ADDR'] ?? null);
            $input = $this->input->prepare($request, ChangePasswordAction::class)
                ->withAttribute(self::class, $principal->getUserId());

            return $handler->handle($input);
        };

        return $this->accountWriter->withWriterLock($admit);
    }
}
