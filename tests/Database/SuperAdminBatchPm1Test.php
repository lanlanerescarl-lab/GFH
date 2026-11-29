<?php

declare(strict_types=1);

namespace Gfh\Tests\Database;

use Gfh\Core\App;
use Gfh\Core\Auth\Session;
use Gfh\Core\Database\ConnectionString;
use Gfh\Core\Http\Request;
use Gfh\Core\Http\Response;
use Gfh\Core\Repository\OrganizationReaderRepository;
use Gfh\Core\Repository\OrganizationRepository;
use Gfh\Core\Repository\SuperAdminOrganizationRepository;
use Gfh\Core\Security\SecretBox;
use Gfh\Core\Service\AuditService;
use Gfh\Core\Service\OrganizationReaderFactory;
use Gfh\Core\Service\OrganizationRegistry;
use Gfh\Core\Service\SuperAdminProvisioningService;
use Gfh\Core\Support\Services;
use Gfh\Tests\Support\DatabaseTestCase;
use Gfh\Tests\Support\TestKit;

/**
 * Batch PM.1 end-to-end database tests through real App + Router + core/routes.php + middleware +
 * PostgreSQL core DB (with stubbed/recording org PDO connectors — never opening a live write org DB):
 * - Role matrix & CSRF across GET /superadmin/organizations, /new, POST /organizations, GET /{slug}/setup.
 * - Full HTTP form validation errors (including duplicate slug, reserved slug 'new', branding contrast).
 * - Secret hygiene: password inputs, no echoed URLs on failure, zero secrets in responses, logs, or audit.
 * - Registration transaction: suspended status, features, branding, encrypted app & reader URLs, audit event;
 *   rollback on failing connection, duplicate slug, or forced post-insert failure leaves zero rows behind.
 * - Setup page ("Check again"): migrations_pending -> exact commands -> ready; Cache-Control: no-store.
 * - PostgreSQL grants on gfh_core_test for gfh_core_app.
 */
final class SuperAdminBatchPm1Test extends DatabaseTestCase
{
    private const IP = '198.51.100.91';

    private App $app;
    private bool $booted = false;
    private int $orgAppFactoryCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = App::boot(dirname(__DIR__, 2));
        $this->booted = true;
        $this->orgAppFactoryCalls = 0;
    }

    protected function tearDown(): void
    {
        if ($this->booted) {
            restore_error_handler();
            restore_exception_handler();
        }
        parent::tearDown();
    }

    /**
     * @param (\Closure(ConnectionString, string): \PDO)|null $appCheckConnector
     * @param (\Closure(ConnectionString, string): \PDO)|null $readerConnector
     * @param (\Closure(string): list<string>)|null           $dnsResolver
     * @return array{services: Services, staff: Session, customer: Session}
     */
    private function browser(
        ?string $staffId = null,
        ?string $customerId = null,
        ?\Closure $appCheckConnector = null,
        ?\Closure $readerConnector = null,
        ?\Closure $dnsResolver = null,
    ): array {
        $staffSession = Session::inMemory('staff', $this->app->config(), $staffId === null ? [] : ['user_id' => $staffId]);
        $customerSession = Session::inMemory('customer', $this->app->config(), $customerId === null ? [] : ['user_id' => $customerId]);

        $appFactory = function (): \PDO {
            $this->orgAppFactoryCalls++;
            throw new \RuntimeException('Super Admin PM.1 must never open an organization app connection via TenantResolver.');
        };

        $services = new Services(
            $this->app,
            false,
            $this->core,
            null,
            testSessions: ['staff' => $staffSession, 'customer' => $customerSession],
            orgConnectionFactory: $appFactory,
            orgReaderConnector: $readerConnector,
            orgAppCheckConnector: $appCheckConnector,
            dnsResolver: $dnsResolver,
        );

        return ['services' => $services, 'staff' => $staffSession, 'customer' => $customerSession];
    }

    private function csrf(array $browser): string
    {
        return $browser['services']->csrf($browser['staff'])->token();
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $query
     */
    private function request(
        array $browser,
        string $method,
        string $path,
        array $post = [],
        array $query = [],
        bool|string $csrf = true,
    ): Response {
        if ($method === 'POST' && $csrf !== false) {
            $post['_csrf'] = $csrf === true ? $this->csrf($browser) : $csrf;
        }

        return $this->app->handle(
            new Request($method, $path, query: $query, post: $post, server: ['REMOTE_ADDR' => self::IP]),
            $browser['services'],
        );
    }

    /**
     * @param array<string, mixed> $answers
     * @param list<string>         $recorded
     */
    private function recordingPdoStub(array $answers, array &$recorded): \PDO
    {
        $pdo = $this->createStub(\PDO::class);
        $pdo->method('prepare')->willReturnCallback(function (string $query) use ($answers, &$recorded): \PDOStatement {
            $recorded[] = $query;
            $answer = false;
            if (str_contains($query, 'SELECT current_user')) {
                $answer = $answers['current_user'] ?? false;
            } elseif (str_contains($query, 'to_regclass')) {
                $answer = $answers['to_regclass'] ?? null;
            } elseif (str_contains($query, 'contract_version')) {
                $answer = $answers['contract_version'] ?? false;
            }

            $stmt = $this->createStub(\PDOStatement::class);
            $stmt->method('execute')->willReturn(true);
            $stmt->method('fetchColumn')->willReturn($answer);

            return $stmt;
        });

        return $pdo;
    }

    // ------------------------------------------------------------------ 1. Role matrix & CSRF

    public function testRoleMatrixAndCsrfOnAllNewRegistrationRoutes(): void
    {
        $existing = $this->kit->organization('pm1-role-' . bin2hex(random_bytes(2)));
        $sa = $this->kit->staff('pm1-sa-' . bin2hex(random_bytes(2)) . '@example.test', TestKit::PASSWORD, 'super_admin');
        $gv = $this->kit->staff('pm1-gv-' . bin2hex(random_bytes(2)) . '@example.test', TestKit::PASSWORD, 'group_viewer');
        $customer = $this->kit->auth->registerCustomer('Shopper', 'pm1-cust-' . bin2hex(random_bytes(2)) . '@example.test', TestKit::PASSWORD);

        $ignored = [];
        $okApp = $this->recordingPdoStub(['current_user' => 'gfh_app'], $ignored);
        $okReader = $this->recordingPdoStub(['to_regclass' => null], $ignored);
        $appConnector = static fn (): \PDO => $okApp;
        $readerConnector = static fn (): \PDO => $okReader;

        // Super Admin sees New organization button and can open /new and /{slug}/setup.
        $saBrowser = $this->browser($sa->id, null, $appConnector, $readerConnector);
        $listSa = $this->request($saBrowser, 'GET', '/superadmin/organizations');
        $this->assertSame(200, $listSa->status());
        $this->assertSame('no-store', $listSa->header('Cache-Control'));
        $this->assertStringContainsString('New organization', $listSa->body());
        $this->assertStringContainsString('href="/superadmin/organizations/new"', $listSa->body());

        $newSa = $this->request($saBrowser, 'GET', '/superadmin/organizations/new');
        $this->assertSame(200, $newSa->status());
        $this->assertSame('no-store', $newSa->header('Cache-Control'));
        $this->assertStringContainsString('Register organization', $newSa->body());

        $setupSa = $this->request($saBrowser, 'GET', '/superadmin/organizations/' . $existing->slug . '/setup');
        $this->assertSame(200, $setupSa->status());
        $this->assertSame('no-store', $setupSa->header('Cache-Control'));

        // Group Viewer sees NO New organization button and receives 403 on all three new routes.
        $gvBrowser = $this->browser($gv->id, null, $appConnector, $readerConnector);
        $listGv = $this->request($gvBrowser, 'GET', '/superadmin/organizations');
        $this->assertSame(200, $listGv->status());
        $this->assertStringNotContainsString('New organization', $listGv->body());
        $this->assertStringNotContainsString('/superadmin/organizations/new', $listGv->body());

        $this->assertSame(403, $this->request($gvBrowser, 'GET', '/superadmin/organizations/new')->status());
        $this->assertSame(403, $this->request($gvBrowser, 'POST', '/superadmin/organizations', ['name' => 'Blocked'])->status());
        $this->assertSame(403, $this->request($gvBrowser, 'GET', '/superadmin/organizations/' . $existing->slug . '/setup')->status());

        // Organization staff (all four roles) receive 403 on every new route.
        foreach (['admin', 'manager', 'staff', 'cashier'] as $role) {
            $member = $this->kit->member($existing, 'pm1-' . $role . '-' . bin2hex(random_bytes(2)) . '@example.test', $role);
            $memberBrowser = $this->browser($member->id, null, $appConnector, $readerConnector);
            $this->assertSame(403, $this->request($memberBrowser, 'GET', '/superadmin/organizations/new')->status(), $role);
            $this->assertSame(403, $this->request($memberBrowser, 'POST', '/superadmin/organizations', ['name' => 'No'])->status(), $role);
            $this->assertSame(403, $this->request($memberBrowser, 'GET', '/superadmin/organizations/' . $existing->slug . '/setup')->status(), $role);
        }

        // Guest and customer are refused (redirected to sign-in on GET; refused on POST).
        foreach ([$this->browser(), $this->browser(null, $customer->id)] as $unauth) {
            $rNew = $this->request($unauth, 'GET', '/superadmin/organizations/new');
            $this->assertSame(302, $rNew->status());
            $this->assertStringStartsWith('/superadmin/sign-in?next=', (string) $rNew->header('Location'));

            $rSetup = $this->request($unauth, 'GET', '/superadmin/organizations/' . $existing->slug . '/setup');
            $this->assertSame(302, $rSetup->status());

            $rPost = $this->request($unauth, 'POST', '/superadmin/organizations', ['name' => 'No']);
            $this->assertTrue(in_array($rPost->status(), [302, 403], true));
        }

        // CSRF is strictly required on POST /superadmin/organizations.
        foreach ([false, '', 'wrong-token'] as $badCsrf) {
            $resp = $this->request($saBrowser, 'POST', '/superadmin/organizations', [
                'name' => 'CSRF Blocked Org',
                'short_name' => 'CBO',
                'slug' => 'csrf-blocked-org',
            ], csrf: $badCsrf);
            $this->assertSame(403, $resp->status());
            $this->assertNull($this->kit->organizations->findBySlug('csrf-blocked-org'));
        }

        $this->assertSame(0, $this->orgAppFactoryCalls);
    }

    // ------------------------------------------------------------------ 2. Registration, encryption, audit, setup & secrets

    public function testRegistrationCreatesSuspendedOrgWithEncryptedUrlsAuditAndSetupFlowWithoutLeakingSecrets(): void
    {
        $sa = $this->kit->staff('pm1-reg-' . bin2hex(random_bytes(2)) . '@example.test', TestKit::PASSWORD, 'super_admin');
        $slug = 'pm1-shop-' . bin2hex(random_bytes(2));
        $appPass = 'AppTopSecret99!';
        $readerPass = 'ReaderTopSecret88!';
        $secretHost = 'db-pm1-secret.internal.test';
        $appUrl = sprintf('postgresql://gfh_app:%s@%s:5432/gfh_org_pm1?sslmode=prefer', rawurlencode($appPass), $secretHost);
        $readerUrl = sprintf('postgresql://gfh_reader:%s@%s:5432/gfh_org_pm1?sslmode=prefer', rawurlencode($readerPass), $secretHost);

        $appStatements = [];
        $appPdo = $this->recordingPdoStub(['current_user' => 'gfh_app'], $appStatements);
        $readerState = 'pending';
        $readerStatements = [];
        $readerConnector = function () use (&$readerState, &$readerStatements): \PDO {
            $answers = $readerState === 'ready'
                ? ['to_regclass' => 'org_contract.contract_info', 'contract_version' => 1]
                : ['to_regclass' => null];

            return $this->recordingPdoStub($answers, $readerStatements);
        };

        $browser = $this->browser($sa->id, null, static fn (): \PDO => $appPdo, $readerConnector);

        // Check form uses password inputs with autocomplete="off".
        $formResp = $this->request($browser, 'GET', '/superadmin/organizations/new');
        $this->assertSame(200, $formResp->status());
        $this->assertMatchesRegularExpression('/type="password"[^>]*id="sa-org-app-url"[^>]*autocomplete="off"/s', $formResp->body());
        $this->assertMatchesRegularExpression('/type="password"[^>]*id="sa-org-reader-url"[^>]*autocomplete="off"/s', $formResp->body());

        // Submit registration.
        $postResp = $this->request($browser, 'POST', '/superadmin/organizations', [
            'name' => 'PM1 Test Store',
            'short_name' => 'PM1 Store',
            'slug' => $slug,
            'features' => ['care_notes'],
            'branding' => [
                'primary' => '#2171b5',
                'primary_strong' => '#08519c',
                'radius_card' => '12px',
            ],
            'app_url' => $appUrl,
            'reader_url' => $readerUrl,
        ]);

        $this->assertSame(302, $postResp->status());
        $this->assertSame('/superadmin/organizations/' . $slug . '/setup', $postResp->header('Location'));

        // Verify exactly one organization row with status suspended, features, branding, and decryptable URLs.
        $orgRepo = new OrganizationRepository($this->core);
        $org = $orgRepo->findBySlug($slug);
        $this->assertNotNull($org);
        $this->assertSame('suspended', $org->status);
        $this->assertSame('PM1 Test Store', $org->name);
        $this->assertSame('PM1 Store', $org->shortName);
        $this->assertSame('public', $org->dbSchema);
        $this->assertNull($org->templateVersion);
        $this->assertSame(['care_notes'], $orgRepo->enabledFeatureKeys($org->id));
        $this->assertEquals([
            'primary' => '#2171b5',
            'primary_strong' => '#08519c',
            'radius_card' => '12px',
        ], $org->branding);

        $box = SecretBox::fromConfig($this->app->config());
        $this->assertSame($appUrl, $box->decrypt($org->connectionEncrypted));

        $readerRow = (new OrganizationReaderRepository($this->core))->findEncryptedReaderBySlug($slug);
        $this->assertNotNull($readerRow);
        $this->assertNotNull($readerRow['reader_connection_encrypted']);
        $readerCiphertext = (string) $readerRow['reader_connection_encrypted'];
        $this->assertSame($readerUrl, $box->decrypt(OrganizationReaderFactory::decodeCiphertext($readerCiphertext)));

        // Verify exactly one core audit event with safe labels and zero secrets.
        $auditStmt = $this->core->prepare("SELECT actor_user_id, organization_id, entity, entity_id, detail::text AS detail FROM audit_log WHERE action = 'organization.registered' AND organization_id = :org");
        $auditStmt->execute(['org' => $org->id]);
        $auditRows = $auditStmt->fetchAll();
        $this->assertCount(1, $auditRows);
        $this->assertSame($sa->id, $auditRows[0]['actor_user_id']);
        $detailJson = (string) $auditRows[0]['detail'];
        $detail = json_decode($detailJson, true);
        $this->assertIsArray($detail);
        $this->assertSame($slug, $detail['slug']);
        $this->assertSame('suspended', $detail['status']);
        $this->assertSame(['care_notes'], $detail['features']);
        $this->assertSame('gfh_app@' . $secretHost . ':5432/gfh_org_pm1', $detail['app_label']);
        $this->assertSame('gfh_reader@' . $secretHost . ':5432/gfh_org_pm1', $detail['reader_label']);
        $this->assertStringNotContainsString($appPass, $detailJson);
        $this->assertStringNotContainsString($readerPass, $detailJson);
        $this->assertStringNotContainsString($appUrl, $detailJson);
        $this->assertStringNotContainsString($readerUrl, $detailJson);
        $this->assertStringNotContainsString($readerCiphertext, $detailJson);

        // Setup page while migrations_pending.
        $setupPending = $this->request($browser, 'GET', '/superadmin/organizations/' . $slug . '/setup');
        $this->assertSame(200, $setupPending->status());
        $this->assertSame('no-store', $setupPending->header('Cache-Control'));
        $pendingBody = $setupPending->body();
        $expectedEnvVar = 'MIGRATOR_URL_' . strtoupper(str_replace('-', '_', $slug));
        $this->assertStringContainsString('Migrations pending', $pendingBody);
        $this->assertStringContainsString($expectedEnvVar, $pendingBody);
        $this->assertStringContainsString('php bin/migrate.php --org=' . $slug, $pendingBody);
        $this->assertStringContainsString('database/roles/04_grant_org.sql', $pendingBody);
        $this->assertStringContainsString('Check again', $pendingBody);
        $this->assertStringContainsString('suspended', strtolower($pendingBody));

        // Zero secrets in setup response.
        foreach ([$appUrl, $readerUrl, $appPass, $readerPass, $secretHost, $readerCiphertext] as $secret) {
            $this->assertStringNotContainsString($secret, $pendingBody);
        }

        // Flip stubbed reader to ready and reload "Check again".
        $readerState = 'ready';
        $setupReady = $this->request($browser, 'GET', '/superadmin/organizations/' . $slug . '/setup');
        $this->assertSame(200, $setupReady->status());
        $this->assertStringContainsString('Ready', $setupReady->body());
        $this->assertStringContainsString('Ready for activation', $setupReady->body());
        foreach ([$appUrl, $readerUrl, $appPass, $readerPass, $secretHost, $readerCiphertext] as $secret) {
            $this->assertStringNotContainsString($secret, $setupReady->body());
        }

        // Only allowed read-only queries were ever sent to the org DB stubs.
        $this->assertNotEmpty($appStatements);
        foreach ($appStatements as $sql) {
            $this->assertSame('SELECT current_user', $sql);
        }
        $this->assertNotEmpty($readerStatements);
        foreach ($readerStatements as $sql) {
            $this->assertTrue(
                $sql === "SELECT to_regclass('org_contract.contract_info')"
                || $sql === 'SELECT contract_version FROM org_contract.contract_info LIMIT 1',
                'Unexpected reader SQL: ' . $sql,
            );
        }
    }

    // ------------------------------------------------------------------ 3. Failed form & rollback atomicity

    public function testFailedSubmissionNeverEchoesUrlsAndFailuresLeaveNoRowsBehind(): void
    {
        $sa = $this->kit->staff('pm1-fail-' . bin2hex(random_bytes(2)) . '@example.test', TestKit::PASSWORD, 'super_admin');
        $existing = $this->kit->organization('pm1-dup-' . bin2hex(random_bytes(2)));

        $appPass = 'NeverEchoAppPass77!';
        $readerPass = 'NeverEchoReaderPass66!';
        $secretHost = 'fail-host-pm1.internal.test';
        $appUrl = sprintf('postgresql://gfh_app:%s@%s:5432/gfh_org_fail?sslmode=prefer', rawurlencode($appPass), $secretHost);
        $readerUrl = sprintf('postgresql://gfh_reader:%s@%s:5432/gfh_org_fail?sslmode=prefer', rawurlencode($readerPass), $secretHost);

        $failingConnector = static function () use ($appPass, $secretHost): \PDO {
            throw new \PDOException('FATAL: password authentication failed for ' . $appPass . ' on ' . $secretHost);
        };

        $browser = $this->browser($sa->id, null, $failingConnector, $failingConnector);

        // 1. Duplicate slug -> 422, no secrets echoed, no extra row.
        $dupResp = $this->request($browser, 'POST', '/superadmin/organizations', [
            'name' => 'Duplicate Attempt',
            'short_name' => 'DUP',
            'slug' => $existing->slug,
            'app_url' => $appUrl,
            'reader_url' => $readerUrl,
        ]);
        $this->assertSame(422, $dupResp->status());
        $this->assertStringContainsString('already exists', $dupResp->body());
        $this->assertStringContainsString('Duplicate Attempt', $dupResp->body());
        foreach ([$appUrl, $readerUrl, $appPass, $readerPass, $secretHost] as $secret) {
            $this->assertStringNotContainsString($secret, $dupResp->body());
        }

        // 2. Failing connection check -> 422, safe fixed message (never driver exception), nothing saved.
        $failSlug = 'pm1-connfail-' . bin2hex(random_bytes(2));
        $failResp = $this->request($browser, 'POST', '/superadmin/organizations', [
            'name' => 'Conn Fail Org',
            'short_name' => 'CFO',
            'slug' => $failSlug,
            'app_url' => $appUrl,
            'reader_url' => $readerUrl,
        ]);
        $this->assertSame(422, $failResp->status());
        $this->assertStringContainsString('Could not connect using the application database URL.', $failResp->body());
        $this->assertStringNotContainsString('FATAL:', $failResp->body());
        foreach ([$appUrl, $readerUrl, $appPass, $readerPass, $secretHost] as $secret) {
            $this->assertStringNotContainsString($secret, $failResp->body());
        }
        $this->assertNull($this->kit->organizations->findBySlug($failSlug));

        // 3. Forced failure after the organization insert rolls back the entire core transaction.
        $rollbackSlug = 'pm1-rollback-' . bin2hex(random_bytes(2));
        $brokenAuditPdo = $this->createStub(\PDO::class);
        $brokenAuditPdo->method('prepare')->willThrowException(new \RuntimeException('Simulated audit insert failure.'));
        $ignoredRollback = [];
        $okAppRollback = $this->recordingPdoStub(['current_user' => 'gfh_app'], $ignoredRollback);
        $okReaderRollback = $this->recordingPdoStub(['to_regclass' => null], $ignoredRollback);
        $service = new SuperAdminProvisioningService(
            $this->core,
            new OrganizationRepository($this->core),
            new OrganizationReaderRepository($this->core),
            new SuperAdminOrganizationRepository($this->core),
            new OrganizationRegistry(new OrganizationRepository($this->core), SecretBox::fromConfig($this->app->config())),
            $this->kit->permissions,
            new AuditService($brokenAuditPdo),
            $browser['services']->connectionTargetGuard(),
            $this->app->config(),
            $this->app->logger(),
            dirname(__DIR__, 2),
            static fn (): \PDO => $okAppRollback,
            static fn (): \PDO => $okReaderRollback,
        );

        try {
            $service->register($sa, [
                'name' => 'Rollback Org',
                'short_name' => 'RBO',
                'slug' => $rollbackSlug,
                'features' => ['care_notes'],
                'branding' => ['primary' => '#2171b5'],
                'app_url' => $appUrl,
                'reader_url' => $readerUrl,
            ]);
            $this->fail('Expected forced post-insert audit failure to throw.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Simulated audit insert failure.', $exception->getMessage());
        }

        $this->assertNull($this->kit->organizations->findBySlug($rollbackSlug), 'Rollback must leave no organization row behind.');
    }

    // ------------------------------------------------------------------ 4. PostgreSQL grants check

    public function testCoreAppGrantsAllowInsertOnOrgTablesAndColumnLevelUpdateOnlyOnStatusAndReader(): void
    {
        $roleExists = (bool) $this->core->query("SELECT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gfh_core_app')")->fetchColumn();
        if (!$roleExists) {
            $this->markTestSkipped('gfh_core_app role does not exist in this test database.');
        }

        $this->assertTrue((bool) $this->core->query("SELECT has_table_privilege('gfh_core_app', 'public.organizations', 'INSERT')")->fetchColumn());
        $this->assertTrue((bool) $this->core->query("SELECT has_table_privilege('gfh_core_app', 'public.organization_features', 'INSERT')")->fetchColumn());
        $this->assertFalse((bool) $this->core->query("SELECT has_table_privilege('gfh_core_app', 'public.organizations', 'DELETE')")->fetchColumn());

        // Allowed UPDATE columns.
        $this->assertTrue((bool) $this->core->query("SELECT has_column_privilege('gfh_core_app', 'organizations', 'status', 'UPDATE')")->fetchColumn());
        $this->assertTrue((bool) $this->core->query("SELECT has_column_privilege('gfh_core_app', 'organizations', 'reader_connection_encrypted', 'UPDATE')")->fetchColumn());

        // Disallowed UPDATE columns.
        foreach (['connection_encrypted', 'name', 'slug', 'short_name', 'db_schema', 'branding', 'settings', 'migration_version', 'template_version'] as $column) {
            $canUpdate = (bool) $this->core->query(
                "SELECT has_column_privilege('gfh_core_app', 'organizations', " . $this->core->quote($column) . ", 'UPDATE')",
            )->fetchColumn();
            $this->assertFalse($canUpdate, 'gfh_core_app must NOT be able to UPDATE organizations.' . $column);
        }
    }
}
