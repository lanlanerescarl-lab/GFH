<?php

declare(strict_types=1);

namespace Gfh\Core\Repository;

/**
 * Core-database repository for the Super Admin role-permission matrix editor (SA.2b).
 *
 * Security rules:
 * - Reads safe organization metadata only (never selects connection_encrypted).
 * - Reads role_permission_defaults as read-only reference (never writes defaults).
 * - Writes (INSERT, UPDATE, DELETE) only to organization_role_permissions using prepared statements.
 */
final class SuperAdminPermissionRepository
{
    public function __construct(private readonly \PDO $core)
    {
    }

    /**
     * Safe organization list for the System Settings scope selector.
     *
     * @return list<array{id: string, slug: string, name: string, short_name: string, status: string}>
     */
    public function listOrganizations(): array
    {
        $statement = $this->core->query(
            'SELECT id, slug, name, short_name, status FROM organizations ORDER BY lower(name) ASC, slug ASC',
        );
        if ($statement === false) {
            return [];
        }

        $rows = [];
        foreach ($statement->fetchAll() as $row) {
            $rows[] = [
                'id' => (string) $row['id'],
                'slug' => (string) $row['slug'],
                'name' => (string) $row['name'],
                'short_name' => (string) $row['short_name'],
                'status' => (string) $row['status'],
            ];
        }

        return $rows;
    }

    /**
     * Fetches one organization's safe metadata by UUID, or null if not found.
     *
     * @return array{id: string, slug: string, name: string, short_name: string, status: string}|null
     */
    public function findOrganization(string $organizationId): ?array
    {
        $statement = $this->core->prepare(
            'SELECT id, slug, name, short_name, status FROM organizations WHERE id = :id',
        );
        $statement->execute(['id' => $organizationId]);
        $row = $statement->fetch();
        if ($row === false) {
            return null;
        }

        return [
            'id' => (string) $row['id'],
            'slug' => (string) $row['slug'],
            'name' => (string) $row['name'],
            'short_name' => (string) $row['short_name'],
            'status' => (string) $row['status'],
        ];
    }

    /**
     * Reads all group default rows keyed by [role][module]. Never modifies defaults.
     *
     * @return array<string, array<string, array{view: bool, edit: bool, delete: bool}>>
     */
    public function defaultsByRole(): array
    {
        $statement = $this->core->query(
            'SELECT role, module, can_view, can_edit, can_delete FROM role_permission_defaults',
        );
        if ($statement === false) {
            return [];
        }

        $matrix = [];
        foreach ($statement->fetchAll() as $row) {
            $matrix[(string) $row['role']][(string) $row['module']] = [
                'view' => (bool) $row['can_view'],
                'edit' => (bool) $row['can_edit'],
                'delete' => (bool) $row['can_delete'],
            ];
        }

        return $matrix;
    }

    /**
     * Reads group default rows for one role, keyed by module.
     *
     * @return array<string, array{view: bool, edit: bool, delete: bool}>
     */
    public function defaultsForRole(string $role): array
    {
        $statement = $this->core->prepare(
            'SELECT module, can_view, can_edit, can_delete FROM role_permission_defaults WHERE role = :role',
        );
        $statement->execute(['role' => $role]);

        $matrix = [];
        foreach ($statement->fetchAll() as $row) {
            $matrix[(string) $row['module']] = [
                'view' => (bool) $row['can_view'],
                'edit' => (bool) $row['can_edit'],
                'delete' => (bool) $row['can_delete'],
            ];
        }

        return $matrix;
    }

    /**
     * Reads all override rows for one organization, keyed by [role][module].
     *
     * @return array<string, array<string, array{view: bool, edit: bool, delete: bool}>>
     */
    public function overridesByRole(string $organizationId): array
    {
        $statement = $this->core->prepare(
            'SELECT role, module, can_view, can_edit, can_delete '
            . 'FROM organization_role_permissions WHERE organization_id = :organization_id',
        );
        $statement->execute(['organization_id' => $organizationId]);

        $matrix = [];
        foreach ($statement->fetchAll() as $row) {
            $matrix[(string) $row['role']][(string) $row['module']] = [
                'view' => (bool) $row['can_view'],
                'edit' => (bool) $row['can_edit'],
                'delete' => (bool) $row['can_delete'],
            ];
        }

        return $matrix;
    }

    /**
     * Reads override rows for one organization and role, keyed by module.
     *
     * @return array<string, array{view: bool, edit: bool, delete: bool}>
     */
    public function overridesForRole(string $organizationId, string $role): array
    {
        $statement = $this->core->prepare(
            'SELECT module, can_view, can_edit, can_delete '
            . 'FROM organization_role_permissions WHERE organization_id = :organization_id AND role = :role',
        );
        $statement->execute([
            'organization_id' => $organizationId,
            'role' => $role,
        ]);

        $matrix = [];
        foreach ($statement->fetchAll() as $row) {
            $matrix[(string) $row['module']] = [
                'view' => (bool) $row['can_view'],
                'edit' => (bool) $row['can_edit'],
                'delete' => (bool) $row['can_delete'],
            ];
        }

        return $matrix;
    }

    /** Inserts or updates one per-organization module override row. */
    public function upsertOverride(
        string $organizationId,
        string $role,
        string $module,
        bool $view,
        bool $edit,
        bool $delete,
    ): void {
        $statement = $this->core->prepare(
            'INSERT INTO organization_role_permissions (organization_id, role, module, can_view, can_edit, can_delete) '
            . 'VALUES (:organization_id, :role, :module, :can_view, :can_edit, :can_delete) '
            . 'ON CONFLICT (organization_id, role, module) DO UPDATE SET '
            . 'can_view = EXCLUDED.can_view, can_edit = EXCLUDED.can_edit, can_delete = EXCLUDED.can_delete',
        );
        $statement->bindValue('organization_id', $organizationId);
        $statement->bindValue('role', $role);
        $statement->bindValue('module', $module);
        $statement->bindValue('can_view', $view, \PDO::PARAM_BOOL);
        $statement->bindValue('can_edit', $edit, \PDO::PARAM_BOOL);
        $statement->bindValue('can_delete', $delete, \PDO::PARAM_BOOL);
        $statement->execute();
    }

    /** Deletes a single module override row when its flags return to the group default. */
    public function deleteOverride(string $organizationId, string $role, string $module): void
    {
        $statement = $this->core->prepare(
            'DELETE FROM organization_role_permissions '
            . 'WHERE organization_id = :organization_id AND role = :role AND module = :module',
        );
        $statement->execute([
            'organization_id' => $organizationId,
            'role' => $role,
            'module' => $module,
        ]);
    }

    /** Deletes every override row for one organization and role, restoring group defaults. */
    public function deleteRoleOverrides(string $organizationId, string $role): int
    {
        $statement = $this->core->prepare(
            'DELETE FROM organization_role_permissions '
            . 'WHERE organization_id = :organization_id AND role = :role',
        );
        $statement->execute([
            'organization_id' => $organizationId,
            'role' => $role,
        ]);

        return $statement->rowCount();
    }
}
