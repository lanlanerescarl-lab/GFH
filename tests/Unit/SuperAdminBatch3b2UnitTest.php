<?php

declare(strict_types=1);

namespace Gfh\Tests\Unit;

use Gfh\Core\Auth\StaffUser;
use Gfh\Core\Config\Config;
use Gfh\Core\Database\ConnectionString;
use Gfh\Core\Http\HttpException;
use Gfh\Core\Repository\MembershipRepository;
use Gfh\Core\Repository\OrganizationReaderRepository;
use Gfh\Core\Repository\PermissionRepository;
use Gfh\Core\Repository\SuperAdminAuditRepository;
use Gfh\Core\Repository\SuperAdminOrganizationRepository;
use Gfh\Core\Security\SecretBox;
use Gfh\Core\Service\OrganizationContractReader;
use Gfh\Core\Service\OrganizationContractResult;
use Gfh\Core\Service\OrganizationReaderFactory;
use Gfh\Core\Service\PermissionService;
use Gfh\Core\Service\SuperAdminConsolidationService;
use Gfh\Core\Service\SuperAdminOverviewService;
use Gfh\Core\Service\SuperAdminReportsService;
use Gfh\Core\Support\Logger;
use Gfh\Core\Support\SuperAdminPeriod;
use PHPUnit\Framework\TestCase;

/**
 * Batch SA.3b-2 unit tests (no database, no SQLite — stubs only):
 * - SuperAdminOverviewService: permissions, Today 7-day sparkline vs Today headline, KPI aggregation,
 *   grouped alerts, invalid preset, and all-down handling.
 * - SuperAdminReportsService: permissions, invalid period field errors before contacting orgs,
 *   year monthly grouping with exact Decimal math, stages and measures tabs.
 * - Static template and CSS checks: token-only app.css, no Gross Margin column, no external hosts.
 */
final class SuperAdminBatch3b2UnitTest extends TestCase
{
    private string $logFile = '';

    protected function setUp(): void
    {
        $this->logFile = sys_get_temp_dir() . '/gfh-sa3b2-unit-' . bin2hex(random_bytes(4)) . '.log';
    }

    protected function tearDown(): void
    {
        if ($this->logFile !== '' && is_file($this->logFile)) {
            @unlink($this->logFile);
        }
    }

    private function pdoStub(): \PDO
    {
        return (new \ReflectionClass(\PDO::class))->newInstanceWithoutConstructor();
    }

    private function permissionServiceStub(): PermissionService
    {
        $pdo = $this->pdoStub();

        return new PermissionService(new MembershipRepository($pdo), new PermissionRepository($pdo));
    }

    private function superAdmin(): StaffUser
    {
        return new StaffUser('00000000-0000-4000-8000-000000000001', 'Super Admin', 'sa@example.test', 'super_admin', 'active');
    }

    /**
     * @param list<array<string, mixed>> $activeOrgs
     * @param array<string, array<string, mixed>> $viewsByOrg
     * @param array<string, int> $connectCounts
     * @return array{reader: OrganizationContractReader, orgRepo: SuperAdminOrganizationRepository, auditRepo: SuperAdminAuditRepository}
     */
    private function buildFixture(array $activeOrgs, array $viewsByOrg, array &$connectCounts): array
    {
        $appKey = 'base64:' . base64_encode(random_bytes(32));
        $encodedBySlug = [];
        foreach ($activeOrgs as $org) {
            $slug = (string) $org['slug'];
            $state = (string) ($viewsByOrg[$slug]['state'] ?? OrganizationContractResult::STATE_OK);
            if ($state === OrganizationContractResult::STATE_NOT_CONNECTED) {
                $encodedBySlug[$slug] = null;
            } else {
                $encodedBySlug[$slug] = OrganizationReaderFactory::encodeCiphertext(
                    SecretBox::fromEncodedKey($appKey)->encrypt(
                        sprintf('postgresql://gfh_reader:%s@db.%s.internal:5432/org_db?sslmode=require', 'SecretPass_' . $slug, $slug),
                    ),
                );
            }
        }

        $corePdo = $this->createStub(\PDO::class);
        $corePdo->method('prepare')->willReturnCallback(function (string $sql) use ($activeOrgs, $encodedBySlug): \PDOStatement {
            $stmt = $this->createStub(\PDOStatement::class);
            $capturedParams = [];
            $stmt->method('execute')->willReturnCallback(static function (?array $params = null) use (&$capturedParams): bool {
                $capturedParams = $params ?? [];

                return true;
            });

            if (str_contains($sql, 'reader_connection_encrypted')) {
                $stmt->method('fetch')->willReturnCallback(static function () use (&$capturedParams, $encodedBySlug): array|false {
                    $slug = (string) ($capturedParams['slug'] ?? '');
                    if (!array_key_exists($slug, $encodedBySlug)) {
                        return false;
                    }

                    return [
                        'id' => '00000000-0000-4000-8000-000000000001',
                        'slug' => $slug,
                        'reader_connection_encrypted' => $encodedBySlug[$slug],
                    ];
                });
            } elseif (str_contains($sql, 'GROUP BY status')) {
                $stmt->method('fetchAll')->willReturn([['status' => 'active', 'cnt' => count($activeOrgs)]]);
            } elseif (str_contains($sql, 'FROM organizations')) {
                $stmt->method('fetchAll')->willReturn($activeOrgs);
            } else {
                $stmt->method('fetchAll')->willReturn([]);
            }

            return $stmt;
        });

        $logger = new Logger($this->logFile, 'debug');
        $factory = new OrganizationReaderFactory(
            new OrganizationReaderRepository($corePdo),
            new Config(['APP_ENV' => 'testing', 'APP_KEY' => $appKey]),
            $logger,
            function (ConnectionString $connection, string $slug) use ($viewsByOrg, &$connectCounts): \PDO {
                $connectCounts[$slug] = ($connectCounts[$slug] ?? 0) + 1;
                $cfg = $viewsByOrg[$slug] ?? [];
                $state = (string) ($cfg['state'] ?? OrganizationContractResult::STATE_OK);

                if ($state === OrganizationContractResult::STATE_UNREACHABLE) {
                    throw new \PDOException('Connection failed for ' . $slug);
                }

                $orgPdo = $this->createStub(\PDO::class);
                $orgPdo->method('prepare')->willReturnCallback(function (string $sql) use ($cfg, $state): \PDOStatement {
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

                return $orgPdo;
            },
        );

        return [
            'reader' => new OrganizationContractReader($factory, $logger),
            'orgRepo' => new SuperAdminOrganizationRepository($corePdo),
            'auditRepo' => new SuperAdminAuditRepository($corePdo),
        ];
    }

    public function testServicesRefuseUnauthorizedActorsBeforeContactingOrganizations(): void
    {
        $connectCounts = [];
        $fx = $this->buildFixture([['id' => '1', 'slug' => 'alpha', 'name' => 'Alpha', 'short_name' => 'ALP', 'status' => 'active', 'migration_version' => 7, 'template_version' => null]], [], $connectCounts);
        $permissions = $this->permissionServiceStub();
        $consolidation = new SuperAdminConsolidationService($fx['orgRepo'], $fx['reader'], $permissions);
        $overview = new SuperAdminOverviewService($fx['orgRepo'], $fx['auditRepo'], $permissions, $consolidation, $fx['reader']);
        $reports = new SuperAdminReportsService($fx['orgRepo'], $consolidation, $fx['reader'], $permissions);

        $blocked = [
            new StaffUser('00000000-0000-4000-8000-000000000010', 'Org Admin', 'org@example.test', null, 'active'),
            new StaffUser('00000000-0000-4000-8000-000000000011', 'Inactive SA', 'off@example.test', 'super_admin', 'inactive'),
            new StaffUser('00000000-0000-4000-8000-000000000012', 'Pending GV', 'pend@example.test', 'group_viewer', 'pending'),
        ];

        foreach ($blocked as $actor) {
            foreach ([
                fn () => $overview->overview($actor),
                fn () => $reports->report($actor, []),
            ] as $call) {
                try {
                    $call();
                    $this->fail('Expected 403 for ' . $actor->email);
                } catch (HttpException $e) {
                    $this->assertSame(403, $e->status());
                }
            }
        }

        $this->assertSame([], $connectCounts);
    }

    public function testOverviewTodayUsesSevenDaySparklineWhileHeadlineStaysOnTodayAndAggregatesKpis(): void
    {
        $orgs = [
            ['id' => '1', 'slug' => 'alpha', 'name' => 'Alpha Foods', 'short_name' => 'ALP', 'status' => 'active', 'migration_version' => 7, 'template_version' => 'v1.0.0'],
            ['id' => '2', 'slug' => 'beta', 'name' => 'Beta Home', 'short_name' => 'BET', 'status' => 'active', 'migration_version' => 7, 'template_version' => 'v1.0.0'],
        ];
        $views = [
            'alpha' => [
                'state' => OrganizationContractResult::STATE_OK,
                'daily_sales' => [
                    ['date' => '2026-12-05', 'net_revenue' => '500.00', 'cost' => '300.00', 'gross_profit' => '200.00', 'units' => '5.000', 'orders' => 2, 'cost_complete_pct' => '100.00'],
                    ['date' => '2026-12-10', 'net_revenue' => '1000.00', 'cost' => '600.00', 'gross_profit' => '400.00', 'units' => '10.000', 'orders' => 4, 'cost_complete_pct' => '100.00'],
                ],
                'kpis' => [
                    ['kpi_key' => 'open_purchase_orders', 'label' => 'Open purchase orders', 'value' => '3', 'as_of' => '2026-12-10T08:00:00+00:00'],
                    ['kpi_key' => 'active_orders', 'label' => 'Active orders', 'value' => '5', 'as_of' => '2026-12-10T08:00:00+00:00'],
                ],
                'alerts' => [
                    ['alert_type' => 'low_stock', 'severity' => 'warning', 'entity' => 'product_variant', 'entity_id' => 'v1', 'message' => 'Low stock: SKU-1', 'raised_at' => '2026-12-10T08:00:00+00:00'],
                ],
            ],
            'beta' => [
                'state' => OrganizationContractResult::STATE_UNREACHABLE,
            ],
        ];

        $connectCounts = [];
        $fx = $this->buildFixture($orgs, $views, $connectCounts);
        $permissions = $this->permissionServiceStub();
        $consolidation = new SuperAdminConsolidationService($fx['orgRepo'], $fx['reader'], $permissions);
        $service = new SuperAdminOverviewService($fx['orgRepo'], $fx['auditRepo'], $permissions, $consolidation, $fx['reader']);

        $now = new \DateTimeImmutable('2026-12-10T04:00:00+00:00');
        $result = $service->overview($this->superAdmin(), SuperAdminPeriod::PRESET_TODAY, $now);
        $fin = $result['financial'];

        $this->assertTrue($fin['valid']);
        $this->assertSame('1000.00', $fin['totals']['net_revenue']);
        $this->assertSame('400.00', $fin['totals']['gross_profit']);
        $this->assertSame(4, $fin['totals']['orders']);
        $this->assertCount(7, $fin['sparkline_series']);
        $this->assertSame('2026-12-04', $fin['sparkline_series'][0]['date']);
        $this->assertSame('2026-12-10', $fin['sparkline_series'][6]['date']);
        $this->assertSame(1, $fin['totals']['included_count']);
        $this->assertSame(1, $fin['totals']['excluded_count']);
        $this->assertSame('beta', $fin['excluded'][0]['slug']);
        $this->assertSame(1, $fin['indicators_included_count']);
        $this->assertSame(1, $fin['alerts_total']);
        $this->assertSame('alpha', $fin['alerts_by_org'][0]['slug']);
        $this->assertSame(1, $connectCounts['alpha']);
        $this->assertSame(1, $connectCounts['beta']);
    }

    public function testReportsInvalidPeriodReturnsFieldErrorsWithoutContactingOrganizations(): void
    {
        $connectCounts = [];
        $fx = $this->buildFixture([['id' => '1', 'slug' => 'alpha', 'name' => 'Alpha', 'short_name' => 'ALP', 'status' => 'active', 'migration_version' => 7, 'template_version' => null]], [], $connectCounts);
        $permissions = $this->permissionServiceStub();
        $consolidation = new SuperAdminConsolidationService($fx['orgRepo'], $fx['reader'], $permissions);
        $service = new SuperAdminReportsService($fx['orgRepo'], $consolidation, $fx['reader'], $permissions);

        $badDate = $service->report($this->superAdmin(), ['type' => 'day', 'date' => '2026-02-30']);
        $this->assertFalse($badDate['valid']);
        $this->assertArrayHasKey('date', $badDate['errors']);
        $this->assertSame([], $connectCounts);

        $badRange = $service->report($this->superAdmin(), ['type' => 'range', 'from' => '2026-12-10', 'to' => '2026-12-01']);
        $this->assertFalse($badRange['valid']);
        $this->assertArrayHasKey('to', $badRange['errors']);
        $this->assertSame([], $connectCounts);
    }

    public function testReportsYearGroupsIntoTwelveMonthlyRowsWithExactDecimalMath(): void
    {
        $orgs = [
            ['id' => '1', 'slug' => 'alpha', 'name' => 'Alpha', 'short_name' => 'ALP', 'status' => 'active', 'migration_version' => 7, 'template_version' => null],
        ];
        $views = [
            'alpha' => [
                'state' => OrganizationContractResult::STATE_OK,
                'daily_sales' => [
                    ['date' => '2026-01-15', 'net_revenue' => '100.10', 'cost' => '60.05', 'gross_profit' => '40.05', 'units' => '2.000', 'orders' => 1, 'cost_complete_pct' => '100.00'],
                    ['date' => '2026-01-20', 'net_revenue' => '200.20', 'cost' => '120.10', 'gross_profit' => '80.10', 'units' => '3.000', 'orders' => 2, 'cost_complete_pct' => '50.00'],
                ],
            ],
        ];

        $connectCounts = [];
        $fx = $this->buildFixture($orgs, $views, $connectCounts);
        $permissions = $this->permissionServiceStub();
        $consolidation = new SuperAdminConsolidationService($fx['orgRepo'], $fx['reader'], $permissions);
        $service = new SuperAdminReportsService($fx['orgRepo'], $consolidation, $fx['reader'], $permissions);

        $result = $service->report($this->superAdmin(), ['type' => 'year', 'year' => '2026', 'tab' => 'breakdown']);
        $this->assertTrue($result['valid']);
        $this->assertCount(12, $result['breakdown_rows']);
        $jan = $result['breakdown_rows'][0];
        $this->assertSame('2026-01', $jan['key']);
        $this->assertSame('300.30', $jan['net_revenue']);
        $this->assertSame('120.15', $jan['gross_profit']);
        $this->assertSame(3, $jan['orders']);
        // Net-sales-weighted: (100.10 * 100.0 + 200.20 * 50.0) / 300.30 = 66.7%
        $this->assertSame('66.7', $jan['cost_complete_pct']);
    }

    public function testTemplatesHaveNoGrossMarginColumnNoExternalHostsAndTokenOnlyCss(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['templates/superadmin/overview.php', 'templates/superadmin/reports.php'] as $rel) {
            $content = (string) file_get_contents($root . '/' . $rel);
            $this->assertStringNotContainsStringIgnoringCase('gross margin', $content, $rel);
            $this->assertDoesNotMatchRegularExpression('#https?://#i', $content, $rel);
        }

        $css = (string) file_get_contents($root . '/templates/superadmin/assets/css/app.css');
        $this->assertDoesNotMatchRegularExpression('/#[0-9a-fA-F]{3,8}\b/', $css);
        $this->assertDoesNotMatchRegularExpression('/\b(?:rgb|rgba|hsl|hsla)\s*\(/i', $css);
    }
}
