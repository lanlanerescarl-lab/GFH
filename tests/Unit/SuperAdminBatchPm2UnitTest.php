<?php

declare(strict_types=1);

namespace Gfh\Tests\Unit;

use Gfh\Core\Auth\StaffUser;
use Gfh\Core\Config\Config;
use Gfh\Core\Database\ConnectionTargetGuard;
use Gfh\Core\Http\HttpException;
use Gfh\Core\Repository\MembershipRepository;
use Gfh\Core\Repository\OrganizationReaderRepository;
use Gfh\Core\Repository\OrganizationRepository;
use Gfh\Core\Repository\PermissionRepository;
use Gfh\Core\Repository\SuperAdminOrganizationRepository;
use Gfh\Core\Security\SecretBox;
use Gfh\Core\Service\AuditService;
use Gfh\Core\Service\OrganizationContractResult;
use Gfh\Core\Service\OrganizationReaderFactory;
use Gfh\Core\Service\OrganizationRegistry;
use Gfh\Core\Service\PermissionService;
use Gfh\Core\Service\SuperAdminOrganizationQueryService;
use Gfh\Core\Service\SuperAdminProvisioningService;
use Gfh\Core\Support\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Batch PM.2 unit tests (no database, no SQLite):
 * - Setup badge presentation (Setup pending / Ready to activate only for suspended orgs; null for active/archived).
 * - Service-level organizations:edit authorization on SuperAdminProvisioningService::activate().
 * - Eligibility refusals for every disallowed state (already active, archived, not connected, unreachable,
 *   contract mismatch, migrations pending, malformed/unknown slug, stale race) with zero write SQL.
 * - OrganizationRepository::activateIfSuspended() SQL allow-list touching only organizations.status.
 * - Token-only CSS enforcement on templates/superadmin/assets/css/app.css.
 */
final class SuperAdminBatchPm2UnitTest extends TestCase
{
    private function pdoStub(): \PDO
    {
        return (new \ReflectionClass(\PDO::class))->newInstanceWithoutConstructor();
    }

    private function permissionService(): PermissionService
    {
        $pdo = $this->pdoStub();

        return new PermissionService(new MembershipRepository($pdo), new PermissionRepository($pdo));
    }

    private function superAdmin(): StaffUser
    {
        return new StaffUser('00000000-0000-4000-8000-000000000001', 'Super Admin', 'sa@example.test', 'super_admin', 'active');
    }

    private function groupViewer(): StaffUser
    {
        return new StaffUser('00000000-0000-4000-8000-000000000002', 'Group Viewer', 'gv@example.test', 'group_viewer', 'active');
    }

    private function configWithKey(): Config
    {
        return new Config([
            'APP_ENV' => 'testing',
            'APP_KEY' => 'base64:' . base64_encode(random_bytes(32)),
        ]);
    }

    private function provisioningService(
        \PDO $corePdo,
        ?Config $config = null,
        ?\Closure $readerConnector = null,
    ): SuperAdminProvisioningService {
        $config ??= $this->configWithKey();
        $orgRepo = new OrganizationRepository($corePdo);
        $readerRepo = new OrganizationReaderRepository($corePdo);
        $saOrgRepo = new SuperAdminOrganizationRepository($corePdo);
        $registry = new OrganizationRegistry($orgRepo, SecretBox::fromConfig($config));
        $logger = new Logger(sys_get_temp_dir() . '/gfh-pm2-unit-' . bin2hex(random_bytes(4)) . '.log', 'error');

        return new SuperAdminProvisioningService(
            $corePdo,
            $orgRepo,
            $readerRepo,
            $saOrgRepo,
            $registry,
            $this->permissionService(),
            new AuditService($corePdo),
            new ConnectionTargetGuard($config),
            $config,
            $logger,
            dirname(__DIR__, 2),
            null,
            $readerConnector,
        );
    }

    /**
     * @param array<string, mixed>|false $safeRow
     * @param array<string, mixed>|false $readerRow
     * @param list<string>               $recordedCoreSql
     */
    private function recordingCorePdo(
        array|false $safeRow,
        array|false $readerRow,
        array &$recordedCoreSql,
        int $updateRowCount = 1,
    ): \PDO {
        $pdo = $this->createStub(\PDO::class);
        $pdo->method('inTransaction')->willReturn(false);
        $pdo->method('beginTransaction')->willReturn(true);
        $pdo->method('commit')->willReturn(true);
        $pdo->method('rollBack')->willReturn(true);

        $pdo->method('prepare')->willReturnCallback(
            function (string $query) use ($safeRow, $readerRow, &$recordedCoreSql, $updateRowCount): \PDOStatement {
                $recordedCoreSql[] = $query;

                $stmt = $this->createStub(\PDOStatement::class);
                $stmt->method('execute')->willReturn(true);

                if (str_contains($query, 'reader_connection_encrypted')) {
                    $stmt->method('fetch')->willReturn($readerRow);
                    $stmt->method('fetchAll')->willReturn([]);
                } elseif (str_contains($query, 'FROM organizations WHERE slug')) {
                    $stmt->method('fetch')->willReturn($safeRow);
                    $stmt->method('fetchAll')->willReturn([]);
                } elseif (str_contains($query, 'FROM organization_features')) {
                    $stmt->method('fetch')->willReturn(false);
                    $stmt->method('fetchAll')->willReturn([]);
                } elseif (str_starts_with(ltrim($query), 'UPDATE organizations')) {
                    $stmt->method('rowCount')->willReturn($updateRowCount);
                } else {
                    $stmt->method('fetch')->willReturn(false);
                    $stmt->method('fetchAll')->willReturn([]);
                }

                return $stmt;
            },
        );

        return $pdo;
    }

    /**
     * @param array<string, mixed> $answers
     * @param list<string>         $recordedSql
     */
    private function recordingReaderPdo(array $answers, array &$recordedSql): \PDO
    {
        $pdo = $this->createStub(\PDO::class);
        $pdo->method('prepare')->willReturnCallback(function (string $query) use ($answers, &$recordedSql): \PDOStatement {
            $recordedSql[] = $query;
            if (isset($answers['throw']) && $answers['throw'] instanceof \Throwable) {
                throw $answers['throw'];
            }

            $answer = false;
            if (str_contains($query, 'to_regclass')) {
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

    // ------------------------------------------------------------------ 1. Setup badge presentation

    /** @return array<string, array{string, ?OrganizationContractResult, ?string, bool}> */
    public static function setupBadgeCases(): array
    {
        $okV1 = OrganizationContractResult::ok(
            ['contract_version' => 1, 'as_of' => '2026-11-30T00:00:00Z', 'org_migration_version' => 7],
            '2026-11-30T00:00:00Z',
        );
        $okV2 = OrganizationContractResult::ok(
            ['contract_version' => 2, 'as_of' => '2026-11-30T00:00:00Z', 'org_migration_version' => 7],
            '2026-11-30T00:00:00Z',
        );

        return [
            'suspended + ok v1 -> Ready to activate' => ['suspended', $okV1, 'Ready to activate', true],
            'suspended + ok v2 -> Setup pending' => ['suspended', $okV2, 'Setup pending', false],
            'suspended + not connected -> Setup pending' => ['suspended', OrganizationContractResult::notConnected(), 'Setup pending', false],
            'suspended + unreachable -> Setup pending' => ['suspended', OrganizationContractResult::unreachable(), 'Setup pending', false],
            'suspended + contract mismatch -> Setup pending' => ['suspended', OrganizationContractResult::contractMismatch(), 'Setup pending', false],
            'suspended + null -> Setup pending' => ['suspended', null, 'Setup pending', false],
            'active + ok v1 -> null' => ['active', $okV1, null, false],
            'active + not connected -> null' => ['active', OrganizationContractResult::notConnected(), null, false],
            'archived + ok v1 -> null' => ['archived', $okV1, null, false],
            'archived + unreachable -> null' => ['archived', OrganizationContractResult::unreachable(), null, false],
        ];
    }

    #[DataProvider('setupBadgeCases')]
    public function testPresentSetupBadgeShowsOnlyForSuspendedOrganizations(
        string $status,
        ?OrganizationContractResult $contractInfo,
        ?string $expectedLabel,
        bool $expectedReady,
    ): void {
        $badge = SuperAdminOrganizationQueryService::presentSetupBadge($status, $contractInfo);
        if ($expectedLabel === null) {
            $this->assertNull($badge);

            return;
        }

        $this->assertNotNull($badge);
        $this->assertSame($expectedLabel, $badge['label']);
        $this->assertSame($expectedReady, $badge['ready']);
        $this->assertSame($expectedReady ? 'ok' : 'warn', $badge['tone']);
    }

    // ------------------------------------------------------------------ 2. Service-level authorization

    public function testActivateRefusesUnauthorizedActorsBeforeTouchingDatabase(): void
    {
        $service = $this->provisioningService($this->pdoStub());

        $blockedActors = [
            $this->groupViewer(),
            new StaffUser('00000000-0000-4000-8000-000000000003', 'Org Admin', 'org@example.test', null, 'active'),
            new StaffUser('00000000-0000-4000-8000-000000000004', 'Inactive SA', 'off@example.test', 'super_admin', 'inactive'),
            new StaffUser('00000000-0000-4000-8000-000000000005', 'Pending SA', 'pend@example.test', 'super_admin', 'pending'),
        ];

        foreach ($blockedActors as $actor) {
            try {
                $service->activate($actor, 'acme');
                $this->fail('Expected 403 for ' . $actor->email);
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->status());
            }
        }
    }

    // ------------------------------------------------------------------ 3. Malformed / unknown slug

    public function testActivateReturns404ForMalformedOrUnknownSlug(): void
    {
        $recorded = [];
        $core = $this->recordingCorePdo(false, false, $recorded);
        $service = $this->provisioningService($core);

        foreach (['', 'BAD_SLUG', '../evil', 'unknown-org'] as $slug) {
            try {
                $service->activate($this->superAdmin(), $slug);
                $this->fail('Expected 404 for slug ' . $slug);
            } catch (HttpException $exception) {
                $this->assertSame(404, $exception->status());
            }
        }
    }

    // ------------------------------------------------------------------ 4. Eligibility refusals

    /** @return array<string, array{string, ?string, array<string, mixed>, string}> */
    public static function ineligibleActivationCases(): array
    {
        return [
            'already active' => ['active', null, [], 'already active'],
            'archived' => ['archived', null, [], 'Archived organizations cannot be activated'],
            'reader not connected' => ['suspended', null, [], 'no reader connection'],
            'reader unreachable' => ['suspended', 'encrypted', ['connect_throw' => true], 'unreachable or paused'],
            'migrations pending (null regclass)' => ['suspended', 'encrypted', ['to_regclass' => null], 'migrations or grants are still pending'],
            'migrations pending (42501 privilege)' => ['suspended', 'encrypted', ['sqlstate' => '42501'], 'migrations or grants are still pending'],
            'contract mismatch (v2)' => ['suspended', 'encrypted', ['to_regclass' => 'org_contract.contract_info', 'contract_version' => 2], 'unsupported reporting contract version'],
        ];
    }

    /** @param array<string, mixed> $readerScenario */
    #[DataProvider('ineligibleActivationCases')]
    public function testActivateRefusesIneligibleStateWithClearMessageAndZeroWrites(
        string $status,
        ?string $readerMode,
        array $readerScenario,
        string $expectedMessageFragment,
    ): void {
        $config = $this->configWithKey();
        $encodedReader = null;
        if ($readerMode === 'encrypted') {
            $readerUrl = 'postgresql://gfh_reader:secret-pass@127.0.0.1:5432/gfh_org_unit?sslmode=prefer';
            $encodedReader = OrganizationReaderFactory::encodeCiphertext(
                SecretBox::fromConfig($config)->encrypt($readerUrl),
            );
        }

        $safeRow = [
            'id' => '00000000-0000-4000-8000-000000000099',
            'slug' => 'unit-org',
            'name' => 'Unit Org',
            'short_name' => 'UO',
            'status' => $status,
            'migration_version' => 0,
            'template_version' => null,
            'branding' => '{}',
            'created_at' => '2026-11-30T00:00:00Z',
            'updated_at' => '2026-11-30T00:00:00Z',
        ];
        $readerRow = [
            'id' => '00000000-0000-4000-8000-000000000099',
            'slug' => 'unit-org',
            'reader_connection_encrypted' => $encodedReader,
        ];

        $coreSql = [];
        $core = $this->recordingCorePdo($safeRow, $readerRow, $coreSql);

        $readerSql = [];
        $readerConnector = function () use ($readerScenario, &$readerSql): \PDO {
            if (!empty($readerScenario['connect_throw'])) {
                throw new \PDOException('could not connect to server');
            }
            if (isset($readerScenario['sqlstate'])) {
                $e = new \PDOException('permission denied for schema org_contract');
                $prop = new \ReflectionProperty(\Exception::class, 'code');
                $prop->setValue($e, (string) $readerScenario['sqlstate']);

                return $this->recordingReaderPdo(['throw' => $e], $readerSql);
            }

            return $this->recordingReaderPdo($readerScenario, $readerSql);
        };

        $service = $this->provisioningService($core, $config, $readerConnector);

        try {
            $service->activate($this->superAdmin(), 'unit-org');
            $this->fail('Expected 422 for status=' . $status);
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->status());
            $this->assertStringContainsString($expectedMessageFragment, $exception->getMessage());
            $this->assertStringNotContainsString('secret-pass', $exception->getMessage());
        }

        // No UPDATE or INSERT statements may be sent to core DB on refusal.
        foreach ($coreSql as $sql) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(UPDATE|INSERT|DELETE)\b/i', $sql);
        }
    }

    // ------------------------------------------------------------------ 5. Stale / concurrent race & SQL allow-list

    public function testActivateIfSuspendedUpdatesOnlyStatusColumnAndHandlesStaleZeroRowCount(): void
    {
        $recorded = [];
        $coreOne = $this->recordingCorePdo(false, false, $recorded, updateRowCount: 1);
        $repoOne = new OrganizationRepository($coreOne);

        $this->assertTrue($repoOne->activateIfSuspended('00000000-0000-4000-8000-000000000010'));
        $this->assertSame(
            ["UPDATE organizations SET status = 'active' WHERE id = :id AND status = 'suspended'"],
            $recorded,
        );

        $recordedZero = [];
        $coreZero = $this->recordingCorePdo(false, false, $recordedZero, updateRowCount: 0);
        $repoZero = new OrganizationRepository($coreZero);

        $this->assertFalse($repoZero->activateIfSuspended('00000000-0000-4000-8000-000000000010'));
    }

    public function testActivateRefusesCleanlyWhenConcurrentUpdateLeavesZeroUpdatedRows(): void
    {
        $config = $this->configWithKey();
        $readerUrl = 'postgresql://gfh_reader:secret-race@127.0.0.1:5432/gfh_org_race?sslmode=prefer';
        $encodedReader = OrganizationReaderFactory::encodeCiphertext(
            SecretBox::fromConfig($config)->encrypt($readerUrl),
        );

        $safeRow = [
            'id' => '00000000-0000-4000-8000-000000000077',
            'slug' => 'race-org',
            'name' => 'Race Org',
            'short_name' => 'RO',
            'status' => 'suspended',
            'migration_version' => 0,
            'template_version' => null,
            'branding' => '{}',
            'created_at' => '2026-11-30T00:00:00Z',
            'updated_at' => '2026-11-30T00:00:00Z',
        ];
        $readerRow = [
            'id' => '00000000-0000-4000-8000-000000000077',
            'slug' => 'race-org',
            'reader_connection_encrypted' => $encodedReader,
        ];

        $coreSql = [];
        $core = $this->recordingCorePdo($safeRow, $readerRow, $coreSql, updateRowCount: 0);
        $readerSql = [];
        $readerPdo = $this->recordingReaderPdo([
            'to_regclass' => 'org_contract.contract_info',
            'contract_version' => 1,
        ], $readerSql);

        $service = $this->provisioningService($core, $config, static fn (): \PDO => $readerPdo);

        try {
            $service->activate($this->superAdmin(), 'race-org');
            $this->fail('Expected 422 on concurrent/stale activation race.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->status());
            $this->assertStringContainsString('no longer suspended', $exception->getMessage());
        }

        // Must NOT write an audit_log INSERT when the conditional UPDATE matched 0 rows.
        foreach ($coreSql as $sql) {
            $this->assertStringNotContainsString('audit_log', $sql);
        }
    }

    // ------------------------------------------------------------------ 6. Token-only CSS

    public function testSuperAdminCssRemainsTokenOnly(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/superadmin/assets/css/app.css');
        $withoutComments = (string) preg_replace('/\/\*.*?\*\//s', '', $css);

        $this->assertDoesNotMatchRegularExpression('/#[0-9a-fA-F]{3,8}\b/', $withoutComments);
        $this->assertDoesNotMatchRegularExpression('/\brgba?\s*\(/i', $withoutComments);
        $this->assertDoesNotMatchRegularExpression('/\bhsla?\s*\(/i', $withoutComments);
    }
}
