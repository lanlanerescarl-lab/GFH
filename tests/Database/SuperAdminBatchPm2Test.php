<?php

declare(strict_types=1);

namespace Gfh\Tests\Database;

use Gfh\Core\App;
use Gfh\Core\Auth\Session;
use Gfh\Core\Database\ConnectionString;
use Gfh\Core\Http\Request;
use Gfh\Core\Http\Response;
use Gfh\Core\Repository\OrganizationReaderRepository;
use Gfh\Core\Security\SecretBox;
use Gfh\Core\Service\OrganizationReaderFactory;
use Gfh\Core\Support\Services;
use Gfh\Tests\Support\DatabaseTestCase;
use Gfh\Tests\Support\TestKit;

/**
 * Batch PM.2 end-to-end database tests through real App + Router + core/routes.php + middleware +
 * PostgreSQL core DB (with stubbed/recording org reader PDO connectors):
 * - Role matrix & CSRF on POST /superadmin/organizations/{slug}/activate and Activate button visibility.
 * - Activation happy path: suspended + reader contract v1 -> active + exactly one organization.activated
 *   audit event (actor, slug, previous_status, no secrets), post-activation setup page + detail link.
 * - Every ineligible state (already active, archived, not_connected, unreachable, contract_mismatch,
 *   migrations_pending) refused with 422 + clear message and zero row or audit changes.
 * - Stale / repeated activation refused cleanly (HTTP 422, not 500) with no second audit event.
 * - Setup labels ("Setup pending", "Ready to activate"), suspended hint, escaping, and zero extra org queries.
 * - Narrow column-level UPDATE grant verification (status only; no widening).
 */
final class SuperAdminBatchPm2Test extends DatabaseTestCase
{
    private const IP = '198.51.100.92';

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
     * @param (\Closure(ConnectionString, string): \PDO)|null $readerConnector
     * @param (\Closure(ConnectionString, string): \PDO)|null $appCheckConnector
     * @return array{services: Services, staff: Session, customer: Session}
     */
    private function browser(
        ?string $staffId = null,
        ?string $customerId = null,
        ?\Closure $readerConnector = null,
        ?\Closure $appCheckConnector = null,
    ): array {
        $staffSession = Session::inMemory('staff', $this->app->config(), $staffId === null ? [] : ['user_id' => $staffId]);
        $customerSession = Session::inMemory('customer', $this->app->config(), $customerId === null ? [] : ['user_id' => $customerId]);

        $appFactory = function (): \PDO {
            $this->orgAppFactoryCalls++;
            throw new \RuntimeException('Super Admin PM.2 must never open an organization app connection via TenantResolver.');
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
     * Seeds an organization with a chosen status and optional encrypted app + reader URLs.
     *
     * @return array{id: string, slug: string, name: string, reader_ciphertext: ?string}
     */
    private function seedOrganization(
        string $slug,
        string $name,
        string $shortName,
        string $status,
        ?string $readerUrl = null,
    ): array {
        $box = SecretBox::fromConfig($this->app->config());
        $appUrl = 'postgresql://gfh_app:AppSecretPm2!@127.0.0.1:5432/gfh_org_' . str_replace('-', '_', $slug) . '?sslmode=prefer';
        $org = $this->kit->organizations->create(
            $slug,
            $name,
            $shortName,
            $box->encrypt($appUrl),
            'public',
            ['primary' => '#2171b5'],
            [],
            $status,
        );

        $ciphertext = null;
        if ($readerUrl !== null) {
            $ciphertext = OrganizationReaderFactory::encodeCiphertext($box->encrypt($readerUrl));
            (new OrganizationReaderRepository($this->core))->setEncryptedReader($org->id, $ciphertext);
        }

        return [
            'id' => $org->id,
            'slug' => $org->slug,
            'name' => $org->name,
            'reader_ciphertext' => $ciphertext,
        ];
    }

    /**
     * Stub org PDO supporting both OrganizationContractReader (fetch/fetchAll) and
     * SuperAdminProvisioningService (fetchColumn for current_user, to_regclass, contract_version).
     *
     * @param array{
     *     current_user?: string,
     *     to_regclass?: ?string,
     *     contract_version?: int|false,
     *     as_of?: string,
     *     org_migration_version?: int,
     * } $answers
     * @param list<string> $recorded
     */
    private function readerPdoStub(array $answers, array &$recorded): \PDO
    {
        $pdo = $this->createStub(\PDO::class);
        $pdo->method('prepare')->willReturnCallback(function (string $query) use ($answers, &$recorded): \PDOStatement {
            $recorded[] = $query;
            $stmt = $this->createStub(\PDOStatement::class);
            $stmt->method('execute')->willReturn(true);

            if (str_contains($query, 'SELECT current_user')) {
                $stmt->method('fetchColumn')->willReturn($answers['current_user'] ?? 'gfh_app');
                $stmt->method('fetch')->willReturn(false);
                $stmt->method('fetchAll')->willReturn([]);

                return $stmt;
            }

            if (str_contains($query, 'to_regclass')) {
                $stmt->method('fetchColumn')->willReturn($answers['to_regclass'] ?? null);
                $stmt->method('fetch')->willReturn(false);
                $stmt->method('fetchAll')->willReturn([]);

                return $stmt;
            }

            if (str_contains($query, 'org_contract.contract_info')) {
                $version = $answers['contract_version'] ?? false;
                $stmt->method('fetchColumn')->willReturn($version);
                if ($version === false) {
                    $stmt->method('fetch')->willReturn(false);
                } else {
                    $stmt->method('fetch')->willReturn([
                        'contract_version' => $version,
                        'as_of' => $answers['as_of'] ?? '2026-11-30T00:00:00Z',
                        'org_migration_version' => $answers['org_migration_version'] ?? 7,
                    ]);
                }
                $stmt->method('fetchAll')->willReturn([]);

                return $stmt;
            }

            $stmt->method('fetch')->willReturn(false);
            $stmt->method('fetchAll')->willReturn([]);
            $stmt->method('fetchColumn')->willReturn(false);

            return $stmt;
        });

        return $pdo;
    }

    /** @return array<string, mixed> */
    private function rawOrgRow(string $slug): array
    {
        $stmt = $this->core->prepare(
            "SELECT id, slug, name, short_name, status, encode(connection_encrypted, 'hex') AS conn_hex, "
            . 'reader_connection_encrypted, db_schema, branding::text AS branding, settings::text AS settings, '
            . 'migration_version, template_version FROM organizations WHERE slug = :slug',
        );
        $stmt->execute(['slug' => $slug]);
        $row = $stmt->fetch();
        $this->assertIsArray($row);

        return $row;
    }

    private function activationAuditCount(string $organizationId): int
    {
        $stmt = $this->core->prepare(
            "SELECT COUNT(*)::int FROM audit_log WHERE action = 'organization.activated' AND organization_id = :org",
        );
        $stmt->execute(['org' => $organizationId]);

        return (int) $stmt->fetchColumn();
    }

    // ------------------------------------------------------------------ 1. Role matrix & CSRF

    public function testRoleMatrixCsrfAndButtonVisibilityForActivation(): void
    {
        $slug = 'pm2-role-' . bin2hex(random_bytes(2));
        $readerUrl = 'postgresql://gfh_reader:RoleSecret1!@127.0.0.1:5432/gfh_org_role?sslmode=prefer';
        $seeded = $this->seedOrganization($slug, 'PM2 Role Org', 'PRO', 'suspended', $readerUrl);

        $sa = $this->kit->staff('pm2-sa-' . bin2hex(random_bytes(2)) . '@example.test', TestKit::PASSWORD, 'super_admin');
        $gv = $this->kit->staff('pm2-gv-' . bin2hex(random_bytes(2)) . '@example.test', TestKit::PASSWORD, 'group_viewer');
        $customer = $this->kit->auth->registerCustomer('Shopper', 'pm2-cust-' . bin2hex(random_bytes(2)) . '@example.test', TestKit::PASSWORD);
        $memberOrg = $this->kit->organization('pm2-mem-' . bin2hex(random_bytes(2)));

        $ignored = [];
        $readyPdo = $this->readerPdoStub([
            'current_user' => 'gfh_app',
            'to_regclass' => 'org_contract.contract_info',
            'contract_version' => 1,
        ], $ignored);
        $connector = static fn (): \PDO => $readyPdo;

        // Super Admin sees the Activate organization button on both setup and detail pages.
        $saBrowser = $this->browser($sa->id, null, $connector, $connector);
        $setupResp = $this->request($saBrowser, 'GET', '/superadmin/organizations/' . $slug . '/setup');
        $this->assertSame(200, $setupResp->status());
        $this->assertStringContainsString('Activate organization', $setupResp->body());
        $this->assertStringContainsString('/superadmin/organizations/' . $slug . '/activate', $setupResp->body());

        $detailResp = $this->request($saBrowser, 'GET', '/superadmin/organizations/' . $slug);
        $this->assertSame(200, $detailResp->status());
        $this->assertStringContainsString('Activate organization', $detailResp->body());
        $this->assertStringContainsString('Ready to activate', $detailResp->body());

        // Group Viewer sees Ready to activate badge on detail, NO Activate button, and gets 403 on POST.
        $gvBrowser = $this->browser($gv->id, null, $connector, $connector);
        $gvDetail = $this->request($gvBrowser, 'GET', '/superadmin/organizations/' . $slug);
        $this->assertSame(200, $gvDetail->status());
        $this->assertStringContainsString('Ready to activate', $gvDetail->body());
        $this->assertStringNotContainsString('Activate organization', $gvDetail->body());
        $this->assertStringNotContainsString('/activate', $gvDetail->body());

        $gvPost = $this->request($gvBrowser, 'POST', '/superadmin/organizations/' . $slug . '/activate');
        $this->assertSame(403, $gvPost->status());
        $this->assertSame('suspended', $this->rawOrgRow($slug)['status']);

        // Organization staff (all four roles) receive 403 on POST /activate.
        foreach (['admin', 'manager', 'staff', 'cashier'] as $role) {
            $member = $this->kit->member($memberOrg, 'pm2-' . $role . '-' . bin2hex(random_bytes(2)) . '@example.test', $role);
            $memberBrowser = $this->browser($member->id, null, $connector, $connector);
            $resp = $this->request($memberBrowser, 'POST', '/superadmin/organizations/' . $slug . '/activate');
            $this->assertSame(403, $resp->status(), $role);
        }

        // Guest and customer are refused on POST /activate.
        foreach ([$this->browser(null, null, $connector), $this->browser(null, $customer->id, $connector)] as $unauth) {
            $resp = $this->request($unauth, 'POST', '/superadmin/organizations/' . $slug . '/activate');
            $this->assertTrue(in_array($resp->status(), [302, 403], true));
        }

        // CSRF is strictly required on POST /activate.
        foreach ([false, '', 'wrong-token'] as $badCsrf) {
            $resp = $this->request($saBrowser, 'POST', '/superadmin/organizations/' . $slug . '/activate', csrf: $badCsrf);
            $this->assertSame(403, $resp->status());
            $this->assertSame('suspended', $this->rawOrgRow($slug)['status']);
        }

        $this->assertSame(0, $this->activationAuditCount($seeded['id']));
        $this->assertSame(0, $this->orgAppFactoryCalls);
    }

    // ------------------------------------------------------------------ 2. Happy path, post-activation setup, & stale repeat

    public function testActivationSucceedsWhenSuspendedAndContractV1ThenRefusesStaleRepeatCleanly(): void
    {
        $slug = 'pm2-act-' . bin2hex(random_bytes(2));
        $readerPass = 'ActivateReaderSecret77!';
        $secretHost = 'db-pm2-secret.internal.test';
        $readerUrl = sprintf('postgresql://gfh_reader:%s@%s:5432/gfh_org_act?sslmode=prefer', rawurlencode($readerPass), $secretHost);
        $seeded = $this->seedOrganization($slug, 'PM2 Ready Store', 'PM2S', 'suspended', $readerUrl);
        $beforeRow = $this->rawOrgRow($slug);

        $sa = $this->kit->staff('pm2-act-sa-' . bin2hex(random_bytes(2)) . '@example.test', TestKit::PASSWORD, 'super_admin');
        $readerSql = [];
        $readyPdo = $this->readerPdoStub([
            'current_user' => 'gfh_app',
            'to_regclass' => 'org_contract.contract_info',
            'contract_version' => 1,
        ], $readerSql);
        $connector = static fn (): \PDO => $readyPdo;
        $browser = $this->browser($sa->id, null, $connector, $connector);

        // Activate from setup page -> 302 redirect back to setup.
        $postResp = $this->request($browser, 'POST', '/superadmin/organizations/' . $slug . '/activate', ['from' => 'setup']);
        $this->assertSame(302, $postResp->status());
        $this->assertSame('/superadmin/organizations/' . $slug . '/setup', $postResp->header('Location'));

        // Row transitioned to active and every other column is untouched.
        $afterRow = $this->rawOrgRow($slug);
        $this->assertSame('active', $afterRow['status']);
        foreach (['slug', 'name', 'short_name', 'conn_hex', 'reader_connection_encrypted', 'db_schema', 'branding', 'settings', 'migration_version', 'template_version'] as $col) {
            $this->assertSame($beforeRow[$col], $afterRow[$col], 'Column changed unexpectedly: ' . $col);
        }

        // Exactly one core audit event organization.activated with actor, slug, previous_status, and zero secrets.
        $auditStmt = $this->core->prepare(
            "SELECT actor_user_id, organization_id, entity, entity_id, detail::text AS detail "
            . "FROM audit_log WHERE action = 'organization.activated' AND organization_id = :org",
        );
        $auditStmt->execute(['org' => $seeded['id']]);
        $auditRows = $auditStmt->fetchAll();
        $this->assertCount(1, $auditRows);
        $this->assertSame($sa->id, $auditRows[0]['actor_user_id']);
        $this->assertSame('organization', $auditRows[0]['entity']);
        $this->assertSame($seeded['id'], $auditRows[0]['entity_id']);
        $detailJson = (string) $auditRows[0]['detail'];
        $detail = json_decode($detailJson, true);
        $this->assertIsArray($detail);
        $this->assertSame($slug, $detail['slug']);
        $this->assertSame('suspended', $detail['previous_status']);
        $this->assertSame('active', $detail['status']);
        foreach ([$readerUrl, $readerPass, $secretHost, (string) $seeded['reader_ciphertext']] as $secret) {
            $this->assertStringNotContainsString($secret, $detailJson);
        }

        // Setup page after activation says what happened, links to detail page, and hides Activate button.
        $setupAfter = $this->request($browser, 'GET', '/superadmin/organizations/' . $slug . '/setup');
        $this->assertSame(200, $setupAfter->status());
        $this->assertSame('no-store', $setupAfter->header('Cache-Control'));
        $this->assertStringContainsString('Organization activated', $setupAfter->body());
        $this->assertStringContainsString('href="/superadmin/organizations/' . $slug . '"', $setupAfter->body());
        $this->assertStringNotContainsString('Activate organization', $setupAfter->body());

        // Second click on a stale form -> refused cleanly with HTTP 422 (NOT 500) and no second audit event.
        $staleResp = $this->request($browser, 'POST', '/superadmin/organizations/' . $slug . '/activate', ['from' => 'setup']);
        $this->assertSame(422, $staleResp->status());
        $this->assertStringContainsString('This organization is already active.', $staleResp->body());
        $this->assertSame(1, $this->activationAuditCount($seeded['id']));

        // Also test activating from the organization detail page.
        $slug2 = 'pm2-det-' . bin2hex(random_bytes(2));
        $seeded2 = $this->seedOrganization($slug2, 'PM2 Detail Store', 'PM2D', 'suspended', $readerUrl);
        $postDetail = $this->request($browser, 'POST', '/superadmin/organizations/' . $slug2 . '/activate', ['from' => 'detail']);
        $this->assertSame(302, $postDetail->status());
        $this->assertSame('/superadmin/organizations/' . $slug2, $postDetail->header('Location'));
        $this->assertSame('active', $this->rawOrgRow($slug2)['status']);
        $this->assertSame(1, $this->activationAuditCount($seeded2['id']));

        $detailAfter = $this->request($browser, 'GET', '/superadmin/organizations/' . $slug2);
        $this->assertSame(200, $detailAfter->status());
        $this->assertStringContainsString('Organization activated.', $detailAfter->body());
        $this->assertStringNotContainsString('Activate organization', $detailAfter->body());
        $this->assertStringNotContainsString('Setup pending', $detailAfter->body());
        $this->assertStringNotContainsString('Ready to activate', $detailAfter->body());
    }

    // ------------------------------------------------------------------ 3. Every ineligible state refused

    public function testActivationRefusesEveryIneligibleStateAndLeavesRowAndAuditUnchanged(): void
    {
        $sa = $this->kit->staff('pm2-ref-' . bin2hex(random_bytes(2)) . '@example.test', TestKit::PASSWORD, 'super_admin');
        $readerUrl = 'postgresql://gfh_reader:RefusePass1!@127.0.0.1:5432/gfh_org_ref?sslmode=prefer';

        $cases = [
            'already_active' => [
                'status' => 'active',
                'reader_url' => $readerUrl,
                'reader_mode' => 'ready',
                'expected' => 'This organization is already active.',
            ],
            'archived' => [
                'status' => 'archived',
                'reader_url' => $readerUrl,
                'reader_mode' => 'ready',
                'expected' => 'Archived organizations cannot be activated.',
            ],
            'not_connected' => [
                'status' => 'suspended',
                'reader_url' => null,
                'reader_mode' => 'ready',
                'expected' => 'no reader connection',
            ],
            'unreachable' => [
                'status' => 'suspended',
                'reader_url' => $readerUrl,
                'reader_mode' => 'unreachable',
                'expected' => 'unreachable or paused',
            ],
            'contract_mismatch' => [
                'status' => 'suspended',
                'reader_url' => $readerUrl,
                'reader_mode' => 'mismatch',
                'expected' => 'unsupported reporting contract version',
            ],
            'migrations_pending' => [
                'status' => 'suspended',
                'reader_url' => $readerUrl,
                'reader_mode' => 'pending',
                'expected' => 'migrations or grants are still pending',
            ],
        ];

        foreach ($cases as $label => $case) {
            $slug = 'pm2-no-' . str_replace('_', '-', $label) . '-' . bin2hex(random_bytes(2));
            $seeded = $this->seedOrganization($slug, 'Refuse ' . $label, 'REF', $case['status'], $case['reader_url']);
            $before = $this->rawOrgRow($slug);

            $ignored = [];
            $readerConnector = function () use ($case, &$ignored): \PDO {
                if ($case['reader_mode'] === 'unreachable') {
                    throw new \PDOException('connection refused');
                }
                if ($case['reader_mode'] === 'mismatch') {
                    return $this->readerPdoStub([
                        'to_regclass' => 'org_contract.contract_info',
                        'contract_version' => 2,
                    ], $ignored);
                }
                if ($case['reader_mode'] === 'pending') {
                    return $this->readerPdoStub(['to_regclass' => null], $ignored);
                }

                return $this->readerPdoStub([
                    'current_user' => 'gfh_app',
                    'to_regclass' => 'org_contract.contract_info',
                    'contract_version' => 1,
                ], $ignored);
            };
            $appConnector = fn (): \PDO => $this->readerPdoStub(['current_user' => 'gfh_app'], $ignored);

            $browser = $this->browser($sa->id, null, $readerConnector, $appConnector);

            // Button must NOT appear on setup or detail page for any ineligible org.
            $setupPage = $this->request($browser, 'GET', '/superadmin/organizations/' . $slug . '/setup');
            $this->assertSame(200, $setupPage->status(), $label);
            $this->assertStringNotContainsString('Activate organization', $setupPage->body(), $label . ' setup button');

            $detailPage = $this->request($browser, 'GET', '/superadmin/organizations/' . $slug);
            $this->assertSame(200, $detailPage->status(), $label);
            $this->assertStringNotContainsString('Activate organization', $detailPage->body(), $label . ' detail button');

            // Crafted POST /activate must be refused with 422 and change nothing.
            $post = $this->request($browser, 'POST', '/superadmin/organizations/' . $slug . '/activate', ['from' => 'setup']);
            $this->assertSame(422, $post->status(), $label);
            $this->assertStringContainsString($case['expected'], $post->body(), $label);
            $this->assertSame($before, $this->rawOrgRow($slug), $label . ' row changed');
            $this->assertSame(0, $this->activationAuditCount($seeded['id']), $label . ' audit written');
        }
    }

    // ------------------------------------------------------------------ 4. Labels, hint, escaping, & no extra org queries

    public function testSetupLabelsHintEscapingAndNoExtraOrgQueries(): void
    {
        $sa = $this->kit->staff('pm2-lbl-' . bin2hex(random_bytes(2)) . '@example.test', TestKit::PASSWORD, 'super_admin');
        $readerUrl = 'postgresql://gfh_reader:LblPass1!@127.0.0.1:5432/gfh_org_lbl?sslmode=prefer';

        $activeSlug = 'pm2-lbl-act-' . bin2hex(random_bytes(2));
        $archivedSlug = 'pm2-lbl-arc-' . bin2hex(random_bytes(2));
        $pendingSlug = 'pm2-lbl-pnd-' . bin2hex(random_bytes(2));
        $readySlug = 'pm2-lbl-rdy-' . bin2hex(random_bytes(2));

        $this->seedOrganization($activeSlug, 'Active Org', 'ACT', 'active', $readerUrl);
        $this->seedOrganization($archivedSlug, 'Archived Org', 'ARC', 'archived', $readerUrl);
        $this->seedOrganization($pendingSlug, 'Pending <script>alert("pm2")</script> Org', 'PND', 'suspended', null);
        $this->seedOrganization($readySlug, 'Ready Suspended Org', 'RDY', 'suspended', $readerUrl);

        $contactsBySlug = [];
        $ignored = [];
        $readerConnector = function (ConnectionString $conn, string $slug) use (&$contactsBySlug, &$ignored): \PDO {
            $contactsBySlug[$slug] = ($contactsBySlug[$slug] ?? 0) + 1;

            return $this->readerPdoStub([
                'to_regclass' => 'org_contract.contract_info',
                'contract_version' => 1,
            ], $ignored);
        };

        // List page: Setup pending + Ready to activate + hint + escaping + at most 1 contact per org.
        $listBrowser = $this->browser($sa->id, null, $readerConnector);
        $listResp = $this->request($listBrowser, 'GET', '/superadmin/organizations');
        $this->assertSame(200, $listResp->status());
        $listBody = $listResp->body();
        $this->assertStringContainsString('Setup pending', $listBody);
        $this->assertStringContainsString('Ready to activate', $listBody);
        $this->assertStringContainsString('may have been suspended on purpose', $listBody);
        $this->assertStringNotContainsString('<script>alert("pm2")</script>', $listBody);
        $this->assertStringContainsString('&lt;script&gt;alert(&quot;pm2&quot;)&lt;/script&gt;', $listBody);

        // No extra organization queries: each connected org is contacted once on the list page.
        $this->assertSame(1, $contactsBySlug[$activeSlug] ?? 0);
        $this->assertSame(1, $contactsBySlug[$archivedSlug] ?? 0);
        $this->assertSame(1, $contactsBySlug[$readySlug] ?? 0);
        $this->assertSame(0, $contactsBySlug[$pendingSlug] ?? 0);

        // Detail pages for each of the four states.
        foreach ([
            [$activeSlug, false, false, false],
            [$archivedSlug, false, false, false],
            [$pendingSlug, true, false, true],
            [$readySlug, false, true, true],
        ] as [$slug, $expectPending, $expectReady, $expectHint]) {
            $detailBrowser = $this->browser($sa->id, null, $readerConnector);
            $resp = $this->request($detailBrowser, 'GET', '/superadmin/organizations/' . $slug);
            $this->assertSame(200, $resp->status(), $slug);
            $body = $resp->body();

            if ($expectPending) {
                $this->assertStringContainsString('Setup pending', $body, $slug);
            } else {
                $this->assertStringNotContainsString('Setup pending', $body, $slug);
            }

            if ($expectReady) {
                $this->assertStringContainsString('Ready to activate', $body, $slug);
            } else {
                $this->assertStringNotContainsString('Ready to activate', $body, $slug);
            }

            if ($expectHint) {
                $this->assertStringContainsString('may have been suspended on purpose', $body, $slug);
            } else {
                $this->assertStringNotContainsString('may have been suspended on purpose', $body, $slug);
            }

            $this->assertStringNotContainsString('<script>alert("pm2")</script>', $body, $slug);
        }
    }

    // ------------------------------------------------------------------ 5. Column-level grant check (no widening)

    public function testCoreAppColumnLevelGrantCoversStatusOnlyWithoutWidening(): void
    {
        $roleExists = (bool) $this->core->query("SELECT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gfh_core_app')")->fetchColumn();
        if (!$roleExists) {
            $this->markTestSkipped('gfh_core_app role does not exist in this test database.');
        }

        $this->assertTrue((bool) $this->core->query("SELECT has_column_privilege('gfh_core_app', 'organizations', 'status', 'UPDATE')")->fetchColumn());
        foreach (['name', 'short_name', 'slug', 'connection_encrypted', 'db_schema', 'branding', 'settings', 'migration_version', 'template_version'] as $column) {
            $canUpdate = (bool) $this->core->query(
                "SELECT has_column_privilege('gfh_core_app', 'organizations', " . $this->core->quote($column) . ", 'UPDATE')",
            )->fetchColumn();
            $this->assertFalse($canUpdate, 'gfh_core_app must NOT have UPDATE on organizations.' . $column);
        }
    }
}
