<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account\Repository;

use App\Adapter\Persistence\Account\AccountSql;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\BootstrapEligibility;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\BootstrapEvidence;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\BootstrapEvidenceRepository;
use LogicException;

/**
 * Class SqlBootstrapEvidenceRepository
 *
 * Keeps the installation closure independently of User and invitation retention.
 */
final readonly class SqlBootstrapEvidenceRepository implements BootstrapEvidenceRepository
{
    /**
     * Constructs SqlBootstrapEvidenceRepository
     */
    public function __construct(private AccountSql $sql)
    {
    }

    /** @inheritDoc */
    public function getEligibilityUnderGuard(): BootstrapEligibility
    {
        $this->sql->requireSchema();
        $this->sql->fence();
        $row = $this->sql->all(
            <<<'SQL'
            SELECT CASE
                WHEN EXISTS (SELECT 1 FROM account_bootstrap_evidence) THEN 'committed'
                WHEN EXISTS (SELECT 1 FROM account_first_administrator)
                    OR EXISTS (SELECT 1 FROM account_activation_grant WHERE bootstrap) THEN 'pending'
                WHEN EXISTS (SELECT 1 FROM account_user) THEN 'occupied'
                ELSE 'eligible'
            END AS eligibility
            SQL
        );

        return BootstrapEligibility::tryFrom((string) ($row[0]['eligibility'] ?? '')) ?? BootstrapEligibility::UNKNOWN;
    }

    /** @inheritDoc */
    public function add(BootstrapEvidence $evidence): void
    {
        $this->sql->fence();
        $inserted = $this->sql->insert('account_bootstrap_evidence', [
            'system_id'   => $evidence->systemId->toString(),
            'user_id'     => $evidence->userId->toString(),
            'delivery_id' => $evidence->activationDeliveryId->toString(),
            'occurred_at' => $evidence->occurredAt->format('Y-m-d H:i:s.uP')
        ]);
        if ($inserted !== 1) {
            throw new LogicException('The mandatory bootstrap evidence was not stored.');
        }
    }
}
