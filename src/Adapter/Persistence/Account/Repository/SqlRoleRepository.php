<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account\Repository;

use App\Adapter\Persistence\Account\AccountSql;
use DateTimeImmutable;
use DateTimeZone;
use Fight\AccessControl\Domain\AccessControl\Permission\Permission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionTier;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRevision;
use Fight\Common\Domain\Repository\Pagination;
use Fight\Common\Domain\Repository\ResultSet;
use LogicException;
use UnexpectedValueException;

/**
 * Class SqlRoleRepository
 *
 * Persists complete Role snapshots and their catalog membership.
 */
final readonly class SqlRoleRepository implements RoleRepository
{
    private const string SELECT_ROLES = <<<'SQL'
        SELECT r.*, COALESCE((SELECT json_agg(rp.permission_id ORDER BY rp.permission_id)
        FROM account_role_permission rp WHERE rp.role_id = r.id), '[]') AS permissions FROM account_role r
        SQL;

    /**
     * Constructs SqlRoleRepository
     */
    public function __construct(private AccountSql $sql, private SqlPermissionRepository $permissions)
    {
    }

    /** @inheritDoc */
    public function add(Role $role): void
    {
        $this->sql->fence();
        if (!$this->membershipsAreCurrent($role)) {
            throw new LogicException('Role membership is not available.');
        }

        $this->sql->insert('account_role', $this->record($role));
        $this->insertMemberships($role);
    }

    /** @inheritDoc */
    public function getById(RoleId $id): ?Role
    {
        return $this->find('id', $id->toString());
    }

    /** @inheritDoc */
    public function getByName(RoleName $name): ?Role
    {
        return $this->find('name', $name->toString());
    }

    /** @inheritDoc */
    public function getByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $values = array_map(static fn (RoleId $id): string => $id->toString(), $ids);

        return array_map($this->hydrate(...), $this->sql->all(
            self::SELECT_ROLES.' WHERE r.id = ANY(CAST(:ids AS uuid[])) ORDER BY r.id',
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
        return array_map($this->hydrate(...), $this->sql->all(self::SELECT_ROLES.' WHERE r.managed'));
    }

    /** @inheritDoc */
    public function getContainingPermission(PermissionId $id): array
    {
        return array_map($this->hydrate(...), $this->sql->all(
            self::SELECT_ROLES.<<<'SQL'
             WHERE EXISTS (SELECT 1 FROM account_role_permission rp
                 WHERE rp.role_id = r.id AND rp.permission_id = :id)
            SQL,
            ['id' => $id->toString()]
        ));
    }

    /** @inheritDoc */
    public function validatePermissionReference(PermissionId $permissionId): bool
    {
        $this->sql->fence();

        return $this->permissions->getById($permissionId) !== null;
    }

    /** @inheritDoc */
    public function validateCustomPermissionGrant(Permission $expected): bool
    {
        $this->sql->fence();

        return $expected->getTier() === PermissionTier::ADMIN_SAFE && $this->permissions->matches($expected);
    }

    /** @inheritDoc */
    public function validateCurrent(Role $expected): bool
    {
        $this->sql->fence();
        $current = $this->getById($expected->getId());

        return $current !== null && $current->hasSameState($expected);
    }

    /** @inheritDoc */
    public function replace(Role $expected, Role $replacement): bool
    {
        if (
            !$this->validateCurrent($expected) || !$expected->getId()->equals($replacement->getId())
            || $expected->isManaged() !== $replacement->isManaged()
            || $expected->getCreatedAt() != $replacement->getCreatedAt()
            || !$this->membershipsAreCurrent($replacement)
        ) {
            return false;
        }

        if (!$expected->hasSameState($replacement)) {
            if (!$expected->getRevision()->next()->equals($replacement->getRevision())) {
                return false;
            }

            $id = $expected->getId()->toString();
            $this->sql->delete('account_role_permission', 'role_id', $id);
            $this->sql->update('account_role', $id, $this->record($replacement));
            $this->insertMemberships($replacement);
        }

        return true;
    }

    /** @inheritDoc */
    public function remove(Role $role): bool
    {
        $id = $role->getId()->toString();
        if (!$this->validateCurrent($role) || $this->sql->hasReference('account_user_role', 'role_id', $id)) {
            return false;
        }

        $this->sql->delete('account_role', 'id', $id);

        return true;
    }

    /**
     * Checks that each authoritative Permission may still belong to this Role
     */
    private function membershipsAreCurrent(Role $role): bool
    {
        foreach ($role->getPermissionIds() as $id) {
            $permission = $this->permissions->getById($id);
            if (
                $permission === null || ($permission->getTier() === PermissionTier::SUPER_ADMIN_ONLY
                && !($role->isManaged() && $role->getName()->toString() === Role::SUPER_ADMIN_NAME))
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Inserts all memberships after the caller has fenced and validated them
     */
    private function insertMemberships(Role $role): void
    {
        foreach ($role->getPermissionIds() as $id) {
            $this->sql->insert('account_role_permission', [
                'role_id'       => $role->getId()->toString(),
                'permission_id' => $id->toString()
            ]);
        }
    }

    /**
     * Finds the Role by its unique ID or name
     */
    private function find(string $column, string $value): ?Role
    {
        $row = $this->sql->all(self::SELECT_ROLES." WHERE r.$column = :value", ['value' => $value])[0] ?? null;

        return $row === null ? null : $this->hydrate($row);
    }

    /**
     * Reconstitutes the Role's exact persisted state
     *
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): Role
    {
        $permissions = json_decode((string) $row['permissions'], true, flags: JSON_THROW_ON_ERROR);
        if (
            !is_array($permissions) || !array_is_list($permissions)
            || !array_all($permissions, static fn (mixed $member): bool => is_string($member))
        ) {
            throw new UnexpectedValueException('Invalid persisted Role membership.');
        }

        return Role::reconstitute(
            RoleId::fromString((string) $row['id']),
            RoleName::fromString((string) $row['name']),
            array_map(PermissionId::fromString(...), $permissions),
            $row['managed'] === true,
            new DateTimeImmutable((string) $row['created_at']),
            new DateTimeImmutable((string) $row['updated_at']),
            RoleRevision::fromString($row['incarnation'].':'.$row['revision'])
        );
    }

    /**
     * Serializes the Role including its exact incarnation and revision
     *
     * @return array<string, scalar>
     */
    private function record(Role $role): array
    {
        [$incarnation, $revision] = explode(':', $role->getRevision()->toString());

        return [
            'id'          => $role->getId()->toString(),
            'name'        => $role->getName()->toString(),
            'managed'     => $role->isManaged(),
            'created_at'  => $role->getCreatedAt()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP'),
            'updated_at'  => $role->getUpdatedAt()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP'),
            'incarnation' => $incarnation,
            'revision'    => $revision
        ];
    }
}
