<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

use LogicException;
use SensitiveParameter;
use UnexpectedValueException;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Pgsql\Connection;
use Yiisoft\Db\Pgsql\Driver;

/**
 * Class AccountSql
 *
 * The authoritative account data and the transaction-duration catalog/reference fence.
 */
final readonly class AccountSql
{
    private const string FENCE_KEY = '1868472403, 18';

    /**
     * Constructs AccountSql
     */
    public function __construct(private ConnectionInterface $db)
    {
    }

    /**
     * Creates the checkout-local account connection without opening it
     */
    public static function connect(#[SensitiveParameter] string|false $passwordFile): Connection
    {
        if ($passwordFile === false || preg_match('/\A[a-f0-9]{64}\n?\z/', $passwordFile) !== 1) {
            throw new LogicException('Prepare var/postgresql.password before using accounts.');
        }

        return new Connection(new Driver(
            'pgsql:host=postgres;port=5432;dbname=yii_account',
            'yii_account',
            rtrim($passwordFile, "\n")
        ));
    }

    /**
     * Rejects policy operations without the current account schema
     */
    public function requireSchema(): void
    {
        $exists = $this->db->createCommand("SELECT to_regclass('account_schema_version') IS NOT NULL")->queryScalar();
        $versionQuery = 'SELECT version FROM account_schema_version';
        $version = $exists === true ? $this->db->createCommand($versionQuery)->queryScalar() : null;
        if ($version !== AccountMigrations::LATEST) {
            throw new AccountSchemaUnavailable('Account storage is not ready. Run account:migrate.');
        }
    }

    /**
     * Acquires the catalog and reference fence before any reads a writer will rely on
     */
    public function fence(): void
    {
        if ($this->db->getTransaction() === null) {
            throw new LogicException('Account catalog writes require the shared transaction.');
        }

        $this->db->createCommand('SELECT pg_advisory_xact_lock('.self::FENCE_KEY.')')->execute();
        $this->db->createCommand(
            <<<'SQL'
            LOCK TABLE account_permission, account_role, account_role_permission, account_user_role,
                account_agent_permission, account_feature_permission IN SHARE ROW EXCLUSIVE MODE
            SQL
        )->execute();
    }

    /**
     * Reads a complete result on the authoritative connection
     *
     * @phpstan-param array<string, scalar> $parameters
     * @return list<array<string, mixed>>
     */
    public function all(string $statement, array $parameters = []): array
    {
        return $this->db->createCommand($statement, $parameters)->queryAll();
    }

    /**
     * Checks the complete set of references; a failed read is not absence
     */
    public function hasReference(string $table, string $column, string $id): bool
    {
        $exists = $this->db->createCommand(
            "SELECT EXISTS (SELECT 1 FROM $table WHERE $column = :id)",
            ['id' => $id]
        )->queryScalar();
        if (!is_bool($exists)) {
            throw new UnexpectedValueException('Expected a complete reference read.');
        }

        return $exists;
    }

    /**
     * Inserts one account record
     *
     * @phpstan-param array<string, scalar|null> $values
     */
    public function insert(string $table, array $values): void
    {
        $this->db->createCommand()->insert($table, $values)->execute();
    }

    /**
     * Updates the selected account record
     *
     * @phpstan-param array<string, scalar|null> $values
     */
    public function update(string $table, string $id, array $values, string $key = 'id'): void
    {
        $this->db->createCommand()->update($table, $values, [$key => $id])->execute();
    }

    /**
     * Acquires the writer fence across independent package commits, without nesting transactions
     *
     * @param callable():void $operation
     */
    public function firstAdministratorLock(callable $operation): void
    {
        $locked = $this->db->createCommand('SELECT pg_try_advisory_lock('.self::FENCE_KEY.')')->queryScalar();
        if ($locked !== true) {
            throw new LogicException('Another account write is in progress.');
        }

        try {
            $operation();
        } finally {
            $this->db->createCommand('SELECT pg_advisory_unlock('.self::FENCE_KEY.')')->queryScalar();
        }
    }

    /**
     * Executes the admitted operation with the account writer lock held
     *
     * @param callable(): T $operation
     *
     * @template T
     * @return T
     */
    public function withWriterLock(callable $operation): mixed
    {
        $this->db->createCommand('SELECT pg_advisory_lock('.self::FENCE_KEY.')')->execute();

        try {
            return $operation();
        } finally {
            $this->db->createCommand('SELECT pg_advisory_unlock('.self::FENCE_KEY.')')->queryScalar();
        }
    }

    /**
     * Removes account records referencing the supplied identity
     */
    public function delete(string $table, string $column, string $id): void
    {
        $this->db->createCommand()->delete($table, [$column => $id])->execute();
    }
}
