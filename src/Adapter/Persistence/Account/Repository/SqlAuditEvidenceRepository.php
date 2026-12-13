<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account\Repository;

use App\Adapter\Persistence\Account\AccountSql;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidence;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidenceRepository;

/**
 * Class SqlAuditEvidenceRepository
 *
 * Stores the package's restricted outcome, on the catalog's transaction.
 */
final readonly class SqlAuditEvidenceRepository implements AuditEvidenceRepository
{
    /**
     * Constructs SqlAuditEvidenceRepository
     */
    public function __construct(private AccountSql $sql)
    {
    }

    /** @inheritDoc */
    public function add(AuditEvidence $evidence): void
    {
        $this->sql->fence();
        $payload = $evidence->toArray();
        $this->sql->insert('account_audit', [
            'id'          => $payload['id'],
            'occurred_at' => $payload['occurred_at'],
            'evidence'    => json_encode($payload, JSON_THROW_ON_ERROR)
        ]);
    }
}
