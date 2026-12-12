<?php

declare(strict_types=1);

namespace App\Adapter\Http\Account;

use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\PolicyTransaction;
use App\Adapter\Persistence\Account\Repository\SqlPermissionRepository;
use App\Adapter\Persistence\Account\Repository\SqlRefreshSessionRepository;
use App\Adapter\Persistence\Account\Repository\SqlRoleRepository;
use App\Adapter\Persistence\Account\Repository\SqlUserRepository;
use Closure;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthenticationContextProvider;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\AuthoritativePrincipalResolver;
use Fight\AccessControl\Application\AccessControl\Authorization\Service\CurrentPrincipalProvider;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Authorization\Exception\PrincipalResolutionException;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\Common\Adapter\Persistence\Yii\YiiTransactionalUnitOfWork;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use LogicException;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;

/**
 * Class AccountIdentityReader
 *
 * Reads the live User and session authority together on the fenced account connection.
 */
final readonly class AccountIdentityReader
{
    /**
     * Constructs AccountIdentityReader
     *
     * @phpstan-param Closure(): PdoConnectionInterface $connection
     */
    public function __construct(
        private Clock $clock,
        private Closure $connection
    ) {
    }

    /**
     * Resolves live authority and the corresponding User within the same read
     *
     * @return array{User, AuthenticatedUserPrincipal}
     */
    public function read(AuthenticationContextProvider $context): array
    {
        $connection = ($this->connection)();
        $sql = new AccountSql($connection);
        $users = new SqlUserRepository($sql);
        $permissions = new SqlPermissionRepository($sql);
        $principals = new CurrentPrincipalProvider($context, new AuthoritativePrincipalResolver(
            $users,
            new SqlRefreshSessionRepository($sql),
            new SqlRoleRepository($sql, $permissions),
            $permissions,
            $this->clock
        ));
        $transaction = new PolicyTransaction(new YiiTransactionalUnitOfWork($connection), $sql);

        try {
            return $transaction->commitTransactional(static function () use ($principals, $users): array {
                $principal = $principals->getCurrentPrincipal();
                $user = $users->getById($principal->getUserId());
                if ($user === null) {
                    throw new LogicException('The resolved User disappeared inside the account transaction.');
                }

                return [$user, $principal];
            });
        } catch (PrincipalResolutionException) {
            throw new AuthenticationRequired();
        }
    }
}
