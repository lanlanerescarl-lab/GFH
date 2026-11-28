<?php

declare(strict_types=1);

namespace Gfh\Core\Controller\SuperAdmin;

use Gfh\Core\Auth\Modules;
use Gfh\Core\Auth\StaffUser;
use Gfh\Core\Http\HttpException;
use Gfh\Core\Http\Request;
use Gfh\Core\Http\Response;
use Gfh\Core\Service\SuperAdminPermissionService;

/**
 * System Settings (/superadmin/settings, SA.2b role permissions; SA.4 adds organization controls).
 *
 * Group Viewers can inspect Group defaults and any organization's effective role-permission matrix
 * read-only (no forms or controls). Super Admins can save or reset per-organization overrides for
 * Manager, Staff and Cashier; Admin is always locked and defaults are never written.
 */
final class SettingsController extends SuperAdminPageController
{
    public function index(Request $request): Response
    {
        $staff = $this->authorize($request, 'system_settings', 'view');
        $rawScope = $request->query()['scope'] ?? null;
        $scope = is_string($rawScope) ? $rawScope : null;

        return $this->renderSettings($request, $staff, $scope);
    }

    public function savePermissions(Request $request): Response
    {
        $staff = $this->authorize($request, 'system_settings', 'edit');
        $orgId = (string) $request->param('orgId', '');
        $role = (string) $request->param('role', '');

        $rawModules = $request->input('modules');
        if ($rawModules === null) {
            $submittedModules = [];
        } elseif (is_array($rawModules)) {
            $submittedModules = $rawModules;
        } else {
            // Non-array payload is forwarded as an invalid entry so the service refuses it with 422.
            $submittedModules = ['invalid' => $rawModules];
        }

        try {
            $result = $this->services->superAdminPermissions()->saveRole($staff, $orgId, $role, $submittedModules);
        } catch (HttpException $exception) {
            if ($exception->status() === 403 || $exception->status() === 404) {
                throw $exception;
            }

            return $this->renderSettings(
                $request,
                $staff,
                $orgId,
                [
                    'errorRole' => $role,
                    'roleErrors' => $this->errorsOf($exception, 'permissions'),
                    'submittedFlags' => self::extractSubmittedFlags($submittedModules),
                ],
                $exception->status(),
            );
        }

        $roleLabel = SuperAdminPermissionService::roleLabel($result['role']);
        $orgName = $result['organization']['name'];
        $this->flash(
            $request,
            'ok',
            'Permissions updated.',
            sprintf('Saved %s permissions for %s. Changes take effect on the next request.', $roleLabel, $orgName),
        );

        return Response::redirect($request->basePath() . '/superadmin/settings?scope=' . rawurlencode($result['organization']['id']));
    }

    public function resetPermissions(Request $request): Response
    {
        $staff = $this->authorize($request, 'system_settings', 'edit');
        $orgId = (string) $request->param('orgId', '');
        $role = (string) $request->param('role', '');

        try {
            $result = $this->services->superAdminPermissions()->resetRole($staff, $orgId, $role);
        } catch (HttpException $exception) {
            if ($exception->status() === 403 || $exception->status() === 404) {
                throw $exception;
            }

            return $this->renderSettings(
                $request,
                $staff,
                $orgId,
                [
                    'errorRole' => $role,
                    'roleErrors' => $this->errorsOf($exception, 'role'),
                ],
                $exception->status(),
            );
        }

        $roleLabel = SuperAdminPermissionService::roleLabel($result['role']);
        $orgName = $result['organization']['name'];
        $this->flash(
            $request,
            'ok',
            'Permissions reset to defaults.',
            sprintf('Removed custom overrides for %s in %s. Group defaults now apply.', $roleLabel, $orgName),
        );

        return Response::redirect($request->basePath() . '/superadmin/settings?scope=' . rawurlencode($result['organization']['id']));
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function renderSettings(
        Request $request,
        StaffUser $staff,
        ?string $scope,
        array $extra = [],
        int $status = 200,
    ): Response {
        $matrix = $this->services->superAdminPermissions()->viewMatrix($staff, $scope);

        return $this->render($request, $staff, 'system_settings', 'settings', $extra + [
            'scope' => $matrix['scope'],
            'mode' => $matrix['mode'],
            'organization' => $matrix['organization'],
            'organizations' => $matrix['organizations'],
            'roles' => $matrix['roles'],
            'scopeWarning' => $matrix['scope_warning'],
            'canEdit' => $this->can($staff, 'system_settings', 'edit'),
            'errorRole' => null,
            'roleErrors' => [],
            'submittedFlags' => [],
        ], $status);
    }

    /**
     * Preserves checkbox ticks for known modules on a 422 re-render without trusting unknown keys.
     *
     * @param array<mixed> $rawModules
     * @return array<string, array{view: bool, edit: bool, delete: bool}>
     */
    private static function extractSubmittedFlags(array $rawModules): array
    {
        $flags = [];
        foreach (Modules::ORGANIZATION as $module) {
            $row = is_array($rawModules[$module] ?? null) ? $rawModules[$module] : [];
            $flags[$module] = [
                'view' => self::isChecked($row['view'] ?? false),
                'edit' => self::isChecked($row['edit'] ?? false),
                'delete' => self::isChecked($row['delete'] ?? false),
            ];
        }

        return $flags;
    }

    private static function isChecked(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'true' || $value === 'on';
    }
}
