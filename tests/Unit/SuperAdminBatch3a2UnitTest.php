<?php

declare(strict_types=1);

namespace Gfh\Tests\Unit;

use Gfh\Core\Auth\StaffUser;
use Gfh\Core\Config\Config;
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
use Gfh\Core\Service\SuperAdminOrganizationQueryService;
use Gfh\Core\Support\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Batch SA.3a-2 unit tests (no database, no SQLite — stubs only):
 * freshness presentation, Asia/Manila conversion, non-ok short-circuiting, alert severity grouping,
 * numeric string formatting, service-level permission and 404 guards, and token-only CSS.
 */
final class SuperAdminBatch3a2UnitTest extends TestCase
{
    private string $logFile = '';

    protected function setUp(): void
    {
        $this->logFile = sys_get_temp_dir() . '/gfh-sa3a2-unit-' . bin2hex(random_bytes(4)) . '.log';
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

    /** @return array<string, array{?OrganizationContractResult, string, string, string}> */
    public static function freshnessCases(): array
    {
        return [
            'null defaults to not connected' => [
                null,
                OrganizationContractResult::STATE_NOT_CONNECTED,
                'Not connected',
                'neutral',
            ],
            'not connected' => [
                OrganizationContractResult::notConnected(),
                OrganizationContractResult::STATE_NOT_CONNECTED,
                'Not connected',
                'neutral',
            ],
            'unreachable' => [
                OrganizationContractResult::unreachable(),
                OrganizationContractResult::STATE_UNREACHABLE,
                'Unreachable or paused',
                'warn',
            ],
            'contract mismatch' => [
                OrganizationContractResult::contractMismatch('2026-11-29T01:00:00+00:00'),
                OrganizationContractResult::STATE_CONTRACT_MISMATCH,
                'Contract mismatch',
                'danger',
            ],
            'ok converts UTC 16:30 to next day 00:30 Asia/Manila' => [
                OrganizationContractResult::ok(
                    ['contract_version' => 1, 'as_of' => '2026-11-26T16:30:00+00:00', 'org_migration_version' => 7],
                    '2026-11-26T16:30:00+00:00',
                ),
                OrganizationContractResult::STATE_OK,
                '27 Nov 2026, 00:30 Asia/Manila',
                'ok',
            ],
            'ok with null as_of falls back to Connected' => [
                OrganizationContractResult::ok(
                    ['contract_version' => 1, 'as_of' => null, 'org_migration_version' => 7],
                    null,
                ),
                OrganizationContractResult::STATE_OK,
                'Connected',
                'ok',
            ],
        ];
    }

    #[DataProvider('freshnessCases')]
    public function testPresentFreshnessMapsEveryReaderStateAndManilaTime(
        ?OrganizationContractResult $result,
        string $expectedState,
        string $expectedLabel,
        string $expectedTone,
    ): void {
        $freshness = SuperAdminOrganizationQueryService::presentFreshness($result);

        $this->assertSame($expectedState, $freshness['state']);
        $this->assertSame($expectedLabel, $freshness['label']);
        $this->assertSame($expectedTone, $freshness['tone']);
    }

    /** @return array<string, array{string, string}> */
    public static function numericCases(): array
    {
        return [
            'zero' => ['0', '0'],
            'integer' => ['12345', '12,345'],
            'trailing decimal zeros trimmed' => ['42.000', '42'],
            'decimal kept' => ['98.60', '98.6'],
            'negative zero normalized' => ['-0.00', '0'],
            'large numeric' => ['1000000.25', '1,000,000.25'],
            'empty' => ['', '0'],
        ];
    }

    #[DataProvider('numericCases')]
    public function testFormatNumericStringFormatsExactStringsWithoutFloats(string $raw, string $expected): void
    {
        $this->assertSame($expected, SuperAdminOrganizationQueryService::formatNumericString($raw));
    }

    /** @return array<string, array{string, string, string}> */
    public static function mappedGroupCases(): array
    {
        return [
            'open' => ['open', 'Open', 'info'],
            'in_progress' => ['in_progress', 'In progress', 'warn'],
            'complete' => ['complete', 'Complete', 'ok'],
            'custom fallback' => ['custom_hold', 'Custom hold', 'neutral'],
        ];
    }

    #[DataProvider('mappedGroupCases')]
    public function testMappedGroupLabelsAndTonesMatchContractGroups(string $group, string $label, string $tone): void
    {
        $this->assertSame($label, SuperAdminOrganizationQueryService::mappedGroupLabel($group));
        $this->assertSame($tone, SuperAdminOrganizationQueryService::mappedGroupTone($group));
    }

    public function testServiceRefusesUnauthorizedActorsAndInvalidSlugsBeforeCallingReader(): void
    {
        $readerCalls = 0;
        $coreStmt = $this->createStub(\PDOStatement::class);
        $coreStmt->method('execute')->willReturn(true);
        $coreStmt->method('fetch')->willReturnCallback(static function () use (&$readerCalls): array {
            $readerCalls++;

            return ['id' => '00000000-0000-4000-8000-000000000001', 'slug' => 'demo', 'reader_connection_encrypted' => null];
        });
        $readerCorePdo = $this->createStub(\PDO::class);
        $readerCorePdo->method('prepare')->willReturn($coreStmt);

        $logger = new Logger($this->logFile, 'debug');
        $factory = new OrganizationReaderFactory(
            new OrganizationReaderRepository($readerCorePdo),
            new Config(['APP_ENV' => 'testing', 'APP_KEY' => 'base64:' . base64_encode(random_bytes(32))]),
            $logger,
        );
        $reader = new OrganizationContractReader($factory, $logger);

        $orgService = new SuperAdminOrganizationQueryService(
            new SuperAdminOrganizationRepository($this->pdoStub()),
            $this->permissionServiceStub(),
            $reader,
        );

        $blocked = [
            new StaffUser('00000000-0000-4000-8000-000000000010', 'Org Admin', 'org@example.test', null, 'active'),
            new StaffUser('00000000-0000-4000-8000-000000000011', 'Inactive SA', 'off@example.test', 'super_admin', 'inactive'),
            new StaffUser('00000000-0000-4000-8000-000000000012', 'Pending GV', 'pend@example.test', 'group_viewer', 'pending'),
        ];

        foreach ($blocked as $actor) {
            foreach ([
                fn () => $orgService->list($actor),
                fn () => $orgService->detail($actor, 'demo'),
            ] as $call) {
                try {
                    $call();
                    $this->fail('Expected 403 for ' . $actor->email);
                } catch (HttpException $exception) {
                    $this->assertSame(403, $exception->status());
                }
            }
        }

        // Malformed slug for an authorized actor must return 404 before touching the reader.
        $superAdmin = new StaffUser('00000000-0000-4000-8000-000000000001', 'Super', 'sa@example.test', 'super_admin', 'active');
        try {
            $orgService->detail($superAdmin, 'BAD_SLUG!');
            $this->fail('Expected 404 for malformed slug.');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->status());
        }

        $this->assertSame(0, $readerCalls, 'Unauthorized actors and malformed slugs must never contact the reader.');
    }

    public function testDetailGroupsAlertsBySeverityAndShortCircuitsNonOkContract(): void
    {
        if (!extension_loaded('sodium')) {
            $this->markTestSkipped('The sodium extension is not enabled.');
        }

        $appKey = 'base64:' . base64_encode(random_bytes(32));
        $encoded = OrganizationReaderFactory::encodeCiphertext(
            SecretBox::fromEncodedKey($appKey)->encrypt('postgresql://gfh_reader:pw@127.0.0.1:5432/gfh_org_test?sslmode=disable'),
        );

        // Stub core PDO for SuperAdminOrganizationRepository::findBySlug + enabledFeaturesForOrganizations.
        $orgId = '00000000-0000-4000-8000-000000000055';
        $orgCorePdo = $this->createStub(\PDO::class);
        $orgCorePdo->method('prepare')->willReturnCallback(function (string $sql) use ($orgId): \PDOStatement {
            $stmt = $this->createStub(\PDOStatement::class);
            $stmt->method('execute')->willReturn(true);
            if (str_contains($sql, 'FROM organization_features')) {
                $stmt->method('fetchAll')->willReturn([['organization_id' => $orgId, 'feature_key' => 'batches']]);
            } else {
                $stmt->method('fetch')->willReturn([
                    'id' => $orgId,
                    'slug' => 'alpha',
                    'name' => 'Alpha Co',
                    'short_name' => 'ALP',
                    'status' => 'active',
                    'migration_version' => 7,
                    'template_version' => 'v1.0.0',
                    'branding' => '{}',
                    'created_at' => '2026-11-20T00:00:00+00:00',
                    'updated_at' => '2026-11-21T00:00:00+00:00',
                ]);
            }

            return $stmt;
        });

        // Stub core PDO for OrganizationReaderRepository.
        $readerRepoPdo = $this->createStub(\PDO::class);
        $readerRepoStmt = $this->createStub(\PDOStatement::class);
        $readerRepoStmt->method('execute')->willReturn(true);
        $readerRepoStmt->method('fetch')->willReturn([
            'id' => $orgId,
            'slug' => 'alpha',
            'reader_connection_encrypted' => $encoded,
        ]);
        $readerRepoPdo->method('prepare')->willReturn($readerRepoStmt);

        // 1. Connected org with mixed alert severities (warning listed before critical in raw rows to verify grouping order).
        $orgPdo = $this->createStub(\PDO::class);
        $orgPdo->method('prepare')->willReturnCallback(function (string $sql): \PDOStatement {
            $stmt = $this->createStub(\PDOStatement::class);
            $stmt->method('execute')->willReturn(true);
            if (str_contains($sql, 'org_contract.contract_info')) {
                $stmt->method('fetch')->willReturn([
                    'contract_version' => 1,
                    'as_of' => '2026-11-29T02:00:00+00:00',
                    'org_migration_version' => 7,
                ]);
            } elseif (str_contains($sql, 'org_contract.alerts')) {
                $stmt->method('fetchAll')->willReturn([
                    ['alert_type' => 'low_stock', 'severity' => 'warning', 'entity' => 'product_variant', 'entity_id' => 'v1', 'message' => 'Low stock', 'raised_at' => '2026-11-29T01:00:00+00:00'],
                    ['alert_type' => 'out_of_stock', 'severity' => 'critical', 'entity' => 'product_variant', 'entity_id' => 'v2', 'message' => 'Out of stock', 'raised_at' => '2026-11-29T01:30:00+00:00'],
                    ['alert_type' => 'expiring_batch', 'severity' => 'critical', 'entity' => 'stock_batch', 'entity_id' => 'b1', 'message' => 'Expired batch', 'raised_at' => '2026-11-29T01:45:00+00:00'],
                ]);
            } else {
                $stmt->method('fetchAll')->willReturn([]);
            }

            return $stmt;
        });

        $logger = new Logger($this->logFile, 'debug');
        $factory = new OrganizationReaderFactory(
            new OrganizationReaderRepository($readerRepoPdo),
            new Config(['APP_ENV' => 'testing', 'APP_KEY' => $appKey]),
            $logger,
            static fn (): \PDO => $orgPdo,
        );
        $service = new SuperAdminOrganizationQueryService(
            new SuperAdminOrganizationRepository($orgCorePdo),
            $this->permissionServiceStub(),
            new OrganizationContractReader($factory, $logger),
        );

        $superAdmin = new StaffUser('00000000-0000-4000-8000-000000000001', 'Super', 'sa@example.test', 'super_admin', 'active');
        $detail = $service->detail($superAdmin, 'alpha');

        $this->assertTrue($detail['health']['is_ok']);
        $this->assertSame(3, $detail['health']['alerts']['total']);
        $this->assertCount(2, $detail['health']['alerts']['groups']);
        $this->assertSame('critical', $detail['health']['alerts']['groups'][0]['severity']);
        $this->assertSame(2, $detail['health']['alerts']['groups'][0]['count']);
        $this->assertSame('warning', $detail['health']['alerts']['groups'][1]['severity']);
        $this->assertSame(1, $detail['health']['alerts']['groups'][1]['count']);

        // 2. Contract mismatch short-circuits without querying kpis/order_stage_counts/measures/alerts.
        $queriedViews = [];
        $mismatchPdo = $this->createStub(\PDO::class);
        $mismatchPdo->method('prepare')->willReturnCallback(function (string $sql) use (&$queriedViews): \PDOStatement {
            $queriedViews[] = $sql;
            $stmt = $this->createStub(\PDOStatement::class);
            $stmt->method('execute')->willReturn(true);
            $stmt->method('fetch')->willReturn([
                'contract_version' => 2,
                'as_of' => '2026-11-29T02:00:00+00:00',
                'org_migration_version' => 7,
            ]);

            return $stmt;
        });

        $mismatchFactory = new OrganizationReaderFactory(
            new OrganizationReaderRepository($readerRepoPdo),
            new Config(['APP_ENV' => 'testing', 'APP_KEY' => $appKey]),
            $logger,
            static fn (): \PDO => $mismatchPdo,
        );
        $mismatchService = new SuperAdminOrganizationQueryService(
            new SuperAdminOrganizationRepository($orgCorePdo),
            $this->permissionServiceStub(),
            new OrganizationContractReader($mismatchFactory, $logger),
        );

        $mismatchDetail = $mismatchService->detail($superAdmin, 'alpha');
        $this->assertFalse($mismatchDetail['health']['is_ok']);
        $this->assertSame(OrganizationContractResult::STATE_CONTRACT_MISMATCH, $mismatchDetail['health']['state']);
        $this->assertSame('Contract mismatch', $mismatchDetail['health']['notice_title']);
        $this->assertCount(1, $queriedViews, 'Non-ok contractInfo must short-circuit without querying other views.');
    }

    public function testSuperAdminCssRemainsTokenOnlyWithNoRawColors(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/superadmin/assets/css/app.css');
        $this->assertSame(0, preg_match('/#[0-9a-fA-F]{3,8}\b|rgba?\(|hsla?\(/', $css), 'Super Admin CSS must use CSS variables only.');
    }
}
