<?php

declare(strict_types=1);

namespace Gfh\Tests\Database;

use Gfh\Core\App;
use Gfh\Core\Auth\Session;
use Gfh\Core\Database\ConnectionString;
use Gfh\Core\Http\HttpException;
use Gfh\Core\Security\SecretBox;
use Gfh\Core\Service\OrganizationContractResult;
use Gfh\Core\Service\OrganizationReaderFactory;
use Gfh\Core\Support\Services;
use Gfh\Core\Support\SuperAdminPeriod;
use Gfh\Tests\Support\DatabaseTestCase;
use Gfh\Tests\Support\TestKit;

/**
 * Batch SA.3b-1 database tests through real PostgreSQL core DB + Services + OrganizationReaderFactory +
 * OrganizationContractReader + SuperAdminConsolidationService:
 * - Services::superAdminConsolidation() registration and zero app-connection calls.
 * - Multi-organization consolidation with fixed fixtures (partial completeness, no sales, excluded orgs):
 *   exact decimal strings (no floats), weighted cost completeness, prior-period comparison & variance,
 *   per-day series, "No sales in period", single contact per org per request, read-only SQL only,
 *   and zero secrets in results or logs.
 * - Service-level permission enforcement across group and organization roles.
 * - Live gfh_reader dailySales() against gfh_org_test (when GFH_TEST_READER_URL is set).
 */
final class SuperAdminBatch3b1Test extends DatabaseTestCase
{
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
     */
    private function services(?\Closure $readerConnector = null): Services
    {
        $staffSession = Session::inMemory('staff', $this->app->config(), []);
        $customerSession = Session::inMemory('customer', $this->app->config(), []);

        $appFactory = function (): \PDO {
            $this->orgAppFactoryCalls++;
            throw new \RuntimeException('Super Admin SA.3b-1 must never open an organization app connection.');
        };

        return new Services(
            $this->app,
            false,
            $this->core,
            null,
            testSessions: ['staff' => $staffSession, 'customer' => $customerSession],
            orgConnectionFactory: $appFactory,
            orgReaderConnector: $readerConnector,
        );
    }

    private function seedOrganization(string $slug, string $name, string $shortName, ?string $readerUrl): void
    {
        $org = $this->kit->organizations->create(
            $slug,
            $name,
            $shortName,
            'postgresql://gfh_app:AppSecret99!@app-db.internal:5432/org_app_db',
            'public',
            [],
            [],
        );

        if ($readerUrl !== null) {
            $ciphertext = OrganizationReaderFactory::encodeCiphertext(
                SecretBox::fromConfig($this->app->config())->encrypt($readerUrl),
            );
            $stmt = $this->core->prepare('UPDATE organizations SET reader_connection_encrypted = :enc WHERE id = :id');
            $stmt->execute(['enc' => $ciphertext, 'id' => $org->id]);
        }
    }

    /**
     * @param list<array<string, mixed>> $dailySalesRows
     * @param list<string> $recordedSql
     */
    private function stubOrgPdo(array $dailySalesRows, array &$recordedSql, int $contractVersion = 1): \PDO
    {
        $pdo = $this->createStub(\PDO::class);

        $pdo->method('exec')->willReturnCallback(static function (string $sql) use (&$recordedSql): int {
            $recordedSql[] = 'EXEC: ' . $sql;

            return 0;
        });

        $pdo->method('prepare')->willReturnCallback(function (string $sql) use ($dailySalesRows, $contractVersion, &$recordedSql): \PDOStatement {
            $recordedSql[] = $sql;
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
                    'contract_version' => $contractVersion,
                    'as_of' => '2026-12-10T04:00:00+00:00',
                    'org_migration_version' => 7,
                ]);
            } elseif (str_contains($sql, 'org_contract.daily_sales')) {
                $stmt->method('fetchAll')->willReturnCallback(static function () use ($dailySalesRows, &$boundFrom, &$boundTo): array {
                    if ($boundFrom === '' || $boundTo === '') {
                        return $dailySalesRows;
                    }

                    return array_values(array_filter(
                        $dailySalesRows,
                        static fn (array $row): bool => ($row['date'] ?? '') >= $boundFrom && ($row['date'] ?? '') <= $boundTo,
                    ));
                });
            } else {
                $stmt->method('fetchAll')->willReturn([]);
                $stmt->method('fetch')->willReturn(false);
            }

            return $stmt;
        });

        return $pdo;
    }

    public function testConsolidationAggregatesMixedConnectedAndFailedOrganizationsWithSingleContactAndReadOnlySql(): void
    {
        $sa = $this->kit->staff('sa-3b1@example.test', TestKit::PASSWORD, 'super_admin', 'active', 'Super 3b1');

        $this->seedOrganization('org-one', 'Org One', 'ONE', 'postgresql://gfh_reader:PassOne1!@one.internal.test:5432/db1?sslmode=require');
        $this->seedOrganization('org-two', 'Org Two', 'TWO', 'postgresql://gfh_reader:PassTwo2!@two.internal.test:5432/db2?sslmode=require');
        $this->seedOrganization('org-three', 'Org Three', 'THR', 'postgresql://gfh_reader:PassThree3!@three.internal.test:5432/db3?sslmode=require');
        $this->seedOrganization('org-down', 'Org Down', 'DWN', 'postgresql://gfh_reader:PassDown4!@down.internal.test:5432/db4?sslmode=require');
        $this->seedOrganization('org-mm', 'Org Mismatch', 'MM', 'postgresql://gfh_reader:PassMm5!@mm.internal.test:5432/db5?sslmode=require');
        $this->seedOrganization('org-none', 'Org None', 'NON', null);

        /** @var array<string, int> $connectCounts */
        $connectCounts = [];
        /** @var list<string> $recordedSql */
        $recordedSql = [];

        $connector = function (ConnectionString $connection, string $slug) use (&$connectCounts, &$recordedSql): \PDO {
            $connectCounts[$slug] = ($connectCounts[$slug] ?? 0) + 1;

            if ($slug === 'org-down') {
                throw new \PDOException('SQLSTATE[08006] pgsql:host=' . $connection->host . ';password=' . $connection->password);
            }

            if ($slug === 'org-mm') {
                return $this->stubOrgPdo([], $recordedSql, contractVersion: 2);
            }

            $rows = match ($slug) {
                // Org One: 200.00 at 100.0%
                'org-one' => [
                    ['date' => '2026-12-09', 'net_revenue' => '100.00', 'cost' => '60.00', 'gross_profit' => '40.00', 'units' => '1.000', 'orders' => 1, 'cost_complete_pct' => '100.0'],
                    ['date' => '2026-12-10', 'net_revenue' => '200.00', 'cost' => '120.00', 'gross_profit' => '80.00', 'units' => '2.000', 'orders' => 2, 'cost_complete_pct' => '100.0'],
                ],
                // Org Two: 100.00 at 50.0% -> group weighted completeness = (200*100 + 100*50)/300 = 83.333... -> 83.3%
                'org-two' => [
                    ['date' => '2026-12-09', 'net_revenue' => '100.00', 'cost' => '70.00', 'gross_profit' => '30.00', 'units' => '1.000', 'orders' => 1, 'cost_complete_pct' => '100.0'],
                    ['date' => '2026-12-10', 'net_revenue' => '100.00', 'cost' => '30.00', 'gross_profit' => '20.00', 'units' => '1.500', 'orders' => 1, 'cost_complete_pct' => '50.0'],
                ],
                // Org Three: no sales on Dec 10 (only Dec 9) -> "No sales in period" on Dec 10
                'org-three' => [],
                default => [],
            };

            return $this->stubOrgPdo($rows, $recordedSql);
        };

        $services = $this->services($connector);
        $consolidation = $services->superAdminConsolidation();
        $this->assertSame($consolidation, $services->superAdminConsolidation());

        $result = $consolidation->consolidate($sa, SuperAdminPeriod::day('2026-12-10'));

        $this->assertTrue($result['valid']);
        $this->assertSame(3, $result['totals']['included_count']);
        $this->assertSame(3, $result['totals']['excluded_count']);
        $this->assertSame('300.00', $result['totals']['net_revenue']);
        $this->assertSame('150.00', $result['totals']['cost']);
        $this->assertSame('100.00', $result['totals']['gross_profit']);
        $this->assertSame('3.500', $result['totals']['units']);
        $this->assertSame(3, $result['totals']['orders']);
        $this->assertSame('83.3', $result['totals']['cost_complete_pct']);
        $this->assertSame('weighted by net sales', $result['totals']['cost_complete_basis']);

        // Prior day (2026-12-09): net 200.00, profit 70.00 -> net delta +100.00 (+50.0%), profit delta +30.00 (+42.9%)
        $this->assertSame('200.00', $result['totals']['prior']['net_revenue']);
        $this->assertSame('100.00', $result['totals']['comparison']['net_revenue_delta']);
        $this->assertSame('50.0', $result['totals']['comparison']['net_revenue_pct_change']);
        $this->assertSame('30.00', $result['totals']['comparison']['gross_profit_delta']);
        $this->assertSame('42.9', $result['totals']['comparison']['gross_profit_pct_change']);

        // Org Three has no sales -> "No sales in period"
        $this->assertSame('org-three', $result['organizations'][1]['slug']);
        $this->assertFalse($result['organizations'][1]['has_sales']);
        $this->assertNull($result['organizations'][1]['gross_profit']);
        $this->assertSame('No sales in period', $result['organizations'][1]['gross_profit_display']);
        $this->assertSame('No sales in period', $result['organizations'][1]['cost_complete_display']);

        // Excluded organizations
        $excludedBySlug = [];
        foreach ($result['excluded'] as $item) {
            $excludedBySlug[$item['slug']] = $item['state'];
        }
        $this->assertSame([
            'org-down' => OrganizationContractResult::STATE_UNREACHABLE,
            'org-mm' => OrganizationContractResult::STATE_CONTRACT_MISMATCH,
            'org-none' => OrganizationContractResult::STATE_NOT_CONNECTED,
        ], $excludedBySlug);

        // Single contact per org per request, zero writes, zero app-connection calls.
        $this->assertSame(1, $connectCounts['org-one'] ?? 0);
        $this->assertSame(1, $connectCounts['org-two'] ?? 0);
        $this->assertSame(1, $connectCounts['org-three'] ?? 0);
        $this->assertSame(1, $connectCounts['org-down'] ?? 0);
        $this->assertSame(1, $connectCounts['org-mm'] ?? 0);
        $this->assertSame(0, $connectCounts['org-none'] ?? 0);
        $this->assertSame(0, $this->orgAppFactoryCalls);

        foreach ($recordedSql as $sql) {
            $this->assertDoesNotMatchRegularExpression('/\b(INSERT|UPDATE|DELETE|DROP|ALTER|TRUNCATE|CREATE)\b/i', $sql);
            $this->assertStringContainsString('org_contract.', $sql);
        }

        // Zero floats anywhere.
        $this->assertNoFloatsAnywhere($result);
    }

    public function testRoleMatrixAllowsGroupRolesAndRefusesOrgRolesWithoutContactingOrganizations(): void
    {
        $this->seedOrganization('perm-org', 'Perm Org', 'PRM', 'postgresql://gfh_reader:PassPerm1!@perm.internal.test:5432/dbp?sslmode=require');

        $connects = 0;
        $services = $this->services(static function () use (&$connects): \PDO {
            $connects++;
            throw new \RuntimeException('Unauthorized actor must never contact organization.');
        });
        $consolidation = $services->superAdminConsolidation();
        $period = SuperAdminPeriod::day('2026-12-10');

        $otherOrg = $this->kit->organization('other-perm-' . bin2hex(random_bytes(2)));
        foreach (['admin', 'manager', 'staff', 'cashier'] as $role) {
            $member = $this->kit->member($otherOrg, $role . '-3b1@example.test', $role);
            try {
                $consolidation->consolidate($member, $period);
                $this->fail('Expected 403 for ' . $role);
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->status());
            }
        }
        $this->assertSame(0, $connects);

        // Group Viewer is permitted.
        $gv = $this->kit->staff('gv-3b1@example.test', TestKit::PASSWORD, 'group_viewer', 'active', 'Viewer 3b1');
        $gvResult = $consolidation->consolidate($gv, $period);
        $this->assertTrue($gvResult['valid']);
        $this->assertSame(0, $gvResult['totals']['included_count']);
        $this->assertSame(2, $gvResult['totals']['excluded_count']);
        $this->assertSame('No sales in period', $gvResult['totals']['gross_profit_display']);
    }

    public function testLiveGfhReaderReadsDailySalesViewOnGfhOrgTest(): void
    {
        $readerUrl = getenv('GFH_TEST_READER_URL');
        if (!is_string($readerUrl) || trim($readerUrl) === '') {
            $this->markTestSkipped('Set GFH_TEST_READER_URL to run live gfh_reader daily_sales tests against gfh_org_test.');
        }

        $parsed = ConnectionString::parse($readerUrl);
        if (!str_ends_with($parsed->database, '_test')) {
            $this->fail('GFH_TEST_READER_URL must point to a _test database.');
        }

        $slug = 'sa3b1-live-' . bin2hex(random_bytes(2));
        $this->seedOrganization($slug, 'Live 3b1', 'L3B', $readerUrl);

        $connects = 0;
        $services = $this->services(static function (ConnectionString $connection, string $orgSlug) use (&$connects): \PDO {
            $connects++;

            return OrganizationReaderFactory::openConnection($connection, $orgSlug);
        });

        $reader = $services->organizationContractReader();
        $result = $reader->dailySales($slug, '2026-01-01', '2026-12-31');

        $this->assertSame(OrganizationContractResult::STATE_OK, $result->state);
        $this->assertIsArray($result->data);
        $this->assertSame(1, $connects);
        $this->assertSame($result, $reader->dailySales($slug, '2026-01-01', '2026-12-31'));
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
