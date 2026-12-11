<?php

declare(strict_types=1);

namespace App\Adapter\Http\Account;

use App\Adapter\Persistence\Account\AccountRefreshSessions;
use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\PendingAccountUsers;
use App\Adapter\Persistence\Account\PermissionCatalog;
use App\Adapter\Persistence\Account\PolicyTransaction;
use App\Adapter\Persistence\Account\RoleCatalog;
use Closure;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthoritativePrincipalResolver;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\CurrentPrincipalProvider;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\Authorization\Exception\PrincipalResolutionException;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalPermission;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalRole;
use Fight\Common\Adapter\Http\Psr17\JSendResponseFactory;
use Fight\Common\Adapter\Persistence\Yii\YiiTransactionalUnitOfWork;
use Fight\Common\Application\Auth\Security\TokenDecoder;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Http\JSend\JSendEnvelope;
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
        private JSendResponseFactory $responses,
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
            $view = $transaction->commitTransactional(static function () use ($principals, $users): AccountResponse {
                $principal = $principals->getCurrentPrincipal();
                $user = $users->getById($principal->getUserId());
                if ($user === null) {
                    throw new LogicException('The resolved User disappeared inside the account transaction.');
                }

                $roles = array_map(
                    static fn (PrincipalRole $role): string => $role->getName()->toString(),
                    $principal->getRoles()
                );
                $permissions = array_map(
                    static fn (PrincipalPermission $permission): string => $permission->getName()->toString(),
                    $principal->getPermissions()
                );
                sort($roles, SORT_STRING);
                sort($permissions, SORT_STRING);

                return new AccountResponse([
                    'user_id'     => $user->getId()->toString(),
                    'email'       => $user->getEmail()->toString(),
                    'roles'       => $roles,
                    'permissions' => $permissions
                ]);
            });
        } catch (PrincipalResolutionException) {
            throw new AuthenticationRequired();
        }

        return $this->responses->fromEnvelope(JSendEnvelope::success($view), 200);
    }
}
