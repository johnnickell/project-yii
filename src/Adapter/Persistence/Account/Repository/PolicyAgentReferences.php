<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account\Repository;

use App\Adapter\Persistence\Account\AccountSql;
use Closure;
use DateTimeImmutable;
use Fight\AccessControl\Domain\AccessControl\Agent\Agent;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentCredentialId;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentId;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentName;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentRepository;
use Fight\AccessControl\Domain\AccessControl\AgentCredentialOperation\AgentOperationContract;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\Common\Domain\Repository\Pagination;
use Fight\Common\Domain\Repository\ResultSet;
use LogicException;
use SensitiveParameter;

/**
 * Class PolicyAgentReferences
 *
 * Private planner dependency: authoritative assignments only, not an Agent service binding.
 */
final readonly class PolicyAgentReferences implements AgentRepository
{
    /**
     * Constructs PolicyAgentReferences
     */
    public function __construct(private AccountSql $sql)
    {
    }

    /** @inheritDoc */
    public function hasPermissionAssignment(PermissionId $permissionId): bool
    {
        return $this->sql->hasReference('account_agent_permission', 'permission_id', $permissionId->toString());
    }

    /** @inheritDoc */
    public function getOperationContract(): AgentOperationContract
    {
        $this->unavailable();
    }

    /** @inheritDoc */
    public function getById(AgentId $id): ?Agent
    {
        $this->unavailable();
    }

    /** @inheritDoc */
    public function getByCredentialId(AgentCredentialId $credentialId): ?Agent
    {
        $this->unavailable();
    }

    /** @inheritDoc */
    public function getAll(Pagination $pagination): ResultSet
    {
        $this->unavailable();
    }

    /** @inheritDoc */
    public function rename(AgentId $id, AgentName $name, Closure $now): ?DateTimeImmutable
    {
        $this->unavailable();
    }

    /** @inheritDoc */
    public function replace(#[SensitiveParameter] Agent $expected, #[SensitiveParameter] Agent $replacement): bool
    {
        $this->unavailable();
    }

    /** @inheritDoc */
    public function validatePermissionAssignments(array $expectedPermissions): bool
    {
        $this->unavailable();
    }

    /** @inheritDoc */
    public function replacePermissionAssignments(Agent $expected, Agent $replacement): bool
    {
        $this->unavailable();
    }

    /** @inheritDoc */
    public function add(Agent $agent): void
    {
        $this->unavailable();
    }

    /**
     * Rejects every Agent operation outside the planner's reference read
     */
    private function unavailable(): never
    {
        throw new LogicException('Agent operations are not configured.');
    }
}
