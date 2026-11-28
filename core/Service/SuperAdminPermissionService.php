<?php

declare(strict_types=1);

namespace Gfh\Core\Service;

use Gfh\Core\Auth\Modules;
use Gfh\Core\Auth\StaffUser;
use Gfh\Core\Database\Database;
use Gfh\Core\Http\HttpException;
use Gfh\Core\Repository\SuperAdminPermissionRepository;
use Gfh\Core\Support\Uuid;

/**
 * Super Admin role-permission matrix editor (SA.2b).
 *
 * Reads group defaults and per-organization overrides from the core database (never opening an
 * organization database and never writing role_permission_defaults). Validates and saves one
 * organization and one editable role at a time inside a single transaction, and resets one role
 * back to group defaults. Every save and reset is audited in the core audit log.
 */
final class SuperAdminPermissionService
{
    /** Roles that can never be overridden or reset through the editor. */
    public const LOCKED_ROLES = ['admin'];

    /** Organization roles editable per organization. */
    public const EDITABLE_ROLES = ['manager', 'staff', 'cashier'];

    /** @var array<string, string> */
    public const ROLE_LABELS = [
        'admin' => 'Admin',
        'manager' => 'Manager',
        'staff' => 'Staff',
        'cashier' => 'Cashier',
    ];

    /** @var array<string, string> */
    public const MODULE_LABELS = [
        'dashboard' => 'Dashboard',
        'inventory' => 'Inventory',
        'products' => 'Products',
        'procurement' => 'Procurement',
        'sales' => 'Sales & Customers',
        'reports_admin' => 'Reports & Admin',
        'pos' => 'POS',
    ];

    public function __construct(
        private readonly \PDO $core,
        private readonly SuperAdminPermissionRepository $repository,
        private readonly PermissionService $permissions,
        private readonly AuditService $audit,
    ) {
    }

    /**
     * Loads the role-permission matrix for either Group defaults (read-only) or one organization.
     *
     * @return array{
     *     scope: string,
     *     mode: 'defaults'|'organization',
     *     organization: array{id: string, slug: string, name: string, short_name: string, status: string}|null,
     *     organizations: list<array{id: string, slug: string, name: string, short_name: string, status: string}>,
     *     roles: list<array{
     *         role: string,
     *         label: string,
     *         locked: bool,
     *         editable: bool,
     *         override_count: int,
     *         modules: list<array{
     *             module: string,
     *             label: string,
     *             view: bool,
     *             edit: bool,
     *             delete: bool,
     *             source: 'default'|'override',
     *             source_label: string,
     *             default_view: bool,
     *             default_edit: bool,
     *             default_delete: bool,
     *         }>,
     *     }>,
     *     scope_warning: string|null,
     * }
     * @throws HttpException 403 when the actor lacks system_settings:view
     */
    public function viewMatrix(StaffUser $actor, ?string $scope = null): array
    {
        $this->permissions->assert($actor, null, 'system_settings', 'view');

        $organizations = $this->repository->listOrganizations();
        $cleanScope = trim((string) ($scope ?? ''));

        $selectedOrg = null;
        $scopeWarning = null;
        if ($cleanScope !== '' && $cleanScope !== 'defaults') {
            foreach ($organizations as $org) {
                if ($org['id'] === $cleanScope || $org['slug'] === $cleanScope) {
                    $selectedOrg = $org;
                    break;
                }
            }
            if ($selectedOrg === null) {
                $scopeWarning = 'The selected organization could not be found. Showing group defaults instead.';
            }
        }

        $defaultsByRole = $this->repository->defaultsByRole();
        $overridesByRole = $selectedOrg !== null
            ? $this->repository->overridesByRole($selectedOrg['id'])
            : [];

        $roles = [];
        foreach (Modules::ROLES as $role) {
            $roleDefaults = $defaultsByRole[$role] ?? [];
            $roleOverrides = $overridesByRole[$role] ?? [];
            $modules = [];
            $overrideCount = 0;

            foreach (Modules::ORGANIZATION as $module) {
                $defaultFlags = $roleDefaults[$module] ?? ['view' => false, 'edit' => false, 'delete' => false];
                $hasOverride = $selectedOrg !== null && array_key_exists($module, $roleOverrides);
                $effective = $hasOverride ? $roleOverrides[$module] : $defaultFlags;

                if ($hasOverride) {
                    $overrideCount++;
                }

                $modules[] = [
                    'module' => $module,
                    'label' => self::moduleLabel($module),
                    'view' => $effective['view'],
                    'edit' => $effective['edit'],
                    'delete' => $effective['delete'],
                    'source' => $hasOverride ? 'override' : 'default',
                    'source_label' => $hasOverride ? 'Override' : 'Default',
                    'default_view' => $defaultFlags['view'],
                    'default_edit' => $defaultFlags['edit'],
                    'default_delete' => $defaultFlags['delete'],
                ];
            }

            $locked = in_array($role, self::LOCKED_ROLES, true);
            $roles[] = [
                'role' => $role,
                'label' => self::roleLabel($role),
                'locked' => $locked,
                'editable' => $selectedOrg !== null && !$locked,
                'override_count' => $overrideCount,
                'modules' => $modules,
            ];
        }

        return [
            'scope' => $selectedOrg !== null ? $selectedOrg['id'] : 'defaults',
            'mode' => $selectedOrg !== null ? 'organization' : 'defaults',
            'organization' => $selectedOrg,
            'organizations' => $organizations,
            'roles' => $roles,
            'scope_warning' => $scopeWarning,
        ];
    }

    /**
     * Validates and saves per-organization overrides for one editable role in a single transaction.
     * Modules that differ from group defaults are upserted in organization_role_permissions; modules
     * matching group defaults have any prior override row removed. Defaults are never modified.
     *
     * @param array<mixed> $submittedModules keyed by module => ['view' => ..., 'edit' => ..., 'delete' => ...]
     * @return array{
     *     organization: array{id: string, slug: string, name: string, short_name: string, status: string},
     *     role: string,
     *     old: array<string, array{view: bool, edit: bool, delete: bool}>,
     *     new: array<string, array{view: bool, edit: bool, delete: bool}>,
     * }
     * @throws HttpException 403 when unauthorized, 404 when org missing, 422 on invalid role/module/flags
     */
    public function saveRole(StaffUser $actor, string $organizationId, string $role, array $submittedModules): array
    {
        $this->permissions->assert($actor, null, 'system_settings', 'edit');
        $this->assertEditableRole($role);
        $newFlags = self::validateModuleFlags($submittedModules);
        $organization = $this->requireOrganization($organizationId);

        /** @var array{old: array<string, array{view: bool, edit: bool, delete: bool}>, new: array<string, array{view: bool, edit: bool, delete: bool}>} $outcome */
        $outcome = Database::transaction($this->core, function () use ($actor, $organization, $role, $newFlags): array {
            $defaults = $this->repository->defaultsForRole($role);
            $existingOverrides = $this->repository->overridesForRole($organization['id'], $role);
            $oldFlags = self::effectiveMatrix($defaults, $existingOverrides);

            foreach (Modules::ORGANIZATION as $module) {
                $target = $newFlags[$module];
                $default = $defaults[$module] ?? ['view' => false, 'edit' => false, 'delete' => false];

                if ($target === $default) {
                    $this->repository->deleteOverride($organization['id'], $role, $module);
                } else {
                    $this->repository->upsertOverride(
                        $organization['id'],
                        $role,
                        $module,
                        $target['view'],
                        $target['edit'],
                        $target['delete'],
                    );
                }
            }

            $this->audit->core(
                action: 'permissions.updated',
                actorUserId: $actor->id,
                organizationId: $organization['id'],
                entity: 'organization_role_permissions',
                entityId: $organization['id'] . ':' . $role,
                detail: [
                    'summary' => sprintf('Updated %s permissions for %s', self::roleLabel($role), $organization['name']),
                    'organization_id' => $organization['id'],
                    'organization_slug' => $organization['slug'],
                    'organization_name' => $organization['name'],
                    'role' => $role,
                    'old' => $oldFlags,
                    'new' => $newFlags,
                ],
            );

            return ['old' => $oldFlags, 'new' => $newFlags];
        });

        return [
            'organization' => $organization,
            'role' => $role,
            'old' => $outcome['old'],
            'new' => $outcome['new'],
        ];
    }

    /**
     * Removes all organization_role_permissions overrides for one organization and editable role
     * in a single transaction, restoring group defaults and writing one core audit entry.
     *
     * @return array{
     *     organization: array{id: string, slug: string, name: string, short_name: string, status: string},
     *     role: string,
     *     removed: int,
     *     old: array<string, array{view: bool, edit: bool, delete: bool}>,
     *     new: array<string, array{view: bool, edit: bool, delete: bool}>,
     * }
     * @throws HttpException 403 when unauthorized, 404 when org missing, 422 on locked/unknown role
     */
    public function resetRole(StaffUser $actor, string $organizationId, string $role): array
    {
        $this->permissions->assert($actor, null, 'system_settings', 'edit');
        $this->assertEditableRole($role);
        $organization = $this->requireOrganization($organizationId);

        /** @var array{removed: int, old: array<string, array{view: bool, edit: bool, delete: bool}>, new: array<string, array{view: bool, edit: bool, delete: bool}>} $outcome */
        $outcome = Database::transaction($this->core, function () use ($actor, $organization, $role): array {
            $defaults = $this->repository->defaultsForRole($role);
            $existingOverrides = $this->repository->overridesForRole($organization['id'], $role);
            $oldFlags = self::effectiveMatrix($defaults, $existingOverrides);
            $newFlags = self::effectiveMatrix($defaults, []);

            $removed = $this->repository->deleteRoleOverrides($organization['id'], $role);

            $this->audit->core(
                action: 'permissions.reset',
                actorUserId: $actor->id,
                organizationId: $organization['id'],
                entity: 'organization_role_permissions',
                entityId: $organization['id'] . ':' . $role,
                detail: [
                    'summary' => sprintf('Reset %s permissions to defaults for %s', self::roleLabel($role), $organization['name']),
                    'organization_id' => $organization['id'],
                    'organization_slug' => $organization['slug'],
                    'organization_name' => $organization['name'],
                    'role' => $role,
                    'old' => $oldFlags,
                    'new' => $newFlags,
                ],
            );

            return [
                'removed' => $removed,
                'old' => $oldFlags,
                'new' => $newFlags,
            ];
        });

        return [
            'organization' => $organization,
            'role' => $role,
            'removed' => $outcome['removed'],
            'old' => $outcome['old'],
            'new' => $outcome['new'],
        ];
    }

    /**
     * Validates submitted module flags: refuses unknown modules, unknown actions, malformed flag
     * values, edit without view, and delete without edit.
     *
     * @param array<mixed> $submittedModules
     * @return array<string, array{view: bool, edit: bool, delete: bool}>
     * @throws HttpException 422
     */
    public static function validateModuleFlags(array $submittedModules): array
    {
        $errors = [];

        foreach ($submittedModules as $moduleKey => $rawFlags) {
            if (!is_string($moduleKey) || !Modules::isOrganizationModule($moduleKey)) {
                $errors['permissions'] = sprintf('Unknown module "%s".', (string) $moduleKey);
                continue;
            }
            if (!is_array($rawFlags)) {
                $errors['permissions.' . $moduleKey] = sprintf('%s: Invalid permission values.', self::moduleLabel($moduleKey));
                continue;
            }
            foreach (array_keys($rawFlags) as $actionKey) {
                if (!is_string($actionKey) || !in_array($actionKey, Modules::ACTIONS, true)) {
                    $errors['permissions.' . $moduleKey] = sprintf(
                        '%s: Unknown permission action "%s".',
                        self::moduleLabel($moduleKey),
                        (string) $actionKey,
                    );
                }
            }
        }

        if ($errors !== []) {
            throw HttpException::unprocessable($errors);
        }

        $normalized = [];
        foreach (Modules::ORGANIZATION as $module) {
            $rawFlags = is_array($submittedModules[$module] ?? null) ? $submittedModules[$module] : [];
            $label = self::moduleLabel($module);

            $view = self::parseFlag($rawFlags['view'] ?? false);
            $edit = self::parseFlag($rawFlags['edit'] ?? false);
            $delete = self::parseFlag($rawFlags['delete'] ?? false);

            if ($view === null || $edit === null || $delete === null) {
                $errors['permissions.' . $module] = sprintf('%s: Permission flags must be yes or no.', $label);
                continue;
            }

            // Hierarchy rule: delete requires edit, and edit requires view.
            if ($delete && !$edit && !$view) {
                $errors['permissions.' . $module] = sprintf(
                    '%s: Delete permission requires Edit and View permissions.',
                    $label,
                );
            } elseif ($delete && !$edit) {
                $errors['permissions.' . $module] = sprintf(
                    '%s: Delete permission requires Edit permission.',
                    $label,
                );
            } elseif ($edit && !$view) {
                $errors['permissions.' . $module] = sprintf(
                    '%s: Edit permission requires View permission.',
                    $label,
                );
            }

            $normalized[$module] = [
                'view' => $view,
                'edit' => $edit,
                'delete' => $delete,
            ];
        }

        if ($errors !== []) {
            throw HttpException::unprocessable($errors);
        }

        return $normalized;
    }

    public static function moduleLabel(string $module): string
    {
        return self::MODULE_LABELS[$module] ?? $module;
    }

    public static function roleLabel(string $role): string
    {
        return self::ROLE_LABELS[$role] ?? $role;
    }

    /**
     * Combines defaults and overrides in the exact same way PermissionRepository::matrix() does
     * (COALESCE(override, default) per module, false when missing).
     *
     * @param array<string, array{view: bool, edit: bool, delete: bool}> $defaults
     * @param array<string, array{view: bool, edit: bool, delete: bool}> $overrides
     * @return array<string, array{view: bool, edit: bool, delete: bool}>
     */
    private static function effectiveMatrix(array $defaults, array $overrides): array
    {
        $effective = [];
        foreach (Modules::ORGANIZATION as $module) {
            $fallback = $defaults[$module] ?? ['view' => false, 'edit' => false, 'delete' => false];
            $effective[$module] = $overrides[$module] ?? $fallback;
        }

        return $effective;
    }

    private function assertEditableRole(string $role): void
    {
        if (in_array($role, self::LOCKED_ROLES, true)) {
            throw HttpException::unprocessable([
                'role' => sprintf('The %s role is locked and cannot be edited or reset.', self::roleLabel($role)),
            ]);
        }

        if (!in_array($role, self::EDITABLE_ROLES, true)) {
            throw HttpException::unprocessable([
                'role' => sprintf('Unknown or non-editable role "%s".', $role),
            ]);
        }
    }

    /** @return array{id: string, slug: string, name: string, short_name: string, status: string} */
    private function requireOrganization(string $organizationId): array
    {
        if (!Uuid::isValid($organizationId)) {
            throw HttpException::notFound('That organization could not be found.');
        }

        return $this->repository->findOrganization($organizationId)
            ?? throw HttpException::notFound('That organization could not be found.');
    }

    private static function parseFlag(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === null || $value === '' || $value === 0 || $value === '0' || $value === 'false' || $value === 'off') {
            return false;
        }
        if ($value === 1 || $value === '1' || $value === 'true' || $value === 'on') {
            return true;
        }

        return null;
    }
}
