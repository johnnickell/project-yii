<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

use Closure;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Application\AccessControl\User\Service\LoginThrottle;
use Fight\Common\Application\Error\Exception\RateLimitExceeded;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;
use Override;
use SensitiveParameter;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;

/**
 * Class AccountAttemptBudget
 *
 * Charges rolling budgets independently of the lifecycle writer transaction.
 */
final readonly class AccountAttemptBudget implements LoginThrottle
{
    private const int WINDOW = 900;

    /**
     * Constructs AccountAttemptBudget
     *
     * @phpstan-param Closure(): PdoConnectionInterface $connection
     */
    public function __construct(
        private Closure $connection,
        private Clock $clock,
        #[SensitiveParameter] private string $key
    ) {
    }

    /** @inheritDoc */
    #[Override]
    public function allows(#[SensitiveParameter] EmailAddress $email): bool
    {
        try {
            $this->charge(['email:'.$email->canonical() => 5]);
        } catch (RateLimitExceeded) {
            return false;
        }

        return true;
    }

    /**
     * Checks the operation and the native peer, never a forwarded or client-supplied address
     *
     * @phpstan-param (
     *     'activate'|'login'|'refresh'|'logout'|'password_reset'|'password_reset_complete'|'password_change'
     * ) $operation
     */
    public function admit(
        string $operation,
        mixed $peer,
        #[SensitiveParameter] ?EmailAddress $resetEmail = null
    ): void {
        $address = is_string($peer) ? inet_pton($peer) : false;
        if ($address === false) {
            throw new RateLimitExceeded(retryDelaySeconds: 60);
        }

        $limits = [
            'endpoint:'.$operation          => 300,
            'peer:'.$operation.':'.$address => $operation === 'activate' ? 10 : 20
        ];
        if ($resetEmail !== null) {
            $limits['reset-email:'.$resetEmail->canonical()] = 3;
        }

        $this->charge($limits);
    }

    /**
     * Records both charges or rolls back on refusal, locking the endpoint before the peer
     *
     * @param array<string, int> $limits
     */
    private function charge(#[SensitiveParameter] array $limits): void
    {
        $db = ($this->connection)();
        if ($db->getTransaction() !== null) {
            throw new LogicException('Account admission requires an independent connection.');
        }

        $now = $this->clock->now()->getTimestamp();
        $db->createCommand(
            <<<'SQL'
            DELETE FROM account_auth_attempt WHERE bucket IN (
                SELECT bucket FROM account_auth_attempt WHERE expires_at <= :now
                ORDER BY expires_at, bucket LIMIT 32 FOR UPDATE SKIP LOCKED
            )
            SQL,
            ['now' => $now]
        )->execute();
        $db->transaction(function () use ($db, $now, $limits): void {
            foreach ($limits as $scope => $limit) {
                $bucket = hash_hmac('sha256', 'yii-account-attempt|'.$scope, $this->key);
                $db->createCommand(
                    <<<'SQL'
                    INSERT INTO account_auth_attempt (bucket, expires_at) VALUES (:bucket, :now)
                    ON CONFLICT (bucket) DO UPDATE SET bucket = EXCLUDED.bucket
                    SQL,
                    ['bucket' => $bucket, 'now' => $now]
                )->execute();
                $oldest = $db->createCommand(
                    <<<'SQL'
                    SELECT min(stamp) FROM (
                        SELECT CAST(value AS bigint) AS stamp FROM account_auth_attempt
                        CROSS JOIN LATERAL jsonb_array_elements_text(attempts)
                        WHERE bucket = :bucket AND CAST(value AS bigint) > :cutoff
                    ) AS active HAVING count(*) >= :budget
                    SQL,
                    ['bucket' => $bucket, 'cutoff' => $now - self::WINDOW, 'budget' => $limit]
                );
                $retryFrom = $oldest->queryScalar();
                if (is_int($retryFrom)) {
                    $retry = max(1, min(self::WINDOW, $retryFrom + self::WINDOW - $now));

                    throw new RateLimitExceeded(retryDelaySeconds: $retry);
                }

                $db->createCommand(
                    <<<'SQL'
                    UPDATE account_auth_attempt SET attempts = COALESCE((
                        SELECT jsonb_agg(CAST(value AS bigint)) FROM jsonb_array_elements_text(attempts)
                        WHERE CAST(value AS bigint) > :cutoff
                    ), '[]'::jsonb) || jsonb_build_array(CAST(:now AS bigint)),
                    expires_at = GREATEST(expires_at, :expires)
                    WHERE bucket = :bucket
                    SQL,
                    [
                        'bucket'  => $bucket,
                        'cutoff'  => $now - self::WINDOW,
                        'now'     => $now,
                        'expires' => $now + self::WINDOW
                    ]
                )->execute();
            }
        });
    }
}
