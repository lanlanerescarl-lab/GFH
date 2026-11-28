<?php

declare(strict_types=1);

namespace Gfh\Tests\Unit;

use Gfh\Core\Auth\Modules;
use Gfh\Core\Auth\StaffUser;
use Gfh\Core\Http\HttpException;
use Gfh\Core\Repository\MembershipRepository;
use Gfh\Core\Repository\PermissionRepository;
use Gfh\Core\Repository\SuperAdminPermissionRepository;
use Gfh\Core\Service\AuditService;
use Gfh\Core\Service\PermissionService;
use Gfh\Core\Service\SuperAdminPermissionService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Batch SA.2b unit tests (no database, no SQLite — stubs only):
 * service-level permission enforcement on SuperAdminPermissionService, server-side guard rules
 * (Admin locked, unknown role/module/action, edit-requires-view, delete-requires-edit, malformed org ID),
 * and verification of database/roles/03_grant_core.sql privilege boundaries.
 */
final class SuperAdminBatch2bUnitTest extends TestCase
{
    private function service(): SuperAdminPermissionService
    {
        $pdo = (new \ReflectionClass(\PDO::class))->newInstanceWithoutConstructor();
        $permissions = new PermissionService(new MembershipRepository($pdo), new PermissionRepository($pdo));

        return new SuperAdminPermissionService(
            $pdo,
            new SuperAdminPermissionRepository($pdo),
            $permissions,
            new AuditService($pdo),
        );
    }

    private function superAdmin(): StaffUser
    {
        return new StaffUser('00000000-0000-4000-8000-000000000001', 'Super Admin', 'sa@example.test', 'super_admin', 'active');
    }

    public function testServiceRefusesUnauthorizedActorsEvenWhenControllersAreBypassed(): void
    {
        $service = $this->service();
        $orgId = '00000000-0000-4000-8000-000000000099';

        $blockedView = [
            new StaffUser('00000000-0000-4000-8000-000000000010', 'Org Admin', 'org@example.test', null, 'active'),
            new StaffUser('00000000-0000-4000-8000-000000000011', 'Inactive SA', 'off@example.test', 'super_admin', 'inactive'),
            new StaffUser('00000000-0000-4000-8000-000000000012', 'Pending GV', 'pend@example.test', 'group_viewer', 'pending'),
        ];

        foreach ($blockedView as $actor) {
            try {
                $service->viewMatrix($actor, null);
                $this->fail('Expected 403 on viewMatrix for ' . $actor->email);
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->status());
            }
        }

        $blockedWrite = [
            new StaffUser('00000000-0000-4000-8000-000000000020', 'Group Viewer', 'gv@example.test', 'group_viewer', 'active'),
            ...$blockedView,
        ];

        foreach ($blockedWrite as $actor) {
            foreach ([
                fn () => $service->saveRole($actor, $orgId, 'staff', []),
                fn () => $service->resetRole($actor, $orgId, 'staff'),
            ] as $call) {
                try {
                    $call();
                    $this->fail('Expected 403 on write method for ' . $actor->email);
                } catch (HttpException $exception) {
                    $this->assertSame(403, $exception->status());
                }
            }
        }
    }

    /** @return array<string, array{string, string}> */
    public static function nonEditableRoles(): array
    {
        return [
            'locked admin' => ['admin', 'locked'],
            'uppercase admin' => ['ADMIN', 'Unknown'],
            'group super_admin' => ['super_admin', 'Unknown'],
            'group viewer' => ['group_viewer', 'Unknown'],
            'unknown owner' => ['owner', 'Unknown'],
            'empty role' => ['', 'Unknown'],
        ];
    }

    #[DataProvider('nonEditableRoles')]
    public function testSaveAndResetRefuseAdminAndUnknownRoles(string $role, string $expectedSnippet): void
    {
        $service = $this->service();
        $actor = $this->superAdmin();
        $orgId = '00000000-0000-4000-8000-000000000099';

        foreach ([
            fn () => $service->saveRole($actor, $orgId, $role, []),
            fn () => $service->resetRole($actor, $orgId, $role),
        ] as $call) {
            try {
                $call();
                $this->fail('Expected 422 for role ' . $role);
            } catch (HttpException $exception) {
                $this->assertSame(422, $exception->status());
                $fields = $exception->fields();
                $this->assertArrayHasKey('role', $fields);
                $this->assertStringContainsString($expectedSnippet, $fields['role']);
            }
        }
    }

    /** @return array<string, array{array<mixed>, string, string}> */
    public static function invalidModuleFlagPayloads(): array
    {
        return [
            'edit without view' => [
                ['products' => ['view' => false, 'edit' => true, 'delete' => false]],
                'permissions.products',
                'Products',
            ],
            'delete without edit (view true)' => [
                ['inventory' => ['view' => true, 'edit' => false, 'delete' => true]],
                'permissions.inventory',
                'Inventory',
            ],
            'delete without view or edit' => [
                ['sales' => ['view' => false, 'edit' => false, 'delete' => true]],
                'permissions.sales',
                'Sales & Customers',
            ],
            'edit via checkbox string without view' => [
                ['procurement' => ['edit' => '1']],
                'permissions.procurement',
                'Procurement',
            ],
            'unknown module key' => [
                ['billing' => ['view' => true]],
                'permissions',
                'billing',
            ],
            'group module rejected as org module' => [
                ['users_access' => ['view' => true]],
                'permissions',
                'users_access',
            ],
            'unknown action key' => [
                ['pos' => ['view' => true, 'approve' => true]],
                'permissions.pos',
                'POS',
            ],
            'invalid boolean value' => [
                ['dashboard' => ['view' => 'maybe']],
                'permissions.dashboard',
                'Dashboard',
            ],
            'non-array module payload' => [
                ['reports_admin' => 'yes'],
                'permissions.reports_admin',
                'Reports & Admin',
            ],
        ];
    }

    /** @param array<mixed> $payload */
    #[DataProvider('invalidModuleFlagPayloads')]
    public function testValidateModuleFlagsRefusesInvalidCombinationsAndNamesTheModule(
        array $payload,
        string $expectedField,
        string $expectedModuleName,
    ): void {
        try {
            SuperAdminPermissionService::validateModuleFlags($payload);
            $this->fail('Expected 422 for invalid module flags.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->status());
            $fields = $exception->fields();
            $this->assertArrayHasKey($expectedField, $fields);
            $this->assertStringContainsString($expectedModuleName, $fields[$expectedField]);
        }
    }

    public function testValidateModuleFlagsAcceptsValidHierarchyAndDefaultsOmittedFlagsToFalse(): void
    {
        $normalized = SuperAdminPermissionService::validateModuleFlags([
            'dashboard' => ['view' => '1'],
            'inventory' => ['view' => '1', 'edit' => '1'],
            'products' => ['view' => true, 'edit' => true, 'delete' => true],
            'pos' => ['view' => '0', 'edit' => '', 'delete' => null],
        ]);

        $this->assertSame(Modules::ORGANIZATION, array_keys($normalized));
        $this->assertSame(['view' => true, 'edit' => false, 'delete' => false], $normalized['dashboard']);
        $this->assertSame(['view' => true, 'edit' => true, 'delete' => false], $normalized['inventory']);
        $this->assertSame(['view' => true, 'edit' => true, 'delete' => true], $normalized['products']);
        $this->assertSame(['view' => false, 'edit' => false, 'delete' => false], $normalized['procurement']);
        $this->assertSame(['view' => false, 'edit' => false, 'delete' => false], $normalized['sales']);
        $this->assertSame(['view' => false, 'edit' => false, 'delete' => false], $normalized['reports_admin']);
        $this->assertSame(['view' => false, 'edit' => false, 'delete' => false], $normalized['pos']);
    }

    public function testMalformedOrganizationUuidReturns404BeforeDatabaseAccess(): void
    {
        $service = $this->service();
        $actor = $this->superAdmin();

        foreach ([
            fn () => $service->saveRole($actor, 'not-a-uuid', 'staff', []),
            fn () => $service->resetRole($actor, 'not-a-uuid', 'staff'),
        ] as $call) {
            try {
                $call();
                $this->fail('Expected 404 for malformed organization UUID.');
            } catch (HttpException $exception) {
                $this->assertSame(404, $exception->status());
            }
        }
    }

    public function testCoreGrantScriptGrantsInsertUpdateDeleteOnlyOnOrganizationRolePermissions(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 2) . '/database/roles/03_grant_core.sql');
        $this->assertNotSame('', $script);

        // Strip SQL line comments so assertions inspect actual GRANT statements only.
        $withoutComments = (string) preg_replace('/--[^\r\n]*/', '', $script);

        $this->assertMatchesRegularExpression(
            '/GRANT\s+INSERT\s*,\s*UPDATE\s*,\s*DELETE\s+ON\s+organization_role_permissions\s+TO\s+gfh_core_app\s*;/i',
            $withoutComments,
        );

        // No other table receives combined INSERT, UPDATE, DELETE; defaults remain SELECT-only.
        preg_match_all('/GRANT\s+INSERT\s*,\s*UPDATE\s*,\s*DELETE\s+ON\s+([^;]+?)\s+TO\s+gfh_core_app\s*;/i', $withoutComments, $matches);
        $this->assertCount(1, $matches[1]);
        $this->assertSame('organization_role_permissions', trim($matches[1][0]));

        $this->assertDoesNotMatchRegularExpression('/role_permission_defaults/i', $withoutComments);
    }
}
