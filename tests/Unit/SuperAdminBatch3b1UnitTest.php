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
use Gfh\Core\Repository\SuperAdminOrganizationRepository;
use Gfh\Core\Security\SecretBox;
use Gfh\Core\Service\OrganizationContractReader;
use Gfh\Core\Service\OrganizationContractResult;
use Gfh\Core\Service\OrganizationReaderFactory;
use Gfh\Core\Service\PermissionService;
use Gfh\Core\Service\SuperAdminConsolidationService;
use Gfh\Core\Support\Logger;
use Gfh\Core\Support\SuperAdminPeriod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Batch SA.3b-1 unit tests (no database, no SQLite — stubs only):
 * - SuperAdminPeriod: Asia/Manila boundaries (16:30 UTC -> next Manila day), Today / MTD / Last 30 days,
 *   day / month / year / range edges, equal-length prior periods, and field errors for invalid input.
 * - OrganizationContractReader::dailySales(): parameterized date range, memoization, single contact, states.
 * - SuperAdminConsolidationService: exact decimal string aggregation (no floats), net-sales-weighted
 *   cost completeness, "No sales in period", prior-period comparison & variance, excluded orgs,
 *   all-down clean empty result, and service-level permission guard.
 */
final class SuperAdminBatch3b1UnitTest extends TestCase
{
    private string $logFile = '';

    protected function setUp(): void
    {
        $this->logFile = sys_get_temp_dir() . '/gfh-sa3b1-unit-' . bin2hex(random_bytes(4)) . '.log';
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

    /**
     * @param array<string, list<array<string, mixed>>> $dailySalesByOrg
     * @param array<string, string> $statesByOrg
     * @param array<string, int> $connectCounts
     * @param list<string> $recordedSql
     */
    private function buildReader(
        array $dailySalesByOrg,
        array $statesByOrg,
        array &$connectCounts,
        array &$recordedSql,
    ): OrganizationContractReader {
        $appKey = 'base64:' . base64_encode(random_bytes(32));
        $encodedBySlug = [];
        foreach (array_keys($statesByOrg) as $slug) {
            if ($statesByOrg[$slug] === OrganizationContractResult::STATE_NOT_CONNECTED) {
                $encodedBySlug[$slug] = null;
            } else {
                $encodedBySlug[$slug] = OrganizationReaderFactory::encodeCiphertext(
                    SecretBox::fromEncodedKey($appKey)->encrypt(
                        sprintf('postgresql://gfh_reader:%s@db.%s.internal:5432/org_db?sslmode=require', 'SecretPass_' . $slug, $slug),
                    ),
                );
            }
        }

        $coreStmt = $this->createStub(\PDOStatement::class);
        $currentSlug = '';
        $coreStmt->method('execute')->willReturnCallback(static function (array $params) use (&$currentSlug): bool {
            $currentSlug = (string) ($params['slug'] ?? '');

            return true;
        });
        $coreStmt->method('fetch')->willReturnCallback(static function () use (&$currentSlug, $encodedBySlug): array|false {
            if (!array_key_exists($currentSlug, $encodedBySlug)) {
                return false;
            }

            return [
                'id' => '00000000-0000-4000-8000-000000000001',
                'slug' => $currentSlug,
                'reader_connection_encrypted' => $encodedBySlug[$currentSlug],
            ];
        });
        $corePdo = $this->createStub(\PDO::class);
        $corePdo->method('prepare')->willReturn($coreStmt);

        $logger = new Logger($this->logFile, 'debug');
        $factory = new OrganizationReaderFactory(
            new OrganizationReaderRepository($corePdo),
            new Config(['APP_ENV' => 'testing', 'APP_KEY' => $appKey]),
            $logger,
            function (ConnectionString $connection, string $slug) use ($statesByOrg, $dailySalesByOrg, &$connectCounts, &$recordedSql): \PDO {
                $connectCounts[$slug] = ($connectCounts[$slug] ?? 0) + 1;
                $state = $statesByOrg[$slug] ?? OrganizationContractResult::STATE_OK;

                if ($state === OrganizationContractResult::STATE_UNREACHABLE) {
                    throw new \PDOException('SQLSTATE[08006] pgsql:host=' . $connection->host . ';password=' . $connection->password);
                }

                $pdo = $this->createStub(\PDO::class);
                $pdo->method('prepare')->willReturnCallback(function (string $sql) use ($slug, $state, $dailySalesByOrg, &$recordedSql): \PDOStatement {
                    $recordedSql[] = $slug . ': ' . $sql;
                    $boundFrom = '';
                    $boundTo = '';

                    $stmt = $this->createStub(\PDOStatement::class);
                    $stmt->method('execute')->willReturnCallback(static function (?array $params = null) use (&$boundFrom, &$boundTo): bool {
                        $boundFrom = (string) ($params['from'] ?? '');
                        $boundTo = (string) ($params['to'] ?? '');

                        return true;
                    });

                    if (str_contains($sql, 'org_contract.contract_info')) {
                        $stmt->method('fetch')->willReturn([
                            'contract_version' => $state === OrganizationContractResult::STATE_CONTRACT_MISMATCH ? 2 : 1,
                            'as_of' => '2026-12-10T04:00:00+00:00',
                            'org_migration_version' => 7,
                        ]);
                    } elseif (str_contains($sql, 'org_contract.daily_sales')) {
                        $stmt->method('fetchAll')->willReturnCallback(static function () use ($dailySalesByOrg, $slug, &$boundFrom, &$boundTo): array {
                            $rows = $dailySalesByOrg[$slug] ?? [];
                            if ($boundFrom === '' || $boundTo === '') {
                                return $rows;
                            }

                            return array_values(array_filter(
                                $rows,
                                static fn (array $row): bool => ($row['date'] ?? '') >= $boundFrom && ($row['date'] ?? '') <= $boundTo,
                            ));
                        });
                    } else {
                        $stmt->method('fetchAll')->willReturn([]);
                    }

                    return $stmt;
                });

                return $pdo;
            },
        );

        return new OrganizationContractReader($factory, $logger);
    }

    /**
     * @param list<array{id: string, slug: string, name: string, short_name: string}> $orgs
     */
    private function buildOrgRepo(array $orgs): SuperAdminOrganizationRepository
    {
        $corePdo = $this->createStub(\PDO::class);
        $corePdo->method('prepare')->willReturnCallback(function (string $sql) use ($orgs): \PDOStatement {
            $stmt = $this->createStub(\PDOStatement::class);
            $stmt->method('execute')->willReturn(true);
            if (str_contains($sql, 'FROM organization_features')) {
                $stmt->method('fetchAll')->willReturn([]);
            } else {
                $stmt->method('fetchAll')->willReturn(array_map(static fn (array $org): array => $org + [
                    'status' => 'active',
                    'migration_version' => 7,
                    'template_version' => 'v1.0.0',
                    'branding' => '{}',
                    'created_at' => '2026-11-01T00:00:00+00:00',
                    'updated_at' => '2026-11-01T00:00:00+00:00',
                ], $orgs));
            }

            return $stmt;
        });

        return new SuperAdminOrganizationRepository($corePdo);
    }

    // ------------------------------------------------------------------ 1. Period helper (Asia/Manila & validation)

    public function testPeriodBoundariesUseAsiaManilaSoSixteenThirtyUtcIsNextManilaDay(): void
    {
        $utcBeforeMidnightManila = new \DateTimeImmutable('2026-11-26 15:59:59', new \DateTimeZone('UTC'));
        $utcAfterMidnightManila = new \DateTimeImmutable('2026-11-26 16:30:00', new \DateTimeZone('UTC'));

        $this->assertSame('2026-11-26', SuperAdminPeriod::manilaDate($utcBeforeMidnightManila));
        $this->assertSame('2026-11-27', SuperAdminPeriod::manilaDate($utcAfterMidnightManila));
        $this->assertSame('2026-11-27', SuperAdminPeriod::manilaDate('2026-11-26T16:30:00+00:00'));

        $todayBefore = SuperAdminPeriod::preset('today', $utcBeforeMidnightManila);
        $todayAfter = SuperAdminPeriod::preset('today', $utcAfterMidnightManila);

        $this->assertTrue($todayBefore->isValid());
        $this->assertSame('2026-11-26', $todayBefore->from);
        $this->assertSame('2026-11-26', $todayBefore->to);
        $this->assertSame('2026-11-25', $todayBefore->priorFrom);
        $this->assertSame('2026-11-25', $todayBefore->priorTo);
        $this->assertSame(1, $todayBefore->days);

        $this->assertTrue($todayAfter->isValid());
        $this->assertSame('2026-11-27', $todayAfter->from);
        $this->assertSame('2026-11-27', $todayAfter->to);
        $this->assertSame('2026-11-26', $todayAfter->priorFrom);
        $this->assertSame('2026-11-26', $todayAfter->priorTo);

        $defaultDay = SuperAdminPeriod::day(null, $utcAfterMidnightManila);
        $this->assertSame('2026-11-27', $defaultDay->from);
        $this->assertSame('2026-11-27', $defaultDay->to);
    }

    public function testPeriodPresetsAndMonthYearEdgesComputeExactPriorPeriods(): void
    {
        $now = new \DateTimeImmutable('2026-12-10 09:00:00', new \DateTimeZone('Asia/Manila'));

        // Month to date: Dec 1..Dec 10 (10 days) -> prior Nov 21..Nov 30 (10 days).
        $mtd = SuperAdminPeriod::preset('month_to_date', $now);
        $this->assertTrue($mtd->isValid());
        $this->assertSame('2026-12-01', $mtd->from);
        $this->assertSame('2026-12-10', $mtd->to);
        $this->assertSame(10, $mtd->days);
        $this->assertSame('2026-11-21', $mtd->priorFrom);
        $this->assertSame('2026-11-30', $mtd->priorTo);
        $this->assertCount(10, $mtd->dates());
        $this->assertCount(10, $mtd->priorDates());

        // Last 30 days: Nov 11..Dec 10 (30 days) -> prior Oct 12..Nov 10 (30 days).
        $last30 = SuperAdminPeriod::preset('last_30_days', $now);
        $this->assertTrue($last30->isValid());
        $this->assertSame('2026-11-11', $last30->from);
        $this->assertSame('2026-12-10', $last30->to);
        $this->assertSame(30, $last30->days);
        $this->assertSame('2026-10-12', $last30->priorFrom);
        $this->assertSame('2026-11-10', $last30->priorTo);

        // Leap year February 2024: 29 days -> prior Jan 3..Jan 31 (29 days).
        $leapFeb = SuperAdminPeriod::month('2024-02');
        $this->assertTrue($leapFeb->isValid());
        $this->assertSame('2024-02-01', $leapFeb->from);
        $this->assertSame('2024-02-29', $leapFeb->to);
        $this->assertSame(29, $leapFeb->days);
        $this->assertSame('2024-01-03', $leapFeb->priorFrom);
        $this->assertSame('2024-01-31', $leapFeb->priorTo);

        // Non-leap February 2026: 28 days -> prior Jan 4..Jan 31 (28 days).
        $nonLeapFeb = SuperAdminPeriod::month('2026-02');
        $this->assertSame('2026-02-01', $nonLeapFeb->from);
        $this->assertSame('2026-02-28', $nonLeapFeb->to);
        $this->assertSame(28, $nonLeapFeb->days);
        $this->assertSame('2026-01-04', $nonLeapFeb->priorFrom);
        $this->assertSame('2026-01-31', $nonLeapFeb->priorTo);

        // Year 2026: 365 days -> prior 2025-01-01..2025-12-31.
        $year2026 = SuperAdminPeriod::year('2026');
        $this->assertTrue($year2026->isValid());
        $this->assertSame('2026-01-01', $year2026->from);
        $this->assertSame('2026-12-31', $year2026->to);
        $this->assertSame(365, $year2026->days);
        $this->assertSame('2025-01-01', $year2026->priorFrom);
        $this->assertSame('2025-12-31', $year2026->priorTo);

        // Leap year 2024: 366 days -> prior 2023-01-01..2023-12-31 is 365 days, so 366 days ending 2023-12-31 starts 2022-12-31.
        $leapYear = SuperAdminPeriod::year('2024');
        $this->assertSame(366, $leapYear->days);
        $this->assertSame('2022-12-31', $leapYear->priorFrom);
        $this->assertSame('2023-12-31', $leapYear->priorTo);
    }

    /** @return array<string, array{callable(): SuperAdminPeriod, string}> */
    public static function invalidPeriodCases(): array
    {
        return [
            'nonexistent feb 30' => [static fn (): SuperAdminPeriod => SuperAdminPeriod::day('2026-02-30'), 'date'],
            'non-leap feb 29' => [static fn (): SuperAdminPeriod => SuperAdminPeriod::day('2026-02-29'), 'date'],
            'bad day text' => [static fn (): SuperAdminPeriod => SuperAdminPeriod::day('not-a-date'), 'date'],
            'month 13' => [static fn (): SuperAdminPeriod => SuperAdminPeriod::month('2026-13'), 'month'],
            'month 00' => [static fn (): SuperAdminPeriod => SuperAdminPeriod::month('2026-00'), 'month'],
            'year two digits' => [static fn (): SuperAdminPeriod => SuperAdminPeriod::year('26'), 'year'],
            'year out of range' => [static fn (): SuperAdminPeriod => SuperAdminPeriod::year('1800'), 'year'],
            'unknown preset' => [static fn (): SuperAdminPeriod => SuperAdminPeriod::preset('last_year'), 'period'],
            'range end before start' => [static fn (): SuperAdminPeriod => SuperAdminPeriod::range('2026-12-10', '2026-12-01'), 'to'],
            'range missing from' => [static fn (): SuperAdminPeriod => SuperAdminPeriod::range('', '2026-12-10'), 'from'],
            'unknown resolve type' => [static fn (): SuperAdminPeriod => SuperAdminPeriod::resolve('quarter', []), 'period'],
        ];
    }

    #[DataProvider('invalidPeriodCases')]
    public function testInvalidPeriodInputsProduceFieldErrorsInsteadOfExceptions(callable $makePeriod, string $expectedField): void
    {
        $period = $makePeriod();

        $this->assertFalse($period->isValid());
        $this->assertArrayHasKey($expectedField, $period->errors);
        $this->assertNotSame('', $period->errors[$expectedField]);
        $this->assertSame([], $period->dates());
    }

    // ------------------------------------------------------------------ 2. Consolidation math, weighted completeness, no sales, prior comparison

    public function testConsolidationComputesExactDecimalTotalsWeightedCompletenessAndPriorComparison(): void
    {
        if (!extension_loaded('sodium')) {
            $this->markTestSkipped('The sodium extension is not enabled.');
        }

        // Current period: 2026-12-01..2026-12-02 (2 days) -> Prior: 2026-11-29..2026-11-30 (2 days).
        $period = SuperAdminPeriod::range('2026-12-01', '2026-12-02');
        $this->assertTrue($period->isValid());

        $orgs = [
            ['id' => '00000000-0000-4000-8000-000000000001', 'slug' => 'alpha', 'name' => 'Alpha Co', 'short_name' => 'ALP'],
            ['id' => '00000000-0000-4000-8000-000000000002', 'slug' => 'beta', 'name' => 'Beta Co', 'short_name' => 'BET'],
            ['id' => '00000000-0000-4000-8000-000000000003', 'slug' => 'gamma', 'name' => 'Gamma Co', 'short_name' => 'GAM'],
        ];

        $dailySalesByOrg = [
            // Alpha: 100.0% cost complete across 2 days.
            // Current: net = 1000.00, cost = 600.00, profit = 400.00, units = 10.500, orders = 4
            // Prior: net = 800.00, cost = 500.00, profit = 300.00, units = 8.000, orders = 3, pct = 100.0
            'alpha' => [
                ['date' => '2026-11-29', 'net_revenue' => '500.00', 'cost' => '310.00', 'gross_profit' => '190.00', 'units' => '5.000', 'orders' => 2, 'cost_complete_pct' => '100.0'],
                ['date' => '2026-11-30', 'net_revenue' => '300.00', 'cost' => '190.00', 'gross_profit' => '110.00', 'units' => '3.000', 'orders' => 1, 'cost_complete_pct' => '100.0'],
                ['date' => '2026-12-01', 'net_revenue' => '600.00', 'cost' => '360.00', 'gross_profit' => '240.00', 'units' => '6.250', 'orders' => 2, 'cost_complete_pct' => '100.0'],
                ['date' => '2026-12-02', 'net_revenue' => '400.00', 'cost' => '240.00', 'gross_profit' => '160.00', 'units' => '4.250', 'orders' => 2, 'cost_complete_pct' => '100.0'],
            ],
            // Beta: partial cost completeness (Day 1: 500.00 at 40.0% = 200 costed, Day 2: no sales).
            // Current: net = 500.00, cost = 150.00, profit = 50.00, units = 2.000, orders = 1, pct = 40.0
            // Prior: net = 200.00, cost = 100.00, profit = 100.00, units = 2.000, orders = 1, pct = 50.0
            'beta' => [
                ['date' => '2026-11-29', 'net_revenue' => '200.00', 'cost' => '100.00', 'gross_profit' => '100.00', 'units' => '2.000', 'orders' => 1, 'cost_complete_pct' => '50.0'],
                ['date' => '2026-12-01', 'net_revenue' => '500.00', 'cost' => '150.00', 'gross_profit' => '50.00', 'units' => '2.000', 'orders' => 1, 'cost_complete_pct' => '40.0'],
            ],
            // Gamma: no sales in either period.
            'gamma' => [],
        ];

        $statesByOrg = [
            'alpha' => OrganizationContractResult::STATE_OK,
            'beta' => OrganizationContractResult::STATE_OK,
            'gamma' => OrganizationContractResult::STATE_OK,
        ];

        $connectCounts = [];
        $recordedSql = [];
        $reader = $this->buildReader($dailySalesByOrg, $statesByOrg, $connectCounts, $recordedSql);

        $service = new SuperAdminConsolidationService(
            $this->buildOrgRepo($orgs),
            $reader,
            $this->permissionServiceStub(),
        );

        $sa = new StaffUser('00000000-0000-4000-8000-000000000099', 'Super', 'sa@example.test', 'super_admin', 'active');
        $result = $service->consolidate($sa, $period);

        $this->assertTrue($result['valid']);
        $this->assertSame([], $result['errors']);
        $this->assertSame([], $result['excluded']);

        // Totals: net = 1500.00, cost = 750.00, profit = 450.00, units = 12.500, orders = 5
        // Weighted completeness: (1000 * 100.0 + 500 * 40.0) / 1500 = 80.0
        $totals = $result['totals'];
        $this->assertSame(3, $totals['included_count']);
        $this->assertSame(0, $totals['excluded_count']);
        $this->assertTrue($totals['has_sales']);
        $this->assertSame('1500.00', $totals['net_revenue']);
        $this->assertSame('750.00', $totals['cost']);
        $this->assertSame('450.00', $totals['gross_profit']);
        $this->assertSame('12.500', $totals['units']);
        $this->assertSame(5, $totals['orders']);
        $this->assertSame('80.0', $totals['cost_complete_pct']);
        $this->assertSame('weighted by net sales', $totals['cost_complete_basis']);
        $this->assertStringContainsString('weighted by net sales', $totals['cost_complete_display']);

        // Prior totals: net = 1000.00, cost = 600.00, profit = 400.00, units = 10.000, orders = 4
        // Prior weighted completeness: (800 * 100.0 + 200 * 50.0) / 1000 = 90.0
        $this->assertSame('1000.00', $totals['prior']['net_revenue']);
        $this->assertSame('600.00', $totals['prior']['cost']);
        $this->assertSame('400.00', $totals['prior']['gross_profit']);
        $this->assertSame('10.000', $totals['prior']['units']);
        $this->assertSame(4, $totals['prior']['orders']);
        $this->assertSame('90.0', $totals['prior']['cost_complete_pct']);

        // Comparison & variance:
        // net: +500.00 (+50.0%), profit: +50.00 (+12.5%), cost: +150.00 (+25.0%), units: +2.500 (+25.0%), orders: +1 (+25.0%), completeness: -10.0 pp
        $cmp = $totals['comparison'];
        $this->assertSame('500.00', $cmp['net_revenue_delta']);
        $this->assertSame('50.0', $cmp['net_revenue_pct_change']);
        $this->assertSame('150.00', $cmp['cost_delta']);
        $this->assertSame('25.0', $cmp['cost_pct_change']);
        $this->assertSame('50.00', $cmp['gross_profit_delta']);
        $this->assertSame('12.5', $cmp['gross_profit_pct_change']);
        $this->assertSame('2.500', $cmp['units_delta']);
        $this->assertSame('25.0', $cmp['units_pct_change']);
        $this->assertSame(1, $cmp['orders_delta']);
        $this->assertSame('25.0', $cmp['orders_pct_change']);
        $this->assertSame('-10.0', $cmp['cost_complete_delta_pp']);

        // Per-org figures: Gamma has no sales -> "No sales in period", null gross_profit and null cost_complete_pct (never 0% or 0.00 profit).
        $this->assertCount(3, $result['organizations']);
        $alpha = $result['organizations'][0];
        $beta = $result['organizations'][1];
        $gamma = $result['organizations'][2];

        $this->assertSame('1000.00', $alpha['net_revenue']);
        $this->assertSame('100.0', $alpha['cost_complete_pct']);
        $this->assertSame('66.7', $alpha['sales_share_pct']);

        $this->assertSame('500.00', $beta['net_revenue']);
        $this->assertSame('40.0', $beta['cost_complete_pct']);
        $this->assertSame('33.3', $beta['sales_share_pct']);

        $this->assertFalse($gamma['has_sales']);
        $this->assertSame('0.00', $gamma['net_revenue']);
        $this->assertNull($gamma['gross_profit']);
        $this->assertSame('No sales in period', $gamma['gross_profit_display']);
        $this->assertNull($gamma['cost_complete_pct']);
        $this->assertSame('No sales in period', $gamma['cost_complete_display']);
        $this->assertSame('0.0', $gamma['sales_share_pct']);

        // Per-day series:
        // Dec 1: Alpha 600 (100%) + Beta 500 (40%) = 1100.00, weighted pct = (600*100 + 500*40)/1100 = 80000/1100 = 72.727... -> 72.7
        // Dec 2: Alpha 400 (100%) = 400.00, 100.0%
        $this->assertCount(2, $result['series']);
        $this->assertSame('2026-12-01', $result['series'][0]['date']);
        $this->assertSame('1100.00', $result['series'][0]['net_revenue']);
        $this->assertSame('290.00', $result['series'][0]['gross_profit']);
        $this->assertSame('72.7', $result['series'][0]['cost_complete_pct']);

        $this->assertSame('2026-12-02', $result['series'][1]['date']);
        $this->assertSame('400.00', $result['series'][1]['net_revenue']);
        $this->assertSame('100.0', $result['series'][1]['cost_complete_pct']);

        // Assert zero PHP floats anywhere in the entire result structure.
        $this->assertNoFloatsAnywhere($result);

        // Assert each organization was contacted at most once and only SELECT on org_contract.* ran.
        $this->assertSame(['alpha' => 1, 'beta' => 1, 'gamma' => 1], $connectCounts);
        foreach ($recordedSql as $sql) {
            $this->assertDoesNotMatchRegularExpression('/\b(INSERT|UPDATE|DELETE|DROP|ALTER|TRUNCATE|CREATE)\b/i', $sql);
            $this->assertStringContainsString('org_contract.', $sql);
        }
    }

    // ------------------------------------------------------------------ 3. Failure handling, all-down, and permissions

    public function testExcludesUnreachableNotConnectedAndContractMismatchOrgsAndHandlesAllDownCleanly(): void
    {
        if (!extension_loaded('sodium')) {
            $this->markTestSkipped('The sodium extension is not enabled.');
        }

        $period = SuperAdminPeriod::day('2026-12-10');
        $orgs = [
            ['id' => '00000000-0000-4000-8000-000000000001', 'slug' => 'down-org', 'name' => 'Down Org', 'short_name' => 'DWN'],
            ['id' => '00000000-0000-4000-8000-000000000002', 'slug' => 'none-org', 'name' => 'None Org', 'short_name' => 'NON'],
            ['id' => '00000000-0000-4000-8000-000000000003', 'slug' => 'mm-org', 'name' => 'Mismatch Org', 'short_name' => 'MM'],
        ];

        $statesByOrg = [
            'down-org' => OrganizationContractResult::STATE_UNREACHABLE,
            'none-org' => OrganizationContractResult::STATE_NOT_CONNECTED,
            'mm-org' => OrganizationContractResult::STATE_CONTRACT_MISMATCH,
        ];

        $connectCounts = [];
        $recordedSql = [];
        $reader = $this->buildReader([], $statesByOrg, $connectCounts, $recordedSql);
        $service = new SuperAdminConsolidationService(
            $this->buildOrgRepo($orgs),
            $reader,
            $this->permissionServiceStub(),
        );

        $gv = new StaffUser('00000000-0000-4000-8000-000000000088', 'Viewer', 'gv@example.test', 'group_viewer', 'active');
        $result = $service->consolidate($gv, $period);

        $this->assertTrue($result['valid']);
        $this->assertSame(0, $result['totals']['included_count']);
        $this->assertSame(3, $result['totals']['excluded_count']);
        $this->assertFalse($result['totals']['has_sales']);
        $this->assertSame('0.00', $result['totals']['net_revenue']);
        $this->assertNull($result['totals']['gross_profit']);
        $this->assertSame('No sales in period', $result['totals']['gross_profit_display']);
        $this->assertNull($result['totals']['cost_complete_pct']);
        $this->assertSame('No sales in period', $result['totals']['cost_complete_display']);

        $this->assertSame([], $result['organizations']);
        $this->assertCount(3, $result['excluded']);
        $this->assertSame('unreachable', $result['excluded'][0]['state']);
        $this->assertSame('not_connected', $result['excluded'][1]['state']);
        $this->assertSame('contract_mismatch', $result['excluded'][2]['state']);

        // Series still has the day with "No sales in period".
        $this->assertCount(1, $result['series']);
        $this->assertFalse($result['series'][0]['has_sales']);
        $this->assertNull($result['series'][0]['gross_profit']);
        $this->assertSame('No sales in period', $result['series'][0]['gross_profit_display']);

        // Unreachable & mismatch contacted at most once; not_connected 0 times.
        $this->assertSame(1, $connectCounts['down-org'] ?? 0);
        $this->assertSame(0, $connectCounts['none-org'] ?? 0);
        $this->assertSame(1, $connectCounts['mm-org'] ?? 0);
    }

    public function testServiceRefusesUnauthorizedActorsAndInvalidPeriodsBeforeContactingAnyOrg(): void
    {
        $connectCounts = [];
        $recordedSql = [];
        $reader = $this->buildReader([], ['alpha' => OrganizationContractResult::STATE_OK], $connectCounts, $recordedSql);
        $service = new SuperAdminConsolidationService(
            $this->buildOrgRepo([['id' => '00000000-0000-4000-8000-000000000001', 'slug' => 'alpha', 'name' => 'Alpha', 'short_name' => 'ALP']]),
            $reader,
            $this->permissionServiceStub(),
        );

        $blocked = [
            new StaffUser('00000000-0000-4000-8000-000000000010', 'Org Admin', 'org@example.test', null, 'active'),
            new StaffUser('00000000-0000-4000-8000-000000000011', 'Inactive SA', 'off@example.test', 'super_admin', 'inactive'),
            new StaffUser('00000000-0000-4000-8000-000000000012', 'Pending GV', 'pend@example.test', 'group_viewer', 'pending'),
        ];

        $period = SuperAdminPeriod::day('2026-12-10');
        foreach ($blocked as $actor) {
            try {
                $service->consolidate($actor, $period);
                $this->fail('Expected 403 for ' . $actor->email);
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->status());
            }
        }

        // Invalid period for authorized actor returns field errors without contacting any org.
        $sa = new StaffUser('00000000-0000-4000-8000-000000000001', 'Super', 'sa@example.test', 'super_admin', 'active');
        $invalidResult = $service->consolidate($sa, SuperAdminPeriod::day('2026-02-30'));
        $this->assertFalse($invalidResult['valid']);
        $this->assertArrayHasKey('date', $invalidResult['errors']);
        $this->assertSame([], $connectCounts);
    }

    public function testDailySalesRejectsInvalidDateParameters(): void
    {
        $connectCounts = [];
        $recordedSql = [];
        $reader = $this->buildReader([], ['alpha' => OrganizationContractResult::STATE_OK], $connectCounts, $recordedSql);

        $this->expectException(\InvalidArgumentException::class);
        $reader->dailySales('alpha', '2026-12-10', '2026-12-01');
    }

    private function assertNoFloatsAnywhere(mixed $value, string $path = 'root'): void
    {
        $this->assertIsNotFloat($value, 'Found PHP float at ' . $path);
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $this->assertNoFloatsAnywhere($item, $path . '.' . (string) $key);
            }
        }
    }
}
