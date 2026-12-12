<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account\Repository;

use App\Adapter\Persistence\Account\AccountSql;
use DateTimeImmutable;
use DateTimeZone;
use Fight\AccessControl\Domain\AccessControl\Permission\Permission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionRepository;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionTier;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\Common\Domain\Repository\Pagination;
use Fight\Common\Domain\Repository\ResultSet;
use LogicException;

/**
 * Class SqlPermissionRepository
 *
 * Persists managed Permission definitions and checks every stored reference before destructive changes.
 */
final readonly class SqlPermissionRepository implements PermissionRepository
{
    /**
     * Constructs SqlPermissionRepository
     */
    public function __construct(private AccountSql $sql)
    {
    }

    /** @inheritDoc */
    public function add(Permission $permission): void
    {
        $this->sql->fence();
        $this->sql->insert('account_permission', $this->record($permission));
    }

    /** @inheritDoc */
    public function getById(PermissionId $id): ?Permission
    {
        return $this->find('id', $id->toString());
    }

    /** @inheritDoc */
    public function getByName(PermissionName $name): ?Permission
    {
        return $this->find('name', $name->toString());
    }

    /** @inheritDoc */
    public function getByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $values = array_map(static fn (PermissionId $id): string => $id->toString(), $ids);

        return array_map($this->hydrate(...), $this->sql->all(
            'SELECT * FROM account_permission WHERE id = ANY(CAST(:ids AS uuid[])) ORDER BY id',
            ['ids' => '{'.implode(',', $values).'}']
        ));
    }

    /** @inheritDoc */
    public function getAll(Pagination $pagination): ResultSet
    {
        throw new LogicException('Only managed-policy catalog operations are configured.');
    }

    /** @inheritDoc */
    public function getManaged(): array
    {
        return array_map($this->hydrate(...), $this->sql->all('SELECT * FROM account_permission WHERE managed'));
    }

    /** @inheritDoc */
    public function hasFeatureReference(PermissionId $id): bool
    {
        return $this->sql->hasReference('account_feature_permission', 'permission_id', $id->toString());
    }

    /** @inheritDoc */
    public function replace(Permission $expected, Permission $replacement): bool
    {
        $this->sql->fence();
        $id = $expected->getId();
        if (
            !$this->matches($expected) || !$id->equals($replacement->getId())
            || $expected->isManaged() !== $replacement->isManaged()
            || $expected->getCreatedAt() != $replacement->getCreatedAt()
        ) {
            return false;
        }

        if (
            $expected->getTier() !== $replacement->getTier()
            && $replacement->getTier() === PermissionTier::SUPER_ADMIN_ONLY
            && ($this->sql->hasReference('account_agent_permission', 'permission_id', $id->toString())
                || $this->sql->all(
                    <<<'SQL'
                    SELECT 1 FROM account_role_permission rp JOIN account_role r ON r.id = rp.role_id
                    WHERE rp.permission_id = :id AND NOT (r.managed AND r.name = :reserved) LIMIT 1
                    SQL,
                    ['id' => $id->toString(), 'reserved' => Role::SUPER_ADMIN_NAME]
                ) !== [])
        ) {
            return false;
        }

        if ($this->record($expected) !== $this->record($replacement)) {
            $this->sql->update('account_permission', $id->toString(), $this->record($replacement));
        }

        return true;
    }

    /** @inheritDoc */
    public function remove(Permission $permission): bool
    {
        $this->sql->fence();
        $id = $permission->getId();
        if (
            !$this->matches($permission) || $this->hasFeatureReference($id)
            || $this->sql->hasReference('account_agent_permission', 'permission_id', $id->toString())
            || $this->sql->hasReference('account_role_permission', 'permission_id', $id->toString())
        ) {
            return false;
        }

        $this->sql->delete('account_permission', 'id', $id->toString());

        return true;
    }

    /**
     * Checks whether the entire persisted Permission matches the expected state
     */
    public function matches(Permission $expected): bool
    {
        $current = $this->getById($expected->getId());

        return $current !== null && $this->record($current) === $this->record($expected);
    }

    /**
     * Finds the Permission by its unique ID or name
     */
    private function find(string $column, string $value): ?Permission
    {
        $rows = $this->sql->all("SELECT * FROM account_permission WHERE $column = :value", ['value' => $value]);
        $row = $rows[0] ?? null;

        return $row === null ? null : $this->hydrate($row);
    }

    /**
     * Reconstitutes the complete Permission without changing creation or update time
     *
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): Permission
    {
        $id = PermissionId::fromString((string) $row['id']);
        $name = PermissionName::fromString((string) $row['name']);
        $created = new DateTimeImmutable((string) $row['created_at']);
        if ($row['managed'] === true) {
            $tier = PermissionTier::from((string) $row['tier']);

            return Permission::defineManaged($id, $name, $tier, $created)
                ->reconcileManaged($name, $tier, new DateTimeImmutable((string) $row['updated_at']));
        }

        return Permission::define($id, $name, $created);
    }

    /**
     * Serializes the Permission for storage or expected-state comparison
     *
     * @return array<string, scalar>
     */
    private function record(Permission $permission): array
    {
        return [
            'id'         => $permission->getId()->toString(),
            'name'       => $permission->getName()->toString(),
            'managed'    => $permission->isManaged(),
            'tier'       => $permission->getTier()->value,
            'created_at' => $permission->getCreatedAt()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP'),
            'updated_at' => $permission->getUpdatedAt()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP')
        ];
    }
}
