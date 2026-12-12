<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api;

use App\Adapter\Http\Account\AccountTransport;
use App\Adapter\Http\Account\BearerAccountContext;
use App\Adapter\Http\Responder\Api\AccountReadResponder;
use App\Adapter\Http\Responder\Api\AccountResponse;
use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\PolicyTransaction;
use App\Adapter\Persistence\Account\Repository\AccountRefreshSessions;
use App\Adapter\Persistence\Account\Repository\PendingAccountUsers;
use App\Adapter\Persistence\Account\Repository\PermissionCatalog;
use App\Adapter\Persistence\Account\Repository\RoleCatalog;
use Closure;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthoritativePrincipalResolver;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\CurrentPrincipalProvider;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\Authorization\Exception\PrincipalResolutionException;
use Fight\Common\Adapter\Persistence\Yii\YiiTransactionalUnitOfWork;
use Fight\Common\Application\Auth\Security\TokenDecoder;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use LogicException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;

/**
 * Class AccountIdentityAction
 *
 * Reads one current User identity and its safe authority projection.
 */
final readonly class AccountIdentityAction
{
    /**
     * Constructs AccountIdentityAction
     *
     * @phpstan-param Closure(): TokenDecoder           $decoder
     * @phpstan-param Closure(): PdoConnectionInterface $connection
     */
    public function __construct(
        private AccountTransport $transport,
        private AccountReadResponder $responder,
        private Clock $clock,
        private Closure $decoder,
        private Closure $connection
    ) {
    }

    /**
     * Resolves request-local authority and returns only the browser's identity fields
     */
    public function handle(#[SensitiveParameter] ServerRequestInterface $request): ResponseInterface
    {
        $this->transport->assertRead($request);
        $context = new BearerAccountContext($request, $this->decoder, $this->clock);
        $context->getAuthenticationContext();
        $connection = ($this->connection)();
        $sql = new AccountSql($connection);
        $users = new PendingAccountUsers($sql);
        $permissions = new PermissionCatalog($sql);
        $principals = new CurrentPrincipalProvider($context, new AuthoritativePrincipalResolver(
            $users,
            new AccountRefreshSessions($sql),
            new RoleCatalog($sql, $permissions),
            $permissions,
            $this->clock
        ));
        $transaction = new PolicyTransaction(new YiiTransactionalUnitOfWork($connection), $sql);

        try {
            $view = $transaction->commitTransactional(function () use ($principals, $users): AccountResponse {
                $principal = $principals->getCurrentPrincipal();
                $user = $users->getById($principal->getUserId());
                if ($user === null) {
                    throw new LogicException('The resolved User disappeared inside the account transaction.');
                }

                return $this->responder->identity($user, $principal);
            });
        } catch (PrincipalResolutionException) {
            throw new AuthenticationRequired();
        }

        return $this->responder->respond($view);
    }
}
