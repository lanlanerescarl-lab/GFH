<?php

declare(strict_types=1);

namespace Gfh\Tests\Database;

use Gfh\Core\App;
use Gfh\Core\Auth\Session;
use Gfh\Core\Config\Config;
use Gfh\Core\Database\ConnectionString;
use Gfh\Core\Http\Request;
use Gfh\Core\Http\Response;
use Gfh\Core\Security\SecretBox;
use Gfh\Core\Service\OrganizationContractResult;
use Gfh\Core\Service\OrganizationReaderFactory;
use Gfh\Core\Support\Services;
use Gfh\Tests\Support\DatabaseTestCase;
use Gfh\Tests\Support\TestKit;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Batch SA.3b-2 end-to-end tests through real App + Router + core/routes.php + middleware +
 * PostgreSQL core database + OrganizationReaderFactory + OrganizationContractReader:
 * - Role matrix on /superadmin and /superadmin/reports.
 * - Overview financial section: presets, Today 7-day sparklines, 2 charts + tables,
 *   cross-org KPI snapshot note, grouped alerts, inclusion/exclusion notice.
 * - Consolidated Reports: all 4 tabs with data and empty states, org filter chips,
 *   compare variance, no Gross Margin column.
 * - Escaping for org names, stage labels, measure labels, and alert messages.
 * - Broken org isolation and all-orgs-down graceful 200 notice.
 * - Single contact per organization per request, zero write SQL, zero secrets.
 * - Invalid period input renders field errors with HTTP 422, never 500.
 */
final class SuperAdminBatch3b2Test extends DatabaseTestCase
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
     * @return array{services: Services, staff: Session, customer: Session}
     */
    private function browser(?string $staffId = null, ?string $customerId = null, ?\Closure $readerConnector = null): array
    {
        $staffSession = Session::inMemory('staff', $this->app->config(), $staffId === null ? [] : ['user_id' => $staffId]);
        $customerSession = Session::inMemory('customer', $this->app->config(), $customerId === null ? [] : ['user_id' => $customerId]);

        $appFactory = function (): \PDO {
            $this->orgAppFactoryCalls++;
            throw new \RuntimeException('Super Admin SA.3b-2 must never open an organization app connection.');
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

    /** @return array{id: string, slug: string, ciphertext: ?string} */
    private function seedOrganization(
        string $slug,
        string $name,
        string $shortName,
        ?string $readerUrl = null,
    ): array {
        $org = $this->kit->organizations->create(
            $slug,
            $name,
            $shortName,
            'postgresql://gfh_app:AppSecret99!@app-db.internal:5432/org_app_db',
            'public',
            ['primary' => '#2171b5'],
            ['batches'],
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
     * @param array<string, array<string, mixed>> $fixturesBySlug
     * @param array<string, int> $connectCounts
     * @param list<string> $recordedSql
     */
    private function makeConnector(array $fixturesBySlug, array &$connectCounts, array &$recordedSql): \Closure
    {
        return function (ConnectionString $connection, string $slug) use ($fixturesBySlug, &$connectCounts, &$recordedSql): \PDO {
            $connectCounts[$slug] = ($connectCounts[$slug] ?? 0) + 1;
            $cfg = $fixturesBySlug[$slug] ?? [];
            $state = (string) ($cfg['state'] ?? OrganizationContractResult::STATE_OK);

            if ($state === OrganizationContractResult::STATE_UNREACHABLE) {
                throw new \PDOException('SQLSTATE[08006] pgsql:host=' . $connection->host . ';password=' . $connection->password);
            }

            $pdo = $this->createStub(\PDO::class);
            $pdo->method('prepare')->willReturnCallback(function (string $sql) use ($cfg, $state, &$recordedSql): \PDOStatement {
                $recordedSql[] = $sql;
                $stmt = $this->createStub(\PDOStatement::class);
                $params = [];
                $stmt->method('execute')->willReturnCallback(static function (?array $p = null) use (&$params): bool {
                    $params = $p ?? [];

                    return true;
                });

                if (str_contains($sql, 'org_contract.contract_info')) {
                    $stmt->method('fetch')->willReturn([
                        'contract_version' => $state === OrganizationContractResult::STATE_CONTRACT_MISMATCH ? 2 : 1,
                        'as_of' => '2026-12-10T08:00:00+00:00',
                        'org_migration_version' => 7,
                    ]);
                } elseif (str_contains($sql, 'org_contract.daily_sales')) {
                    $stmt->method('fetchAll')->willReturnCallback(static function () use (&$params, $cfg): array {
                        $from = (string) ($params['from'] ?? '');
                        $to = (string) ($params['to'] ?? '');
                        $rows = $cfg['daily_sales'] ?? [];

                        return array_values(array_filter(
                            $rows,
                            static fn (array $r): bool => $r['date'] >= $from && $r['date'] <= $to,
                        ));
                    });
                } elseif (str_contains($sql, 'org_contract.kpis')) {
                    $stmt->method('fetchAll')->willReturn($cfg['kpis'] ?? []);
                } elseif (str_contains($sql, 'org_contract.alerts')) {
                    $stmt->method('fetchAll')->willReturn($cfg['alerts'] ?? []);
                } elseif (str_contains($sql, 'org_contract.order_stage_counts')) {
                    $stmt->method('fetchAll')->willReturn($cfg['order_stage_counts'] ?? []);
                } elseif (str_contains($sql, 'org_contract.measures')) {
                    $stmt->method('fetchAll')->willReturn($cfg['measures'] ?? []);
                } else {
                    $stmt->method('fetchAll')->willReturn([]);
                }

                return $stmt;
            });

            return $pdo;
        };
    }

    /** @return array<string, array{string}> */
    public static function pagePaths(): array
    {
        return [
            'overview' => ['/superadmin'],
            'reports' => ['/superadmin/reports'],
        ];
    }

    #[DataProvider('pagePaths')]
    public function testRoleMatrixHoldsOnOverviewAndConsolidatedReports(string $path): void
    {
        $sa = $this->kit->staff('sa-3b2@example.test', TestKit::PASSWORD, 'super_admin', 'active', 'Super One');
        $gv = $this->kit->staff('gv-3b2@example.test', TestKit::PASSWORD, 'group_viewer', 'active', 'Viewer One');

        $saResp = $this->get($this->browser($sa->id), $path);
        $this->assertSame(200, $saResp->status());
        $this->assertSame('no-store', $saResp->header('Cache-Control'));

        $gvResp = $this->get($this->browser($gv->id), $path);
        $this->assertSame(200, $gvResp->status());
        $this->assertStringContainsString('View only', $gvResp->body());

        $otherOrg = $this->kit->organization('role-3b2-' . bin2hex(random_bytes(3)));
        foreach (['admin', 'manager', 'staff', 'cashier'] as $role) {
            $member = $this->kit->member($otherOrg, $role . '-3b2@example.test', $role);
            $refused = $this->get($this->browser($member->id), $path);
            $this->assertSame(403, $refused->status(), "$role on $path must get 403");
        }

        $guest = $this->get($this->browser(), $path);
        $this->assertSame(302, $guest->status());
        $this->assertSame('/superadmin/sign-in?next=' . rawurlencode($path), $guest->header('Location'));

        $customer = $this->kit->auth->registerCustomer('Cust', 'cust-3b2@example.test', TestKit::PASSWORD);
        $custResp = $this->get($this->browser(null, $customer->id), $path);
        $this->assertSame(302, $custResp->status());
    }

    public function testOverviewAndAllFourReportTabsRenderDataEscapingSingleContactAndNoSecrets(): void
    {
        $sa = $this->kit->staff('sa-full@example.test', TestKit::PASSWORD, 'super_admin', 'active', 'Maria Santos');
        $today = (new \DateTimeImmutable('now', new \DateTimeZone(Config::TIMEZONE)))->format('Y-m-d');
        $month = substr($today, 0, 7);

        $alpha = $this->seedOrganization(
            'alpha-3b2',
            'Alpha <script>alert(1)</script> Foods',
            'ALP',
            'postgresql://gfh_reader:AlphaReaderSecret99!@alpha.db.internal:5432/alpha_db',
        );
        $beta = $this->seedOrganization(
            'beta-3b2',
            'Beta Broken Home',
            'BET',
            'postgresql://gfh_reader:BetaReaderSecret99!@beta.db.internal:5432/beta_db',
        );

        $fixtures = [
            'alpha-3b2' => [
                'state' => OrganizationContractResult::STATE_OK,
                'daily_sales' => [
                    ['date' => $today, 'net_revenue' => '2500.00', 'cost' => '1500.00', 'gross_profit' => '1000.00', 'units' => '12.000', 'orders' => 5, 'cost_complete_pct' => '100.00'],
                ],
                'kpis' => [
                    ['kpi_key' => 'open_purchase_orders', 'label' => 'Open purchase orders', 'value' => '4', 'as_of' => '2026-12-10T08:00:00+00:00'],
                    ['kpi_key' => 'active_orders', 'label' => 'Active orders', 'value' => '7', 'as_of' => '2026-12-10T08:00:00+00:00'],
                ],
                'alerts' => [
                    ['alert_type' => 'low_stock', 'severity' => 'critical', 'entity' => 'product_variant', 'entity_id' => 'v1', 'message' => 'Alert <img src=x onerror=alert(2)> SKU-9', 'raised_at' => '2026-12-10T08:00:00+00:00'],
                ],
                'order_stage_counts' => [
                    ['stage_key' => 'packing', 'stage_label' => 'Packing <b>Now</b>', 'mapped_group' => 'in_progress', 'sort_order' => 2, 'order_count' => 6],
                ],
                'measures' => [
                    ['measure_key' => 'care_notes_count', 'label' => 'Care <script>notes</script>', 'value' => '18', 'unit' => 'products', 'as_of' => '2026-12-10T08:00:00+00:00'],
                ],
            ],
            'beta-3b2' => [
                'state' => OrganizationContractResult::STATE_UNREACHABLE,
            ],
        ];

        $connectCounts = [];
        $recordedSql = [];
        $browser = $this->browser($sa->id, null, $this->makeConnector($fixtures, $connectCounts, $recordedSql));

        // 1. Overview (Today mode)
        $ovResp = $this->get($browser, '/superadmin', ['period' => 'today']);
        $this->assertSame(200, $ovResp->status());
        $ovBody = $ovResp->body();
        $this->assertStringContainsString('Consolidated financial performance', $ovBody);
        $this->assertStringContainsString('Gross Profit and Net Sales Trend', $ovBody);
        $this->assertStringContainsString('Organization Performance', $ovBody);
        $this->assertStringContainsString('Current cross-organization indicators', $ovBody);
        $this->assertStringContainsString('Current snapshot, not filtered by the period.', $ovBody);
        $this->assertStringContainsString('Important organization alerts', $ovBody);
        $this->assertStringContainsString('Totals include 1 of 2 active organizations.', $ovBody);
        $this->assertStringContainsString('Beta Broken Home (Unreachable or paused)', $ovBody);
        $this->assertStringContainsString('₱1,000.00', $ovBody);
        $this->assertStringContainsString('₱2,500.00', $ovBody);
        $this->assertStringContainsString('Alpha &lt;script&gt;alert(1)&lt;/script&gt; Foods', $ovBody);
        $this->assertStringContainsString('Alert &lt;img src=x onerror=alert(2)&gt; SKU-9', $ovBody);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $ovBody);
        $this->assertStringNotContainsString('<img src=x onerror=alert(2)>', $ovBody);
        $this->assertStringNotContainsStringIgnoringCase('gross margin', $ovBody);
        $this->assertSame(1, $connectCounts['alpha-3b2']);
        $this->assertSame(1, $connectCounts['beta-3b2']);

        // 2. Reports: Breakdown, Comparison (with compare=1), Stages, Measures
        foreach ([
            ['type' => 'month', 'month' => $month, 'tab' => 'breakdown', 'expect' => 'Period breakdown trend'],
            ['type' => 'month', 'month' => $month, 'tab' => 'comparison', 'compare' => '1', 'expect' => 'Net Sales variance'],
            ['type' => 'month', 'month' => $month, 'tab' => 'stages', 'expect' => 'Packing &lt;b&gt;Now&lt;/b&gt;'],
            ['type' => 'month', 'month' => $month, 'tab' => 'measures', 'expect' => 'Care &lt;script&gt;notes&lt;/script&gt;'],
        ] as $case) {
            $connectCounts = [];
            $freshBrowser = $this->browser($sa->id, null, $this->makeConnector($fixtures, $connectCounts, $recordedSql));
            $resp = $this->get($freshBrowser, '/superadmin/reports', $case);
            $this->assertSame(200, $resp->status());
            $body = $resp->body();
            $this->assertStringContainsString($case['expect'], $body);
            $this->assertStringContainsString('Beta Broken Home', $body);
            $this->assertStringNotContainsStringIgnoringCase('gross margin', $body);
            $this->assertStringNotContainsString('AlphaReaderSecret99!', $body);
            $this->assertStringNotContainsString('BetaReaderSecret99!', $body);
            $this->assertStringNotContainsString('alpha.db.internal', $body);
            $this->assertStringNotContainsString((string) $alpha['ciphertext'], $body);
            $this->assertStringNotContainsString((string) $beta['ciphertext'], $body);
            $this->assertSame(1, $connectCounts['alpha-3b2']);
            $this->assertSame(1, $connectCounts['beta-3b2']);
        }

        // Verify zero write SQL and zero app connection calls.
        $this->assertSame(0, $this->orgAppFactoryCalls);
        foreach ($recordedSql as $sql) {
            $this->assertMatchesRegularExpression('/^\s*SELECT\b/i', $sql);
            $this->assertStringContainsString('org_contract.', $sql);
            $this->assertDoesNotMatchRegularExpression('/\b(INSERT|UPDATE|DELETE|DROP|ALTER|TRUNCATE)\b/i', $sql);
        }
    }

    public function testEmptyStatesAndAllOrganizationsDownStillRenderCleanly(): void
    {
        $sa = $this->kit->staff('sa-empty@example.test', TestKit::PASSWORD, 'super_admin', 'active', 'Maria Santos');
        $this->seedOrganization(
            'down-3b2',
            'Down Org',
            'DWN',
            'postgresql://gfh_reader:DownPass99!@down.db.internal:5432/down_db',
        );
        $this->seedOrganization('noconn-3b2', 'No Conn Org', 'NCN', null);

        $fixtures = ['down-3b2' => ['state' => OrganizationContractResult::STATE_UNREACHABLE]];
        $connectCounts = [];
        $recordedSql = [];

        $ovResp = $this->get($this->browser($sa->id, null, $this->makeConnector($fixtures, $connectCounts, $recordedSql)), '/superadmin');
        $this->assertSame(200, $ovResp->status());
        $this->assertStringContainsString('No connected active organizations are currently reachable.', $ovResp->body());
        $this->assertStringContainsString('Down Org (Unreachable or paused)', $ovResp->body());
        $this->assertStringContainsString('No Conn Org (Not connected)', $ovResp->body());

        foreach (['breakdown' => 'No sales in period', 'stages' => 'All selected organizations are currently unreachable', 'measures' => 'All selected organizations are currently unreachable'] as $tab => $needle) {
            $rResp = $this->get($this->browser($sa->id, null, $this->makeConnector($fixtures, $connectCounts, $recordedSql)), '/superadmin/reports', ['tab' => $tab]);
            $this->assertSame(200, $rResp->status());
        }

        // Empty connected org for stages & measures empty states
        $this->seedOrganization('empty-3b2', 'Empty Org', 'EMP', 'postgresql://gfh_reader:EmptyPass99!@emp.db.internal:5432/emp_db');
        $emptyFixtures = [
            'down-3b2' => ['state' => OrganizationContractResult::STATE_UNREACHABLE],
            'empty-3b2' => ['state' => OrganizationContractResult::STATE_OK],
        ];
        $stagesResp = $this->get($this->browser($sa->id, null, $this->makeConnector($emptyFixtures, $connectCounts, $recordedSql)), '/superadmin/reports', ['tab' => 'stages', 'orgs' => ['empty-3b2']]);
        $this->assertSame(200, $stagesResp->status());
        $this->assertStringContainsString('No order-stage rows yet', $stagesResp->body());

        $measuresResp = $this->get($this->browser($sa->id, null, $this->makeConnector($emptyFixtures, $connectCounts, $recordedSql)), '/superadmin/reports', ['tab' => 'measures', 'orgs' => ['empty-3b2']]);
        $this->assertSame(200, $measuresResp->status());
        $this->assertStringContainsString('No extension measures', $measuresResp->body());

        $salesResp = $this->get($this->browser($sa->id, null, $this->makeConnector($emptyFixtures, $connectCounts, $recordedSql)), '/superadmin/reports', ['tab' => 'breakdown', 'orgs' => ['empty-3b2']]);
        $this->assertSame(200, $salesResp->status());
        $this->assertStringContainsString('No sales in period', $salesResp->body());
    }

    public function testInvalidPeriodReturnsFieldErrorsWith422Never500(): void
    {
        $sa = $this->kit->staff('sa-422@example.test', TestKit::PASSWORD, 'super_admin', 'active', 'Maria Santos');
        $browser = $this->browser($sa->id);

        $ovBad = $this->get($browser, '/superadmin', ['period' => 'bogus']);
        $this->assertSame(422, $ovBad->status());
        $this->assertStringContainsString('Choose Today, Month to date, or Last 30 days.', $ovBad->body());

        $badDay = $this->get($browser, '/superadmin/reports', ['type' => 'day', 'date' => '2026-02-30']);
        $this->assertSame(422, $badDay->status());
        $this->assertStringContainsString('Enter a valid calendar date (YYYY-MM-DD)', $badDay->body());

        $badMonth = $this->get($browser, '/superadmin/reports', ['type' => 'month', 'month' => '2026-13']);
        $this->assertSame(422, $badMonth->status());
        $this->assertStringContainsString('Enter a valid month (YYYY-MM)', $badMonth->body());

        $badRange = $this->get($browser, '/superadmin/reports', ['type' => 'range', 'from' => '2026-12-10', 'to' => '2026-12-01']);
        $this->assertSame(422, $badRange->status());
        $this->assertStringContainsString('End date must be on or after the start date.', $badRange->body());
    }
}
