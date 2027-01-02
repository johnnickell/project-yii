<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api;

use App\Adapter\Http\Account\AccountFormRules;
use App\Adapter\Http\Account\BearerAccountContext;
use App\Adapter\Http\ApiOperation;
use App\Adapter\Http\Middleware\Account\AccountMutationInput;
use App\Adapter\Http\Middleware\Account\CheckedAccountInput;
use App\Adapter\Http\Responder\Api\InvitationResponder;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthoritativePrincipalResolver;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\CurrentPrincipalProvider;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\Authorization\Exception\PrincipalResolutionException;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\User\Command\InvitePendingUser;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Auth\Security\TokenDecoder;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;
use Throwable;

/**
 * Class InvitePendingUserAction
 */
final readonly class InvitePendingUserAction
{
    /**
     * Constructs InvitePendingUserAction
     */
    public function __construct(
        private Clock $clock,
        private TokenDecoder $tokenDecoder,
        private AuthoritativePrincipalResolver $principalResolver,
        private AccountMutationInput $input,
        private CommandBus $commandBus,
        private InvitationResponder $responder
    ) {
    }

    /**
     * Records one ordinary invitation for an admitted caller
     */
    #[ApiOperation('Record an ordinary User invitation', 'InvitationRecorded', [400, 401, 403, 409])]
    #[Validation('invitation_issuance', rules: [AccountFormRules::EMAIL])]
    public function handle(#[SensitiveParameter] ServerRequestInterface $request): ResponseInterface
    {
        $context = new BearerAccountContext($request, $this->tokenDecoder, $this->clock);
        $provider = new CurrentPrincipalProvider($context, $this->principalResolver);
        try {
            $principal = $provider->getCurrentPrincipal();
        } catch (PrincipalResolutionException) {
            throw new AuthenticationRequired();
        }
        if (!$principal->hasPermission(PermissionName::fromString('INVITE_USERS'))) {
            throw new PermissionDenied();
        }

        /** @var array{email: EmailAddress} $input */
        $input = CheckedAccountInput::from($this->input->prepare($request, self::class));
        $userId = UserId::generate();
        $command = new InvitePendingUser($principal->getUserId(), $userId, $input['email']);
        try {
            $this->commandBus->execute($command);
        } catch (StateConflict $conflict) {
            throw $conflict;
        } catch (Throwable) {
            return $this->responder->uncertain($userId);
        }

        return $this->responder->respond($userId);
    }
}
