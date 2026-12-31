<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

use Closure;
use InvalidArgumentException;
use LogicException;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;

/**
 * Class AccountMigrations
 *
 * Applies Yii-owned forward migrations on one connection and records the version atomically.
 */
final readonly class AccountMigrations
{
    public const int LATEST = 7;

    /**
     * Constructs AccountMigrations
     *
     * @phpstan-param Closure(string): (string|false) $readMigration
     */
    public function __construct(private PdoConnectionInterface $db, private Closure $readMigration)
    {
    }

    /**
     * Applies pending migrations without allowing downgrade
     */
    public function migrate(int $target): void
    {
        if ($target < 1 || $target > self::LATEST) {
            throw new InvalidArgumentException('Unsupported account schema target.');
        }

        $this->db->transaction(function () use ($target): void {
            $this->db->createCommand('SELECT pg_advisory_xact_lock(1868472403, 1)')->queryScalar();
            $this->db->createCommand('SELECT pg_advisory_xact_lock('.AccountSql::FENCE_KEY.')')->execute();
            $this->db->createCommand(
                <<<'SQL'
                CREATE TABLE IF NOT EXISTS account_schema_version (
                    singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton), version integer NOT NULL
                )
                SQL
            )->execute();
            $current = (int) $this->db->createCommand('SELECT version FROM account_schema_version')->queryScalar();
            if ($current > $target) {
                throw new InvalidArgumentException('Account schema downgrades are not supported.');
            }

            $migrations = [
                1 => '001-catalog.sql',
                2 => '002-references-and-audit.sql',
                3 => '003-first-administrator.sql',
                4 => '004-account-authentication.sql',
                5 => '005-account-auth-attempts.sql',
                6 => '006-password-recovery.sql',
                7 => '007-atomic-bootstrap.sql'
            ];
            foreach ($migrations as $version => $migration) {
                if ($version <= $current || $version > $target) {
                    continue;
                }

                $sql = ($this->readMigration)($migration);
                if ($sql === false || !is_int($this->db->getPdo()?->exec($sql))) {
                    throw new LogicException('Could not execute account schema migration.');
                }

                $this->db->createCommand(
                    <<<'SQL'
                    INSERT INTO account_schema_version (version) VALUES (:version)
                    ON CONFLICT (singleton) DO UPDATE SET version = EXCLUDED.version
                    SQL,
                    ['version' => $version]
                )->execute();
            }
        });
    }
}
