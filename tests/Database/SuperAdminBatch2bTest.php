<?php

declare(strict_types=1);

namespace Gfh\Tests\Database;

use Gfh\Core\App;
use Gfh\Core\Auth\Modules;
use Gfh\Core\Auth\Session;
use Gfh\Core\Http\Request;
use Gfh\Core\Http\Response;
use Gfh\Core\Repository\MembershipRepository;
use Gfh\Core\Repository\PermissionRepository;
use Gfh\Core\Service\PermissionService;
use Gfh\Core\Support\Services;
use Gfh\Tests\Support\DatabaseTestCase;
use Gfh\Tests\Support\TestKit;

/**
 * Batch SA.2b end-to-end tests through the real App + Router + core/routes.php + middleware stack
 * and real PostgreSQL core database. Never opens an organization database.
 *
 * Covers: role matrix (Super Admin, Group Viewer, org roles, customer, guest) and CSRF on every POST;
 * server guard rules (Admin locked, unknown org/role/module, edit-without-view, delete-without-edit,
 * transaction atomicity); save then read via fresh PermissionService; isolation across organizations;
 * reset to defaults; Default/Override Source badges; core audit entries with old/new flags and no secrets;
 * HTML escaping; zero organization DB connections; and gfh_core_app table privileges.
 */
final class SuperAdminBatch2bTest extends DatabaseTestCase
{
    private const IP = '198.51.100.92';

    private App $app;
    private bool $booted = false;
    private int $orgDbFactoryCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = App::boot(dirname(__DIR__, 2));
        $this->booted = true;
        $this->orgDbFactoryCalls = 0;
    }

    protected function tearDown(): void
    {
        if ($this->booted) {
            restore_error_handler();
            restore_exception_handler();
        }
        parent::tearDown();
    }

    /** @return array{services: Services, staff: Session, customer: Session} */
    private function browser(?string $staffId = null, ?string $customerId = null): array
    {
        $staffSession = Session::inMemory('staff', $this->app->config(), $staffId === null ? [] : ['user_id' => $staffId]);
        $customerSession = Session::inMemory('customer', $this->app->config(), $customerId === null ? [] : ['user_id' => $customerId]);

        $factory = function (): \PDO {
            $this->orgDbFactoryCalls++;
            throw new \RuntimeException('Super Admin SA.2b must never open an organization database.');
        };

        $services = new Services(
            $this->app,
            false,
            $this->core,
            null,
            testSessions: ['staff' => $staffSession, 'customer' => $customerSession],
            orgConnectionFactory: $factory,
        );

        return ['services' => $services, 'staff' => $staffSession, 'customer' => $customerSession];
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $query
     */
    private function call(
        array $browser,
        string $method,
        string $path,
        array $post = [],
        array $query = [],
        bool|string $csrf = true,
    ): Response {
        if ($method === 'POST' && $csrf !== false) {
            $post['_csrf'] = $csrf === true
                ? $browser['services']->csrf($browser['staff'])->token()
                : $csrf;
        }

        return $this->app->handle(
            new Request($method, $path, query: $query, post: $post, server: ['REMOTE_ADDR' => self::IP]),
            $browser['services'],
        );
    }

    private function freshPermissions(): PermissionService
    {
        return new PermissionService(
            new MembershipRepository($this->core),
            new PermissionRepository($this->core),
        );
    }

    /** @return array<string, array{view: string, edit: string, delete: string}> */
    private function staffDefaultFormPayload(): array
    {
        return [
            'dashboard' => ['view' => '1'],
            'inventory' => ['view' => '1', 'edit' => '1'],
            'products' => ['view' => '1'],
            'procurement' => ['view' => '1'],
            'sales' => ['view' => '1'],
        ];
    }

    // ------------------------------------------------------------------ 1. Role matrix & CSRF

    public function testRoleMatrixAndCsrfOnSettingsAndPermissionWriteRoutes(): void
    {
        $org = $this->kit->organization('sa2b-matrix-' . bin2hex(random_bytes(3)));
        $sa = $this->kit->staff('sa2b-sa@example.test', TestKit::PASSWORD, 'super_admin', 'active', 'Super Boss');
        $gv = $this->kit->staff('sa2b-gv@example.test', TestKit::PASSWORD, 'group_viewer', 'active', 'Group Watcher');
        $customer = $this->kit->auth->registerCustomer('Shopper', 'sa2b-cust@example.test', TestKit::PASSWORD);

        $savePath = '/superadmin/settings/permissions/' . $org->id . '/staff';
        $resetPath = '/superadmin/settings/permissions/' . $org->id . '/staff/reset';
        $validPayload = ['modules' => $this->staffDefaultFormPayload() + ['products' => ['view' => '1', 'edit' => '1']]];

        // Super Admin: Group defaults scope is read-only; org scope shows editable checkboxes for Manager/Staff/Cashier
        // and read-only Locked card for Admin.
        $saBrowser = $this->browser($sa->id);
        $defaultsResp = $this->call($saBrowser, 'GET', '/superadmin/settings');
        $this->assertSame(200, $defaultsResp->status());
        $this->assertSame('no-store', $defaultsResp->header('Cache-Control'));
        $this->assertStringContainsString('Organization role-permission matrix', $defaultsResp->body());
        $this->assertStringContainsString('Group defaults (read-only reference)', $defaultsResp->body());
        $this->assertStringNotContainsString('type="checkbox"', $defaultsResp->body());
        $this->assertStringNotContainsString('/settings/permissions/', $defaultsResp->body());

        $orgResp = $this->call($saBrowser, 'GET', '/superadmin/settings', query: ['scope' => $org->id]);
        $this->assertSame(200, $orgResp->status());
        $this->assertSame('no-store', $orgResp->header('Cache-Control'));
        $orgBody = $orgResp->body();
        $this->assertStringContainsString('Locked', $orgBody);
        $this->assertStringContainsString('action="/superadmin/settings/permissions/' . $org->id . '/manager"', $orgBody);
        $this->assertStringContainsString('action="/superadmin/settings/permissions/' . $org->id . '/staff"', $orgBody);
        $this->assertStringContainsString('action="/superadmin/settings/permissions/' . $org->id . '/cashier"', $orgBody);
        $this->assertStringContainsString('action="/superadmin/settings/permissions/' . $org->id . '/staff/reset"', $orgBody);
        $this->assertStringNotContainsString('action="/superadmin/settings/permissions/' . $org->id . '/admin"', $orgBody);
        $this->assertStringContainsString('type="checkbox"', $orgBody);
        $this->assertStringContainsString('Reset to default', $orgBody);
        $this->assertStringContainsString('/assets/superadmin/js/permissions-matrix.js', $orgBody);

        // Group Viewer: sees read-only tables on both scopes with ZERO checkboxes or write controls, and 403 on every POST.
        $gvBrowser = $this->browser($gv->id);
        foreach ([[], ['scope' => $org->id]] as $query) {
            $gvResp = $this->call($gvBrowser, 'GET', '/superadmin/settings', query: $query);
            $this->assertSame(200, $gvResp->status());
            $this->assertSame('no-store', $gvResp->header('Cache-Control'));
            $gvBody = $gvResp->body();
            $this->assertStringContainsString('View only', $gvBody);
            $this->assertStringContainsString('Organization role-permission matrix', $gvBody);
            $this->assertStringNotContainsString('type="checkbox"', $gvBody);
            $this->assertStringNotContainsString('Save Manager permissions', $gvBody);
            $this->assertStringNotContainsString('Save Staff permissions', $gvBody);
            $this->assertStringNotContainsString('Save Cashier permissions', $gvBody);
            $this->assertStringNotContainsString('Reset to default', $gvBody);
            $this->assertStringNotContainsString('/settings/permissions/', $gvBody);
            $this->assertStringNotContainsString('permissions-matrix.js', $gvBody);
        }

        $auditBefore = (int) $this->core->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
        $overridesBefore = (int) $this->core->query('SELECT COUNT(*) FROM organization_role_permissions')->fetchColumn();

        $this->assertSame(403, $this->call($gvBrowser, 'POST', $savePath, $validPayload)->status());
        $this->assertSame(403, $this->call($gvBrowser, 'POST', $resetPath)->status());

        // Organization roles (admin, manager, staff, cashier): 403 on GET and every POST.
        foreach (Modules::ROLES as $role) {
            $member = $this->kit->member($org, 'sa2b-' . $role . '@example.test', $role);
            $desk = $this->browser($member->id);
            $this->assertSame(403, $this->call($desk, 'GET', '/superadmin/settings')->status(), "$role GET");
            $this->assertSame(403, $this->call($desk, 'GET', '/superadmin/settings', query: ['scope' => $org->id])->status(), "$role GET org");
            $this->assertSame(403, $this->call($desk, 'POST', $savePath, $validPayload)->status(), "$role POST save");
            $this->assertSame(403, $this->call($desk, 'POST', $resetPath)->status(), "$role POST reset");
        }

        // Guest and signed-in customer: redirected to sign-in on GET and POST.
        foreach (['guest' => $this->browser(), 'customer' => $this->browser(null, $customer->id)] as $label => $desk) {
            foreach ([
                ['GET', '/superadmin/settings', []],
                ['POST', $savePath, $validPayload],
                ['POST', $resetPath, []],
            ] as [$method, $path, $payload]) {
                $resp = $this->call($desk, $method, $path, $payload);
                $this->assertSame(302, $resp->status(), "$label $method $path");
                $this->assertStringStartsWith('/superadmin/sign-in', (string) $resp->header('Location'));
            }
        }

        // CSRF enforcement on both POST routes for Super Admin (missing, empty, wrong token).
        foreach ([[$savePath, $validPayload], [$resetPath, []]] as [$path, $payload]) {
            foreach ([false, '', 'bad-csrf-token'] as $badCsrf) {
                $resp = $this->call($saBrowser, 'POST', $path, $payload, csrf: $badCsrf);
                $this->assertSame(403, $resp->status(), "POST $path with bad CSRF must be 403");
            }
        }

        $this->assertSame($auditBefore, (int) $this->core->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
        $this->assertSame($overridesBefore, (int) $this->core->query('SELECT COUNT(*) FROM organization_role_permissions')->fetchColumn());
        $this->assertSame(0, $this->orgDbFactoryCalls);
    }

    // ------------------------------------------------------------------ 2. Guard rules & transaction atomicity

    public function testGuardRulesRefuseAdminUnknownTargetsAndInvalidFlagCombinationsWithoutWriting(): void
    {
        $org = $this->kit->organization('sa2b-guards-' . bin2hex(random_bytes(3)));
        $sa = $this->kit->staff('sa2b-guard-sa@example.test', TestKit::PASSWORD, 'super_admin', 'active', 'Guard Admin');
        $saBrowser = $this->browser($sa->id);

        // Seed one valid override first to verify failed saves never disturb existing data.
        $seedResp = $this->call($saBrowser, 'POST', '/superadmin/settings/permissions/' . $org->id . '/staff', [
            'modules' => $this->staffDefaultFormPayload() + ['sales' => ['view' => '1', 'edit' => '1']],
        ]);
        $this->assertSame(302, $seedResp->status());

        $defaultsSnapshot = $this->core->query('SELECT role, module, can_view, can_edit, can_delete FROM role_permission_defaults ORDER BY role, module')->fetchAll();
        $overridesSnapshot = $this->core->query('SELECT organization_id, role, module, can_view, can_edit, can_delete FROM organization_role_permissions ORDER BY organization_id, role, module')->fetchAll();
        $auditBefore = (int) $this->core->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();

        // Crafted POST to save or reset locked Admin role -> 422.
        $adminSave = $this->call($saBrowser, 'POST', '/superadmin/settings/permissions/' . $org->id . '/admin', [
            'modules' => ['dashboard' => ['view' => '1']],
        ]);
        $this->assertSame(422, $adminSave->status());
        $this->assertStringContainsString('Admin role is locked', $adminSave->body());

        $adminReset = $this->call($saBrowser, 'POST', '/superadmin/settings/permissions/' . $org->id . '/admin/reset');
        $this->assertSame(422, $adminReset->status());
        $this->assertStringContainsString('Admin role is locked', $adminReset->body());

        // Unknown organization UUID and malformed org ID -> 404.
        $unknownUuid = '00000000-0000-4000-8000-000000000000';
        $this->assertSame(404, $this->call($saBrowser, 'POST', '/superadmin/settings/permissions/' . $unknownUuid . '/staff', ['modules' => []])->status());
        $this->assertSame(404, $this->call($saBrowser, 'POST', '/superadmin/settings/permissions/' . $unknownUuid . '/staff/reset')->status());
        $this->assertSame(404, $this->call($saBrowser, 'POST', '/superadmin/settings/permissions/not-a-uuid/staff', ['modules' => []])->status());

        // Unknown role -> 422.
        $unknownRole = $this->call($saBrowser, 'POST', '/superadmin/settings/permissions/' . $org->id . '/owner', ['modules' => []]);
        $this->assertSame(422, $unknownRole->status());
        $this->assertStringContainsString('Unknown or non-editable role', $unknownRole->body());

        // Unknown module -> 422.
        $unknownMod = $this->call($saBrowser, 'POST', '/superadmin/settings/permissions/' . $org->id . '/staff', [
            'modules' => ['billing' => ['view' => '1']],
        ]);
        $this->assertSame(422, $unknownMod->status());
        $this->assertStringContainsString('billing', $unknownMod->body());

        // Edit without View AND Delete without Edit in one submission -> 422 naming both modules;
        // valid changes on other modules in the same POST are NOT written (atomic refusal).
        $badHierarchy = $this->call($saBrowser, 'POST', '/superadmin/settings/permissions/' . $org->id . '/staff', [
            'modules' => [
                'dashboard' => ['view' => '1', 'edit' => '1'], // valid change
                'products' => ['edit' => '1'], // edit without view
                'inventory' => ['view' => '1', 'delete' => '1'], // delete without edit
            ],
        ]);
        $this->assertSame(422, $badHierarchy->status());
        $this->assertStringContainsString('Products: Edit permission requires View permission.', $badHierarchy->body());
        $this->assertStringContainsString('Inventory: Delete permission requires Edit permission.', $badHierarchy->body());

        // Nothing was written or modified by any refused request, and defaults were untouched.
        $this->assertSame($auditBefore, (int) $this->core->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
        $this->assertSame(
            $overridesSnapshot,
            $this->core->query('SELECT organization_id, role, module, can_view, can_edit, can_delete FROM organization_role_permissions ORDER BY organization_id, role, module')->fetchAll(),
        );
        $this->assertSame(
            $defaultsSnapshot,
            $this->core->query('SELECT role, module, can_view, can_edit, can_delete FROM role_permission_defaults ORDER BY role, module')->fetchAll(),
        );
        $this->assertSame(0, $this->orgDbFactoryCalls);
    }

    public function testTransactionRollsBackOverridesWhenMidTransactionWriteFails(): void
    {
        $org = $this->kit->organization('sa2b-tx-' . bin2hex(random_bytes(3)));
        $sa = $this->kit->staff('sa2b-tx-sa@example.test', TestKit::PASSWORD, 'super_admin', 'active', 'Tx Admin');
        $saBrowser = $this->browser($sa->id);

        // Force a SQL failure on the audit_log INSERT inside the same transaction after upsertOverride runs.
        $this->core->exec(
            "CREATE FUNCTION pg_temp.sa2b_abort_audit() RETURNS trigger LANGUAGE plpgsql AS $$ "
            . "BEGIN IF NEW.action = 'permissions.updated' THEN RAISE EXCEPTION 'simulated audit failure'; END IF; RETURN NEW; END; $$",
        );
        $this->core->exec(
            'CREATE TRIGGER sa2b_abort_audit_trg BEFORE INSERT ON audit_log FOR EACH ROW EXECUTE FUNCTION pg_temp.sa2b_abort_audit()',
        );

        try {
            $saBrowser['services']->superAdminPermissions()->saveRole($sa, $org->id, 'staff', [
                'dashboard' => ['view' => true],
                'inventory' => ['view' => true, 'edit' => true],
                'products' => ['view' => true, 'edit' => true],
                'procurement' => ['view' => true],
                'sales' => ['view' => true],
            ]);
            $this->fail('Expected simulated audit failure to abort the transaction.');
        } catch (\PDOException $exception) {
            $this->assertStringContainsString('simulated audit failure', $exception->getMessage());
        } finally {
            $this->core->exec('DROP TRIGGER IF EXISTS sa2b_abort_audit_trg ON audit_log');
        }

        // Because saveRole runs in Database::transaction(), the override written before audit_log rolled back.
        $stmt = $this->core->prepare('SELECT COUNT(*) FROM organization_role_permissions WHERE organization_id = :org');
        $stmt->execute(['org' => $org->id]);
        $this->assertSame(0, (int) $stmt->fetchColumn());
        $this->assertSame(0, $this->orgDbFactoryCalls);
    }

    // ------------------------------------------------------------------ 3. Save then read, org isolation, reset & Source

    public function testSaveTakesEffectOnNextRequestLeavesOtherOrgsOnDefaultsAndResetRestoresDefaults(): void
    {
        $orgA = $this->kit->organization('sa2b-alpha-' . bin2hex(random_bytes(3)));
        $orgB = $this->kit->organization('sa2b-beta-' . bin2hex(random_bytes(3)));
        $sa = $this->kit->staff('sa2b-flow-sa@example.test', TestKit::PASSWORD, 'super_admin', 'active', 'Flow Admin');
        $staffA = $this->kit->member($orgA, 'sa2b-staff-a@example.test', 'staff');
        $staffB = $this->kit->member($orgB, 'sa2b-staff-b@example.test', 'staff');
        $managerA = $this->kit->member($orgA, 'sa2b-mgr-a@example.test', 'manager');

        // Baseline: defaults apply in both orgs.
        $before = $this->freshPermissions();
        $this->assertFalse($before->can($staffA, $orgA, 'products', 'edit'));
        $this->assertFalse($before->can($staffB, $orgB, 'products', 'edit'));
        $this->assertTrue($before->can($staffA, $orgA, 'inventory', 'edit'));

        $saBrowser = $this->browser($sa->id);

        // Save override for orgA Staff: grant products edit and pos view+edit, keep other 5 modules at defaults.
        $payload = $this->staffDefaultFormPayload();
        $payload['products'] = ['view' => '1', 'edit' => '1'];
        $payload['pos'] = ['view' => '1', 'edit' => '1'];

        $saveResp = $this->call($saBrowser, 'POST', '/superadmin/settings/permissions/' . $orgA->id . '/staff', [
            'modules' => $payload,
        ]);
        $this->assertSame(302, $saveResp->status());
        $this->assertSame('/superadmin/settings?scope=' . rawurlencode($orgA->id), $saveResp->header('Location'));

        // Next request: fresh PermissionService reflects the override for orgA Staff only.
        $afterSave = $this->freshPermissions();
        $this->assertTrue($afterSave->can($staffA, $orgA, 'products', 'view'));
        $this->assertTrue($afterSave->can($staffA, $orgA, 'products', 'edit'));
        $this->assertFalse($afterSave->can($staffA, $orgA, 'products', 'delete'));
        $this->assertTrue($afterSave->can($staffA, $orgA, 'pos', 'edit'));

        // orgB Staff and orgA Manager remain strictly on group defaults.
        $this->assertFalse($afterSave->can($staffB, $orgB, 'products', 'edit'));
        $this->assertFalse($afterSave->can($staffB, $orgB, 'pos', 'view'));
        $this->assertFalse($afterSave->can($managerA, $orgA, 'products', 'delete'));

        // Check Source badges via service and rendered HTML: 2 overrides on Staff (products, pos), 5 defaults.
        $matrixA = $saBrowser['services']->superAdminPermissions()->viewMatrix($sa, $orgA->id);
        $staffCard = null;
        foreach ($matrixA['roles'] as $r) {
            if ($r['role'] === 'staff') {
                $staffCard = $r;
                break;
            }
        }
        $this->assertNotNull($staffCard);
        $this->assertSame(2, $staffCard['override_count']);
        $sourcesByModule = [];
        foreach ($staffCard['modules'] as $m) {
            $sourcesByModule[$m['module']] = $m['source_label'];
        }
        $this->assertSame([
            'dashboard' => 'Default',
            'inventory' => 'Default',
            'products' => 'Override',
            'procurement' => 'Default',
            'sales' => 'Default',
            'reports_admin' => 'Default',
            'pos' => 'Override',
        ], $sourcesByModule);

        $pageAfterSave = $this->call($saBrowser, 'GET', '/superadmin/settings', query: ['scope' => $orgA->id]);
        $this->assertSame(200, $pageAfterSave->status());
        $this->assertStringContainsString('Permissions updated.', $pageAfterSave->body());
        $this->assertStringContainsString('2 modules overridden', $pageAfterSave->body());
        $this->assertStringContainsString('>Override</span>', $pageAfterSave->body());
        $this->assertStringContainsString('>Default</span>', $pageAfterSave->body());

        // Reset orgA Staff to defaults.
        $resetResp = $this->call($saBrowser, 'POST', '/superadmin/settings/permissions/' . $orgA->id . '/staff/reset');
        $this->assertSame(302, $resetResp->status());
        $this->assertSame('/superadmin/settings?scope=' . rawurlencode($orgA->id), $resetResp->header('Location'));

        $stmt = $this->core->prepare('SELECT COUNT(*) FROM organization_role_permissions WHERE organization_id = :org AND role = :role');
        $stmt->execute(['org' => $orgA->id, 'role' => 'staff']);
        $this->assertSame(0, (int) $stmt->fetchColumn());

        // Fresh PermissionService returns defaults again.
        $afterReset = $this->freshPermissions();
        $this->assertFalse($afterReset->can($staffA, $orgA, 'products', 'edit'));
        $this->assertFalse($afterReset->can($staffA, $orgA, 'pos', 'view'));

        $pageAfterReset = $this->call($saBrowser, 'GET', '/superadmin/settings', query: ['scope' => $orgA->id]);
        $this->assertSame(200, $pageAfterReset->status());
        $this->assertStringContainsString('Permissions reset to defaults.', $pageAfterReset->body());
        $this->assertStringNotContainsString('>Override</span>', $pageAfterReset->body());
        $this->assertSame(0, $this->orgDbFactoryCalls);
    }

    // ------------------------------------------------------------------ 4. Audit entries

    public function testSaveAndResetEachWriteOneAuditEntryWithOldAndNewFlagsAndNoSecrets(): void
    {
        $org = $this->kit->organization('sa2b-audit-' . bin2hex(random_bytes(3)));
        $sa = $this->kit->staff('sa2b-audit-sa@example.test', TestKit::PASSWORD, 'super_admin', 'active', 'Audit Admin');
        $saBrowser = $this->browser($sa->id);

        $updatedBefore = $this->countAudit('permissions.updated');
        $resetBefore = $this->countAudit('permissions.reset');

        $payload = [
            'dashboard' => ['view' => '1'],
            'inventory' => ['view' => '1', 'edit' => '1'],
            'products' => ['view' => '1', 'edit' => '1', 'delete' => '1'], // override delete=true for manager
            'procurement' => ['view' => '1', 'edit' => '1'],
            'sales' => ['view' => '1', 'edit' => '1'],
            'reports_admin' => ['view' => '1'],
            'pos' => ['view' => '1', 'edit' => '1'],
        ];

        $this->assertSame(
            302,
            $this->call($saBrowser, 'POST', '/superadmin/settings/permissions/' . $org->id . '/manager', ['modules' => $payload])->status(),
        );
        $this->assertSame($updatedBefore + 1, $this->countAudit('permissions.updated'));

        $this->assertSame(
            302,
            $this->call($saBrowser, 'POST', '/superadmin/settings/permissions/' . $org->id . '/manager/reset')->status(),
        );
        $this->assertSame($resetBefore + 1, $this->countAudit('permissions.reset'));

        $stmt = $this->core->prepare(
            "SELECT action, actor_user_id, organization_id, entity, entity_id, detail::text AS detail "
            . "FROM audit_log WHERE organization_id = :org AND action IN ('permissions.updated', 'permissions.reset') "
            . 'ORDER BY occurred_at ASC, id ASC',
        );
        $stmt->execute(['org' => $org->id]);
        $rows = $stmt->fetchAll();
        $this->assertCount(2, $rows);

        $byAction = [];
        foreach ($rows as $row) {
            $byAction[(string) $row['action']] = $row;
        }
        $this->assertArrayHasKey('permissions.updated', $byAction);
        $this->assertArrayHasKey('permissions.reset', $byAction);

        $updated = $byAction['permissions.updated'];
        $this->assertSame('permissions.updated', $updated['action']);
        $this->assertSame($sa->id, $updated['actor_user_id']);
        $this->assertSame($org->id, $updated['organization_id']);
        $this->assertSame('organization_role_permissions', $updated['entity']);
        $this->assertSame($org->id . ':manager', $updated['entity_id']);
        $updatedDetail = json_decode((string) $updated['detail'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('manager', $updatedDetail['role']);
        $this->assertSame($org->id, $updatedDetail['organization_id']);
        $this->assertFalse($updatedDetail['old']['products']['delete']);
        $this->assertTrue($updatedDetail['new']['products']['delete']);
        $expectedModules = Modules::ORGANIZATION;
        sort($expectedModules);
        $oldKeys = array_keys($updatedDetail['old']);
        $newKeys = array_keys($updatedDetail['new']);
        sort($oldKeys);
        sort($newKeys);
        $this->assertSame($expectedModules, $oldKeys);
        $this->assertSame($expectedModules, $newKeys);

        $reset = $byAction['permissions.reset'];
        $this->assertSame('permissions.reset', $reset['action']);
        $this->assertSame($sa->id, $reset['actor_user_id']);
        $this->assertSame($org->id, $reset['organization_id']);
        $this->assertSame('organization_role_permissions', $reset['entity']);
        $this->assertSame($org->id . ':manager', $reset['entity_id']);
        $resetDetail = json_decode((string) $reset['detail'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('manager', $resetDetail['role']);
        $this->assertTrue($resetDetail['old']['products']['delete']);
        $this->assertFalse($resetDetail['new']['products']['delete']);

        foreach ([(string) $updated['detail'], (string) $reset['detail']] as $rawJson) {
            $this->assertStringNotContainsString('password', strtolower($rawJson));
            $this->assertStringNotContainsString('connection', strtolower($rawJson));
            $this->assertStringNotContainsString('secret', strtolower($rawJson));
            $this->assertStringNotContainsString('postgresql://', strtolower($rawJson));
        }
        $this->assertSame(0, $this->orgDbFactoryCalls);
    }

    // ------------------------------------------------------------------ 5. Output safety, no org DB & core app grants

    public function testOutputEscapesMarkupHidesSecretsNeverOpensOrgDbAndVerifiesCoreAppGrants(): void
    {
        $slug = 'sa2b-xss-' . bin2hex(random_bytes(3));
        $xssName = 'Org <script>alert("xss")</script> & Co';
        $org = $this->kit->organizations->create($slug, $xssName, 'XSS', 'not-a-real-secret', 'public', [], []);
        $sa = $this->kit->staff('sa2b-xss-sa@example.test', TestKit::PASSWORD, 'super_admin', 'active', 'Safe <Admin>');
        $saBrowser = $this->browser($sa->id);

        foreach ([[], ['scope' => $org->id]] as $query) {
            $resp = $this->call($saBrowser, 'GET', '/superadmin/settings', query: $query);
            $this->assertSame(200, $resp->status());
            $body = $resp->body();
            $this->assertStringNotContainsString('<script>alert(', $body);
            $this->assertStringContainsString('Org &lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt; &amp; Co', $body);
            $this->assertStringNotContainsString('not-a-real-secret', $body);
            $this->assertStringNotContainsString('postgresql://', $body);
            $this->assertStringNotContainsString('$argon2', $body);
            $this->assertStringNotContainsString('$2y$', $body);
        }

        // Verify Services never instantiated tenants or database connections.
        $instances = (new \ReflectionProperty(Services::class, 'instances'))->getValue($saBrowser['services']);
        $this->assertArrayNotHasKey('tenants', $instances);
        $this->assertArrayNotHasKey('database', $instances);
        $this->assertSame(0, $this->orgDbFactoryCalls);

        // Verify gfh_core_app holds INSERT, UPDATE, DELETE on organization_role_permissions
        // and NO write privileges on role_permission_defaults in the test database.
        $roleExists = (bool) $this->core->query("SELECT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gfh_core_app')")->fetchColumn();
        $this->assertTrue($roleExists, 'gfh_core_app role must exist in the test cluster');

        foreach (['SELECT', 'INSERT', 'UPDATE', 'DELETE'] as $priv) {
            $stmt = $this->core->prepare("SELECT has_table_privilege('gfh_core_app', 'public.organization_role_permissions', :priv)");
            $stmt->execute(['priv' => $priv]);
            $this->assertTrue((bool) $stmt->fetchColumn(), "gfh_core_app must hold $priv on organization_role_permissions");
        }

        foreach (['INSERT', 'UPDATE', 'DELETE'] as $priv) {
            $stmt = $this->core->prepare("SELECT has_table_privilege('gfh_core_app', 'public.role_permission_defaults', :priv)");
            $stmt->execute(['priv' => $priv]);
            $this->assertFalse((bool) $stmt->fetchColumn(), "gfh_core_app must NOT hold $priv on role_permission_defaults");
        }
    }
}
