<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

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
     */
    public function __construct(
        private TransactionalUnitOfWork $transaction,
        private AccountSql $sql
    ) {
    }

    /** @inheritDoc */
    public function commitTransactional(callable $operation): mixed
    {
        return $this->transaction->commitTransactional(function () use ($operation): mixed {
            $this->sql->fence();

            return $operation();
        });
    }

    /** @inheritDoc */
    public function isClosed(): bool
    {
        return $this->transaction->isClosed();
    }
}
