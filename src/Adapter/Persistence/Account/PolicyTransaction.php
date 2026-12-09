<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

use Closure;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;

/**
 * Class PolicyTransaction
 *
 * Reconciliation takes the same reference fence before the package replans.
 */
final readonly class PolicyTransaction implements TransactionalUnitOfWork
{
    /**
     * Constructs PolicyTransaction
     *
     * @phpstan-param (Closure():void)|null $admit
     */
    public function __construct(
        private TransactionalUnitOfWork $transaction,
        private AccountSql $sql,
        private ?Closure $admit = null
    ) {
    }

    /** @inheritDoc */
    public function commitTransactional(callable $operation): mixed
    {
        return $this->transaction->commitTransactional(function () use ($operation): mixed {
            $this->sql->fence();
            $this->admit?->__invoke();

            return $operation();
        });
    }

    /** @inheritDoc */
    public function isClosed(): bool
    {
        return $this->transaction->isClosed();
    }
}
