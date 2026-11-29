<?php

declare(strict_types=1);

namespace Gfh\Tests\Database;

use Gfh\Core\App;
use Gfh\Core\Auth\Session;
use Gfh\Core\Database\ConnectionString;
use Gfh\Core\Http\Request;
use Gfh\Core\Http\Response;
use Gfh\Core\Security\SecretBox;
use Gfh\Core\Service\OrganizationReaderFactory;
use Gfh\Core\Support\Services;
use Gfh\Tests\Support\DatabaseTestCase;
use Gfh\Tests\Support\TestKit;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Batch SA.3a-2 end-to-end tests through real App + Router + core/routes.php + middleware +
 * PostgreSQL core database + OrganizationReaderFactory + OrganizationContractReader:
 * - Multi-organization isolation (one broken org never breaks the list or other orgs).
 * - Every reader state notice (not_connected, unreachable, contract_mismatch) while registry facts stay.
 * - Connected detail cards (Contract health, KPIs, Order progress, Extension measures, Active alerts
 *   grouped by severity) with both populated data and each empty state.
 * - Output escaping for alert messages, measure labels/units, and stage labels.
 * - Zero secrets (connection strings, hosts, passwords, ciphertexts) in any response or log.
 * - Role matrix (Super Admin and Group Viewer see read-only pages; org roles 403; guest/customer 302).
 * - Single contact per organization per request and zero write SQL sent to any organization database.
 */
final class SuperAdminBatch3a2Test extends DatabaseTestCase
{
    private const IP = '198.51.100.88';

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
     * @return array{services: Services, staff: Session, customer: Session}
     */
    private function browser(?string $staffId = null, ?string $customerId = null, ?\Closure $readerConnector = null): array
    {
        $staffSession = Session::inMemory('staff', $this->app->config(), $staffId === null ? [] : ['user_id' => $staffId]);
        $customerSession = Session::inMemory('customer', $this->app->config(), $customerId === null ? [] : ['user_id' => $customerId]);

        $appFactory = function (): \PDO {
            $this->orgAppFactoryCalls++;
            throw new \RuntimeException('Super Admin SA.3a-2 must never open an organization app connection.');
        };

        $services = new Services(
            $this->app,
            false,
            $this->core,
            null,
            testSessions: ['staff' => $staffSession, 'customer' => $customerSession],
            orgConnectionFactory: $appFactory,
            orgReaderConnector: $readerConnector,
        );

        return ['services' => $services, 'staff' => $staffSession, 'customer' => $customerSession];
    }

    /** @param array<string, mixed> $query */
    private function get(array $browser, string $path, array $query = []): Response
    {
        return $this->app->handle(
            new Request('GET', $path, query: $query, server: ['REMOTE_ADDR' => self::IP]),
            $browser['services'],
        );
    }

    /**
     * Seeds an organization and optionally stores an encrypted reader URL in reader_connection_encrypted.
     *
     * @param list<string>         $features
     * @param array<string, mixed> $branding
     * @return array{id: string, slug: string, ciphertext: ?string}
     */
    private function seedOrganization(
        string $slug,
        string $name,
        string $shortName,
        ?string $readerUrl = null,
        array $features = ['batches'],
        array $branding = ['primary' => '#2171b5'],
    ): array {
        $org = $this->kit->organizations->create(
            $slug,
            $name,
            $shortName,
            'postgresql://gfh_app:AppSecret99!@app-db.internal:5432/org_app_db',
            'public',
            $branding,
            $features,
        );

        $ciphertext = null;
        if ($readerUrl !== null) {
            $ciphertext = OrganizationReaderFactory::encodeCiphertext(
                SecretBox::fromConfig($this->app->config())->encrypt($readerUrl),
            );
            $stmt = $this->core->prepare('UPDATE organizations SET reader_connection_encrypted = :enc WHERE id = :id');
            $stmt->execute(['enc' => $ciphertext, 'id' => $org->id]);
        }

        return ['id' => $org->id, 'slug' => $org->slug, 'ciphertext' => $ciphertext];
    }

    /**
     * Builds a stub org PDO that records every prepared/executed SQL statement and serves fixture rows
     * for the five org_contract views.
     *
     * @param array{
     *     contract_info?: array<string, mixed>,
     *     kpis?: list<array<string, mixed>>,
     *     order_stage_counts?: list<array<string, mixed>>,
     *     measures?: list<array<string, mixed>>,
     *     alerts?: list<array<string, mixed>>,
     * } $views
     * @param list<string> $recordedSql
     */
    private function stubOrgPdo(array $views, array &$recordedSql): \PDO
    {
        $pdo = $this->createStub(\PDO::class);

        $pdo->method('exec')->willReturnCallback(static function (string $sql) use (&$recordedSql): int {
            $recordedSql[] = 'EXEC: ' . $sql;

            return 0;
        });

        $pdo->method('query')->willReturnCallback(function (string $sql) use (&$recordedSql): \PDOStatement {
            $recordedSql[] = 'QUERY: ' . $sql;
            $stmt = $this->createStub(\PDOStatement::class);
            $stmt->method('fetchAll')->willReturn([]);
            $stmt->method('fetch')->willReturn(false);

            return $stmt;
        });

        $pdo->method('prepare')->willReturnCallback(function (string $sql) use ($views, &$recordedSql): \PDOStatement {
            $recordedSql[] = $sql;
            $stmt = $this->createStub(\PDOStatement::class);
            $stmt->method('execute')->willReturn(true);

            if (str_contains($sql, 'org_contract.contract_info')) {
                $stmt->method('fetch')->willReturn($views['contract_info'] ?? [
                    'contract_version' => 1,
                    'as_of' => '2026-11-29T02:30:00+00:00',
                    'org_migration_version' => 7,
                ]);
            } elseif (str_contains($sql, 'org_contract.kpis')) {
                $stmt->method('fetchAll')->willReturn($views['kpis'] ?? []);
            } elseif (str_contains($sql, 'org_contract.order_stage_counts')) {
                $stmt->method('fetchAll')->willReturn($views['order_stage_counts'] ?? []);
            } elseif (str_contains($sql, 'org_contract.measures')) {
                $stmt->method('fetchAll')->willReturn($views['measures'] ?? []);
            } elseif (str_contains($sql, 'org_contract.alerts')) {
                $stmt->method('fetchAll')->willReturn($views['alerts'] ?? []);
            } else {
                $stmt->method('fetchAll')->willReturn([]);
                $stmt->method('fetch')->willReturn(false);
            }

            return $stmt;
        });

        return $pdo;
    }

    /** @param list<string> $statements */
    private function assertReadOnlySqlOnly(array $statements): void
    {
        foreach ($statements as $sql) {
            $this->assertDoesNotMatchRegularExpression(
                '/\b(INSERT|UPDATE|DELETE|DROP|ALTER|TRUNCATE|CREATE|GRANT|REVOKE)\b/i',
                $sql,
                'Super Admin must never send write SQL to an organization database: ' . $sql,
            );
            $this->assertStringContainsString('org_contract.', $sql, 'Expected read from org_contract view only: ' . $sql);
        }
    }

    // ------------------------------------------------------------------ 1. Isolation, single contact, and read-only SQL

    public function testIsolationAcrossBrokenAndHealthyOrganizationsContactsEachOnceAndNeverWrites(): void
    {
        $sa = $this->kit->staff('sa-iso@example.test', TestKit::PASSWORD, 'super_admin', 'active', 'Super Admin');

        $okSecretPass = 'OkReaderPass44!';
        $okSecretHost = 'ok-org-db.internal.test';
        $downSecretPass = 'DownReaderPass55!';
        $downSecretHost = 'down-org-db.internal.test';
        $mmSecretPass = 'MismatchReaderPass66!';
        $mmSecretHost = 'mismatch-org-db.internal.test';

        $okOrg = $this->seedOrganization(
            'healthy-org',
            'Healthy Organization',
            'HLTH',
            'postgresql://gfh_reader.proj1:' . rawurlencode($okSecretPass) . '@' . $okSecretHost . ':6543/postgres?sslmode=require',
        );
        $downOrg = $this->seedOrganization(
            'broken-org',
            'Broken Organization',
            'BRK',
            'postgresql://gfh_reader.proj2:' . rawurlencode($downSecretPass) . '@' . $downSecretHost . ':6543/postgres?sslmode=require',
        );
        $mmOrg = $this->seedOrganization(
            'mismatch-org',
            'Mismatch Organization',
            'MM',
            'postgresql://gfh_reader:' . rawurlencode($mmSecretPass) . '@' . $mmSecretHost . ':5432/org_db?sslmode=require',
        );
        $noneOrg = $this->seedOrganization('unconnected-org', 'Unconnected Organization', 'UNC', null);

        /** @var array<string, int> $connectCounts */
        $connectCounts = [];
        /** @var list<string> $recordedSql */
        $recordedSql = [];

        $connector = function (ConnectionString $connection, string $slug) use (&$connectCounts, &$recordedSql): \PDO {
            $connectCounts[$slug] = ($connectCounts[$slug] ?? 0) + 1;

            if ($slug === 'broken-org') {
                throw new \PDOException('SQLSTATE[08006] pgsql:host=' . $connection->host . ';password=' . $connection->password);
            }

            if ($slug === 'mismatch-org') {
                return $this->stubOrgPdo([
                    'contract_info' => [
                        'contract_version' => 2,
                        'as_of' => '2026-11-29T01:00:00+00:00',
                        'org_migration_version' => 9,
                    ],
                ], $recordedSql);
            }

            return $this->stubOrgPdo([
                'contract_info' => [
                    'contract_version' => 1,
                    'as_of' => '2026-11-26T16:30:00+00:00',
                    'org_migration_version' => 7,
                ],
                'kpis' => [
                    ['kpi_key' => 'active_orders', 'label' => 'Active orders', 'value' => '18', 'as_of' => '2026-11-26T16:30:00+00:00'],
                ],
                'order_stage_counts' => [
                    ['stage_key' => 'packing', 'stage_label' => 'Packing at hub', 'mapped_group' => 'in_progress', 'sort_order' => 2, 'order_count' => 6],
                ],
                'measures' => [
                    ['measure_key' => 'cold_chain', 'label' => 'Cold-chain compliance', 'value' => '98.6', 'unit' => '%', 'as_of' => '2026-11-26T16:30:00+00:00'],
                ],
                'alerts' => [
                    ['alert_type' => 'out_of_stock', 'severity' => 'critical', 'entity' => 'product_variant', 'entity_id' => 'SKU-99', 'message' => 'Out of stock: SKU-99', 'raised_at' => '2026-11-26T16:20:00+00:00'],
                ],
            ], $recordedSql);
        };

        // 1. Organizations list: returns 200, shows freshness for healthy org and state badges for the others.
        $listBrowser = $this->browser($sa->id, null, $connector);
        $listResp = $this->get($listBrowser, '/superadmin/organizations');
        $this->assertSame(200, $listResp->status());
        $listBody = $listResp->body();

        $this->assertStringContainsString('Healthy Organization', $listBody);
        $this->assertStringContainsString('27 Nov 2026, 00:30 Asia/Manila', $listBody);
        $this->assertStringContainsString('Broken Organization', $listBody);
        $this->assertStringContainsString('Unreachable or paused', $listBody);
        $this->assertStringContainsString('Mismatch Organization', $listBody);
        $this->assertStringContainsString('Contract mismatch', $listBody);
        $this->assertStringContainsString('Unconnected Organization', $listBody);
        $this->assertStringContainsString('Not connected', $listBody);

        // Each connected/configured org contacted at most once on the list request; unconnected org 0 times.
        $this->assertSame(1, $connectCounts['healthy-org'] ?? 0);
        $this->assertSame(1, $connectCounts['broken-org'] ?? 0);
        $this->assertSame(1, $connectCounts['mismatch-org'] ?? 0);
        $this->assertSame(0, $connectCounts['unconnected-org'] ?? 0);

        // 2. Detail page for broken org: returns 200, shows single top notice, keeps registry facts, no health cards.
        $connectCounts = [];
        $brokenDetail = $this->get($this->browser($sa->id, null, $connector), '/superadmin/organizations/broken-org');
        $this->assertSame(200, $brokenDetail->status());
        $brokenBody = $brokenDetail->body();
        $this->assertStringContainsString('Unreachable or paused', $brokenBody);
        $this->assertStringContainsString('This organization database is currently unreachable or paused.', $brokenBody);
        $this->assertStringContainsString('General information', $brokenBody);
        $this->assertStringContainsString('Broken Organization', $brokenBody);
        $this->assertStringNotContainsString('Contract health', $brokenBody);
        $this->assertSame(1, $connectCounts['broken-org'] ?? 0);

        // 3. Detail page for healthy org: returns 200, shows all 5 health cards, contacts org exactly once.
        $connectCounts = [];
        $healthyDetail = $this->get($this->browser($sa->id, null, $connector), '/superadmin/organizations/healthy-org');
        $this->assertSame(200, $healthyDetail->status());
        $healthyBody = $healthyDetail->body();
        $this->assertStringContainsString('General information', $healthyBody);
        $this->assertStringContainsString('Contract health', $healthyBody);
        $this->assertStringContainsString('Active orders', $healthyBody);
        $this->assertStringContainsString('Packing at hub', $healthyBody);
        $this->assertStringContainsString('Cold-chain compliance', $healthyBody);
        $this->assertStringContainsString('Out of stock: SKU-99', $healthyBody);
        $this->assertSame(1, $connectCounts['healthy-org'] ?? 0, 'Healthy organization must be contacted at most once per detail request.');

        // 4. Detail pages for contract_mismatch and not_connected: each shows its notice while registry facts stay.
        $mmDetail = $this->get($this->browser($sa->id, null, $connector), '/superadmin/organizations/mismatch-org');
        $this->assertSame(200, $mmDetail->status());
        $this->assertStringContainsString('Contract mismatch', $mmDetail->body());
        $this->assertStringContainsString('unsupported reporting contract version', $mmDetail->body());
        $this->assertStringContainsString('Mismatch Organization', $mmDetail->body());
        $this->assertStringNotContainsString('Contract health', $mmDetail->body());

        $noneDetail = $this->get($this->browser($sa->id, null, $connector), '/superadmin/organizations/unconnected-org');
        $this->assertSame(200, $noneDetail->status());
        $this->assertStringContainsString('Not connected', $noneDetail->body());
        $this->assertStringContainsString('No reader connection is configured for this organization.', $noneDetail->body());
        $this->assertStringContainsString('Unconnected Organization', $noneDetail->body());
        $this->assertStringNotContainsString('Contract health', $noneDetail->body());

        // 5. No secrets, hosts, passwords, or ciphertexts in any response.
        $forbidden = [
            'postgresql://',
            'AppSecret99!',
            'app-db.internal',
            $okSecretPass,
            $okSecretHost,
            $downSecretPass,
            $downSecretHost,
            $mmSecretPass,
            $mmSecretHost,
            'SQLSTATE',
            (string) $okOrg['ciphertext'],
            (string) $downOrg['ciphertext'],
            (string) $mmOrg['ciphertext'],
        ];
        foreach ([$listBody, $brokenBody, $healthyBody, $mmDetail->body(), $noneDetail->body()] as $body) {
            foreach ($forbidden as $secret) {
                $this->assertStringNotContainsString($secret, $body, 'Response leaked forbidden value: ' . $secret);
            }
        }

        // 6. Zero write SQL and zero app-connection calls.
        $this->assertNotEmpty($recordedSql);
        $this->assertReadOnlySqlOnly($recordedSql);
        $this->assertSame(0, $this->orgAppFactoryCalls);
    }

    // ------------------------------------------------------------------ 2. Populated cards, empty states, and XSS escaping

    public function testConnectedDetailRendersPopulatedCardsEmptyStatesAndEscapesHostileLabelsAndMessages(): void
    {
        $sa = $this->kit->staff('sa-cards@example.test', TestKit::PASSWORD, 'super_admin', 'active', 'Super Cards');

        $this->seedOrganization(
            'full-org',
            'Full Data Org',
            'FDO',
            'postgresql://gfh_reader:FullPass123!@full.internal.test:5432/org_full?sslmode=require',
        );
        $this->seedOrganization(
            'empty-org',
            'Empty Views Org',
            'EVO',
            'postgresql://gfh_reader:EmptyPass123!@empty.internal.test:5432/org_empty?sslmode=require',
        );

        /** @var list<string> $recordedSql */
        $recordedSql = [];
        $connector = function (ConnectionString $connection, string $slug) use (&$recordedSql): \PDO {
            if ($slug === 'empty-org') {
                return $this->stubOrgPdo([
                    'contract_info' => [
                        'contract_version' => 1,
                        'as_of' => '2026-11-29T04:00:00+00:00',
                        'org_migration_version' => 7,
                    ],
                    'kpis' => [],
                    'order_stage_counts' => [],
                    'measures' => [],
                    'alerts' => [],
                ], $recordedSql);
            }

            return $this->stubOrgPdo([
                'contract_info' => [
                    'contract_version' => 1,
                    'as_of' => '2026-11-29T04:15:00+00:00',
                    'org_migration_version' => 7,
                ],
                'kpis' => [
                    ['kpi_key' => 'active_orders', 'label' => 'Active orders', 'value' => '12', 'as_of' => '2026-11-29T04:15:00+00:00'],
                    ['kpi_key' => 'open_purchase_orders', 'label' => 'Open purchase orders', 'value' => '5', 'as_of' => '2026-11-29T04:15:00+00:00'],
                ],
                'order_stage_counts' => [
                    ['stage_key' => 'design_review', 'stage_label' => 'Design <script>alert("stage")</script>', 'mapped_group' => 'open', 'sort_order' => 1, 'order_count' => 4],
                    ['stage_key' => 'delivered', 'stage_label' => 'Delivered to site', 'mapped_group' => 'complete', 'sort_order' => 4, 'order_count' => 1200],
                ],
                'measures' => [
                    ['measure_key' => 'lead_time', 'label' => 'Lead <script>alert("measure")</script>', 'value' => '12.40', 'unit' => '<b>days</b>', 'as_of' => '2026-11-29T04:15:00+00:00'],
                ],
                'alerts' => [
                    ['alert_type' => 'out_of_stock', 'severity' => 'critical', 'entity' => 'product_variant', 'entity_id' => 'SKU-1', 'message' => 'Critical <script>alert("alert1")</script>', 'raised_at' => '2026-11-29T04:10:00+00:00'],
                    ['alert_type' => 'low_stock', 'severity' => 'warning', 'entity' => 'product_variant', 'entity_id' => 'SKU-2', 'message' => 'Warning "quotes" & <img src=x onerror=alert(1)>', 'raised_at' => '2026-11-29T04:05:00+00:00'],
                ],
            ], $recordedSql);
        };

        // 1. Populated cards + escaping + severity grouping order (Critical before Warning).
        $fullResp = $this->get($this->browser($sa->id, null, $connector), '/superadmin/organizations/full-org');
        $this->assertSame(200, $fullResp->status());
        $fullBody = $fullResp->body();

        $this->assertStringContainsString('Contract health', $fullBody);
        $this->assertStringContainsString('v1', $fullBody);
        $this->assertStringContainsString('v7', $fullBody);
        $this->assertStringContainsString('29 Nov 2026, 12:15 Asia/Manila', $fullBody);
        $this->assertStringContainsString('Active orders', $fullBody);
        $this->assertStringContainsString('Open purchase orders', $fullBody);
        $this->assertStringContainsString('Order progress', $fullBody);
        $this->assertStringContainsString('Delivered to site', $fullBody);
        $this->assertStringContainsString('1,200', $fullBody);
        $this->assertStringContainsString('Extension measures', $fullBody);
        $this->assertStringContainsString('12.4', $fullBody);
        $this->assertStringContainsString('Active alerts', $fullBody);
        $this->assertStringContainsString('2 active', $fullBody);

        // Critical group appears before Warning group.
        $critPos = strpos($fullBody, '>Critical<');
        $warnPos = strpos($fullBody, '>Warning<');
        $this->assertNotFalse($critPos);
        $this->assertNotFalse($warnPos);
        $this->assertLessThan($warnPos, $critPos);

        // Hostile markup in stage label, measure label/unit, and alert messages must be escaped.
        $this->assertStringNotContainsString('<script>alert(', $fullBody);
        $this->assertStringNotContainsString('<img src=x onerror=alert(1)>', $fullBody);
        $this->assertStringNotContainsString('<b>days</b>', $fullBody);
        $this->assertStringContainsString('Design &lt;script&gt;alert(&quot;stage&quot;)&lt;/script&gt;', $fullBody);
        $this->assertStringContainsString('Lead &lt;script&gt;alert(&quot;measure&quot;)&lt;/script&gt;', $fullBody);
        $this->assertStringContainsString('&lt;b&gt;days&lt;/b&gt;', $fullBody);
        $this->assertStringContainsString('Critical &lt;script&gt;alert(&quot;alert1&quot;)&lt;/script&gt;', $fullBody);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $fullBody);

        // 2. Empty states when contract is ok but views return 0 rows.
        $emptyResp = $this->get($this->browser($sa->id, null, $connector), '/superadmin/organizations/empty-org');
        $this->assertSame(200, $emptyResp->status());
        $emptyBody = $emptyResp->body();

        $this->assertStringContainsString('Contract health', $emptyBody);
        $this->assertStringContainsString('No order-stage rows yet', $emptyBody);
        $this->assertStringContainsString('No extension measures', $emptyBody);
        $this->assertStringContainsString('No active alerts', $emptyBody);
        $this->assertStringContainsString('0 active', $emptyBody);

        $this->assertReadOnlySqlOnly($recordedSql);
        $this->assertSame(0, $this->orgAppFactoryCalls);
    }

    // ------------------------------------------------------------------ 3. Role matrix holds on both pages

    /** @return array<string, array{string}> */
    public static function healthPages(): array
    {
        return [
            'organizations list' => ['/superadmin/organizations'],
            'organization detail' => ['/superadmin/organizations/role-health-org'],
        ];
    }

    #[DataProvider('healthPages')]
    public function testRoleMatrixHoldsOnOrganizationsHealthPages(string $path): void
    {
        $this->seedOrganization(
            'role-health-org',
            'Role Health Org',
            'RHO',
            'postgresql://gfh_reader:RolePass77!@role.internal.test:5432/org_role?sslmode=require',
        );
        $sa = $this->kit->staff('sa-rh@example.test', TestKit::PASSWORD, 'super_admin', 'active', 'Super Role');
        $gv = $this->kit->staff('gv-rh@example.test', TestKit::PASSWORD, 'group_viewer', 'active', 'Viewer Role');

        /** @var list<string> $recordedSql */
        $recordedSql = [];
        $connector = fn (): \PDO => $this->stubOrgPdo([
            'contract_info' => [
                'contract_version' => 1,
                'as_of' => '2026-11-29T05:00:00+00:00',
                'org_migration_version' => 7,
            ],
            'kpis' => [
                ['kpi_key' => 'active_orders', 'label' => 'Active orders', 'value' => '9', 'as_of' => '2026-11-29T05:00:00+00:00'],
            ],
        ], $recordedSql);

        // Super Admin and Group Viewer both receive 200 with the same read-only health data.
        $saResp = $this->get($this->browser($sa->id, null, $connector), $path);
        $this->assertSame(200, $saResp->status());
        $this->assertSame('no-store', $saResp->header('Cache-Control'));
        $this->assertStringContainsString('29 Nov 2026, 13:00 Asia/Manila', $saResp->body());

        $gvResp = $this->get($this->browser($gv->id, null, $connector), $path);
        $this->assertSame(200, $gvResp->status());
        $this->assertSame('no-store', $gvResp->header('Cache-Control'));
        $this->assertStringContainsString('View only', $gvResp->body());
        $this->assertStringContainsString('29 Nov 2026, 13:00 Asia/Manila', $gvResp->body());

        // Organization roles (admin, manager, staff, cashier) are refused with 403 and never contact the reader.
        $unauthorizedConnects = 0;
        $countingConnector = static function () use (&$unauthorizedConnects): \PDO {
            $unauthorizedConnects++;
            throw new \RuntimeException('Unauthorized actor must never trigger reader connection.');
        };

        $otherOrg = $this->kit->organization('role-other-' . bin2hex(random_bytes(2)));
        foreach (['admin', 'manager', 'staff', 'cashier'] as $role) {
            $member = $this->kit->member($otherOrg, $role . '-rh@example.test', $role);
            $refused = $this->get($this->browser($member->id, null, $countingConnector), $path);
            $this->assertSame(403, $refused->status(), "$role must receive 403 on $path");
        }

        // Guest and customer are redirected to /superadmin/sign-in.
        $guest = $this->get($this->browser(null, null, $countingConnector), $path);
        $this->assertSame(302, $guest->status());
        $this->assertSame('/superadmin/sign-in?next=' . rawurlencode($path), $guest->header('Location'));

        $customer = $this->kit->auth->registerCustomer('Cust', 'cust-rh@example.test', TestKit::PASSWORD);
        $custResp = $this->get($this->browser(null, $customer->id, $countingConnector), $path);
        $this->assertSame(302, $custResp->status());

        $this->assertSame(0, $unauthorizedConnects);
        $this->assertReadOnlySqlOnly($recordedSql);
        $this->assertSame(0, $this->orgAppFactoryCalls);
    }
}
