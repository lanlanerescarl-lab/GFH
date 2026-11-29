<?php

declare(strict_types=1);

namespace Gfh\Tests\Unit;

use Gfh\Core\Auth\Modules;
use Gfh\Core\Auth\StaffUser;
use Gfh\Core\Config\Config;
use Gfh\Core\Database\ConnectionString;
use Gfh\Core\Database\ConnectionTargetGuard;
use Gfh\Core\Http\HttpException;
use Gfh\Core\Repository\MembershipRepository;
use Gfh\Core\Repository\OrganizationReaderRepository;
use Gfh\Core\Repository\OrganizationRepository;
use Gfh\Core\Repository\PermissionRepository;
use Gfh\Core\Repository\SuperAdminOrganizationRepository;
use Gfh\Core\Security\SecretBox;
use Gfh\Core\Service\AuditService;
use Gfh\Core\Service\OrganizationRegistry;
use Gfh\Core\Service\PermissionService;
use Gfh\Core\Service\SuperAdminAuditQueryService;
use Gfh\Core\Service\SuperAdminProvisioningService;
use Gfh\Core\Support\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Batch PM.1 unit tests (no database, no SQLite):
 * - Audit value masking in SuperAdminAuditQueryService (at any nesting depth, before truncation).
 * - Modules permission matrix for organizations (super_admin view+edit, no delete; group_viewer view-only).
 * - OrganizationRegistry::RESERVED_SLUGS includes 'new'.
 * - ConnectionTargetGuard port 5432 and production public-IP DNS enforcement.
 * - SuperAdminProvisioningService authorization, field validation, stubbed read-only connection checks,
 *   and SQL statement allow-list enforcement.
 * - database/roles/03_grant_core.sql static verification for PM.1 grants.
 */
final class SuperAdminBatchPm1UnitTest extends TestCase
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

    private function provisioningService(
        ?Config $config = null,
        ?\Closure $dnsResolver = null,
        ?\Closure $appConnector = null,
        ?\Closure $readerConnector = null,
        ?\PDO $corePdo = null,
    ): SuperAdminProvisioningService {
        $config ??= new Config([
            'APP_ENV' => 'testing',
            'APP_KEY' => 'base64:' . base64_encode(random_bytes(32)),
        ]);
        $pdo = $corePdo ?? $this->pdoStub();
        $orgRepo = new OrganizationRepository($pdo);
        $readerRepo = new OrganizationReaderRepository($pdo);
        $saOrgRepo = new SuperAdminOrganizationRepository($pdo);
        $registry = new OrganizationRegistry($orgRepo, SecretBox::fromConfig($config));
        $logger = new Logger(sys_get_temp_dir() . '/gfh-pm1-unit-' . bin2hex(random_bytes(4)) . '.log', 'error');

        return new SuperAdminProvisioningService(
            $pdo,
            $orgRepo,
            $readerRepo,
            $saOrgRepo,
            $registry,
            $this->permissionService(),
            new AuditService($pdo),
            new ConnectionTargetGuard($config, $dnsResolver),
            $config,
            $logger,
            dirname(__DIR__, 2),
            $appConnector,
            $readerConnector,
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
            } elseif (str_contains($query, 'FROM organizations WHERE slug')) {
                $answer = $answers['find_by_slug'] ?? false;
            }

            $stmt = $this->createStub(\PDOStatement::class);
            $stmt->method('execute')->willReturn(true);
            $stmt->method('fetch')->willReturn(is_array($answer) ? $answer : false);
            $stmt->method('fetchColumn')->willReturn($answer);

            return $stmt;
        });

        return $pdo;
    }

    // ------------------------------------------------------------------ 1. Audit value masking

    /** @return array<string, array{string}> */
    public static function sensitiveAuditValues(): array
    {
        return [
            'postgresql url' => ['Connected to postgresql://gfh_app:secret123@db.example:5432/orgdb'],
            'postgres url' => ['DSN postgres://gfh_reader:abc@10.0.0.2:5432/app'],
            'uppercase scheme' => ['POSTGRESQL://user:pass@host:5432/db'],
            'password fragment' => ['host=127.0.0.1 password=MySecretValue dbname=gfh'],
            'token fragment' => ['https://local.test/reset?token=short123'],
            '32-char token run' => ['value ' . str_repeat('aB3_', 8) . ' end'],
            'base64 ciphertext run' => ['YWJjZGVmZ2hpamtsbW5vcHFyc3R1dnd4eXoxMjM0NTY='],
            'token past truncation boundary' => [str_repeat('safe word ', 25) . 'postgresql://gfh_app:hidden@host:5432/db'],
        ];
    }

    #[DataProvider('sensitiveAuditValues')]
    public function testAuditValueMaskingHidesSensitiveValuesAtAnyDepthBeforeTruncation(string $sensitiveValue): void
    {
        $pairs = SuperAdminAuditQueryService::redactAndFlattenDetail([
            'top_note' => $sensitiveValue,
            'nested' => [
                'deep' => [
                    'note' => $sensitiveValue,
                    'safe' => 'hello world',
                ],
            ],
            'items' => ['normal', $sensitiveValue],
            'entries' => [
                ['label' => 'row', 'detail' => $sensitiveValue],
            ],
        ]);

        $byKey = [];
        foreach ($pairs as $pair) {
            $byKey[$pair['key']] = $pair['value'];
        }

        $this->assertSame(SuperAdminAuditQueryService::HIDDEN_VALUE, $byKey['top_note']);
        $this->assertSame(SuperAdminAuditQueryService::HIDDEN_VALUE, $byKey['nested.deep.note']);
        $this->assertSame('hello world', $byKey['nested.deep.safe']);
        $this->assertSame('normal, [hidden]', $byKey['items']);
        $this->assertSame('[{"label":"row","detail":"[hidden]"}]', $byKey['entries']);
    }

    public function testAuditValueMaskingLeavesOrdinaryValuesAndSafeLabelsUntouched(): void
    {
        $pairs = SuperAdminAuditQueryService::redactAndFlattenDetail([
            'slug' => 'acme-retail',
            'status' => 'suspended',
            'app_label' => 'gfh_app@127.0.0.1:5432/gfh_org_acme',
            'reader_label' => 'gfh_reader@127.0.0.1:5432/gfh_org_acme',
            'features' => ['care_notes'],
            'summary' => 'Registered organization Acme Retail with default branding.',
        ]);

        $byKey = [];
        foreach ($pairs as $pair) {
            $byKey[$pair['key']] = $pair['value'];
        }

        $this->assertSame('acme-retail', $byKey['slug']);
        $this->assertSame('suspended', $byKey['status']);
        $this->assertSame('gfh_app@127.0.0.1:5432/gfh_org_acme', $byKey['app_label']);
        $this->assertSame('gfh_reader@127.0.0.1:5432/gfh_org_acme', $byKey['reader_label']);
        $this->assertSame('care_notes', $byKey['features']);
        $this->assertSame('Registered organization Acme Retail with default branding.', $byKey['summary']);
    }

    // ------------------------------------------------------------------ 2. Modules matrix & reserved slug

    public function testModulesGrantsOrganizationsEditOnlyToSuperAdminAndNeverDelete(): void
    {
        $this->assertTrue(Modules::groupAllows('super_admin', 'organizations', 'view'));
        $this->assertTrue(Modules::groupAllows('super_admin', 'organizations', 'edit'));
        $this->assertFalse(Modules::groupAllows('super_admin', 'organizations', 'delete'));

        $this->assertTrue(Modules::groupAllows('group_viewer', 'organizations', 'view'));
        $this->assertFalse(Modules::groupAllows('group_viewer', 'organizations', 'edit'));
        $this->assertFalse(Modules::groupAllows('group_viewer', 'organizations', 'delete'));

        $this->assertSame(['view', 'edit', 'delete'], Modules::ACTIONS);
    }

    public function testOrganizationRegistryReservesNewSlug(): void
    {
        $this->assertContains('new', OrganizationRegistry::RESERVED_SLUGS);
    }

    // ------------------------------------------------------------------ 3. ConnectionTargetGuard

    /** @return array<string, array{int}> */
    public static function disallowedPorts(): array
    {
        return [
            '5433' => [5433],
            '6543 pooler' => [6543],
            '80 http' => [80],
            '443 https' => [443],
        ];
    }

    #[DataProvider('disallowedPorts')]
    public function testTargetGuardRefusesNon5432PortsInEveryEnvironment(int $port): void
    {
        foreach (['local', 'testing', 'production'] as $env) {
            $guard = new ConnectionTargetGuard(
                new Config(['APP_ENV' => $env]),
                static fn (): array => ['93.184.216.34'],
            );
            $conn = ConnectionString::fromParts('db.example.test', $port, 'gfh_org', 'gfh_app', 'secret', 'require');
            $error = $guard->check($conn);

            $this->assertNotNull($error, "Port $port must be refused in $env");
            $this->assertStringContainsString('5432', $error);
        }
    }

    public function testTargetGuardAllowsLoopbackAndPrivateHostsOutsideProductionOnPort5432(): void
    {
        foreach (['local', 'testing'] as $env) {
            $guard = new ConnectionTargetGuard(new Config(['APP_ENV' => $env]));
            foreach (['127.0.0.1', 'localhost', '10.0.0.5', '192.168.1.20'] as $host) {
                $conn = ConnectionString::fromParts($host, 5432, 'gfh_org', 'gfh_app', 'secret', 'prefer');
                $this->assertNull($guard->check($conn), "$host:5432 should be allowed in $env");
            }
        }
    }

    /** @return array<string, array{list<string>}> */
    public static function disallowedProductionResolvedAddresses(): array
    {
        return [
            'unresolved host' => [[]],
            'ipv4 loopback' => [['127.0.0.1']],
            'ipv4 loopback high' => [['127.255.255.254']],
            'rfc1918 10/8' => [['10.0.0.1']],
            'rfc1918 172.16/12' => [['172.16.0.1']],
            'rfc1918 172.31/12' => [['172.31.255.1']],
            'rfc1918 192.168/16' => [['192.168.1.1']],
            'link-local 169.254/16' => [['169.254.169.254']],
            'unspecified ipv4' => [['0.0.0.0']],
            'cgnat 100.64/10' => [['100.64.0.1']],
            'ipv6 loopback' => [['::1']],
            'ipv6 unspecified' => [['::']],
            'ipv6 unique-local fc00::/7' => [['fc00::1']],
            'ipv6 unique-local fd00::/8' => [['fd12:3456:789a::1']],
            'ipv6 link-local fe80::/10' => [['fe80::1']],
            'ipv4-mapped ipv6 loopback' => [['::ffff:127.0.0.1']],
            'ipv4-mapped ipv6 private' => [['::ffff:10.0.0.5']],
            'mixed public and private' => [['93.184.216.34', '10.0.0.2']],
        ];
    }

    /** @param list<string> $resolvedIps */
    #[DataProvider('disallowedProductionResolvedAddresses')]
    public function testTargetGuardRefusesNonPublicOrUnresolvedHostsInProduction(array $resolvedIps): void
    {
        $guard = new ConnectionTargetGuard(
            new Config(['APP_ENV' => 'production']),
            static fn (): array => $resolvedIps,
        );
        $conn = ConnectionString::fromParts('db.internal.test', 5432, 'gfh_org', 'gfh_app', 'secret', 'require');
        $error = $guard->check($conn);

        $this->assertNotNull($error);
        $this->assertStringNotContainsString('db.internal.test', $error);
        $this->assertStringNotContainsString('secret', $error);
    }

    public function testTargetGuardAllowsPublicIpv4AndIpv6AddressesInProductionOnPort5432(): void
    {
        $guard = new ConnectionTargetGuard(
            new Config(['APP_ENV' => 'production']),
            static fn (): array => ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946'],
        );
        $conn = ConnectionString::fromParts('db.public.example', 5432, 'gfh_org', 'gfh_app', 'secret', 'require');

        $this->assertNull($guard->check($conn));
    }

    // ------------------------------------------------------------------ 4. Provisioning service auth & validation

    public function testProvisioningServiceRefusesGroupViewerAndUnauthorizedActorsOnEveryMethod(): void
    {
        $service = $this->provisioningService();
        $appConn = ConnectionString::fromParts('127.0.0.1', 5432, 'gfh_org', 'gfh_app', 'pass', 'prefer');
        $readerConn = ConnectionString::fromParts('127.0.0.1', 5432, 'gfh_org', 'gfh_reader', 'pass', 'prefer');

        $blockedActors = [
            $this->groupViewer(),
            new StaffUser('00000000-0000-4000-8000-000000000003', 'Org Admin', 'org@example.test', null, 'active'),
            new StaffUser('00000000-0000-4000-8000-000000000004', 'Inactive SA', 'off@example.test', 'super_admin', 'inactive'),
            new StaffUser('00000000-0000-4000-8000-000000000005', 'Pending SA', 'pend@example.test', 'super_admin', 'pending'),
        ];

        foreach ($blockedActors as $actor) {
            foreach ([
                fn () => $service->availableFeatures($actor),
                fn () => $service->validate($actor, []),
                fn () => $service->check($actor, $appConn, $readerConn, 'acme'),
                fn () => $service->register($actor, []),
                fn () => $service->setupStatus($actor, 'acme'),
            ] as $call) {
                try {
                    $call();
                    $this->fail('Expected 403 for ' . $actor->email);
                } catch (HttpException $exception) {
                    $this->assertSame(403, $exception->status());
                }
            }
        }
    }

    public function testAvailableFeaturesDiscoversOnlyRepositoryDefinedExtensions(): void
    {
        $service = $this->provisioningService();
        $features = $service->availableFeatures($this->superAdmin());
        $keys = array_column($features, 'key');

        $this->assertSame(['care_notes'], $keys);
    }

    public function testValidateReportsClearErrorsForEveryFieldRuleAndBrandingContrast(): void
    {
        $ignored = [];
        $noOrgPdo = $this->recordingPdoStub(['find_by_slug' => false], $ignored);
        $service = $this->provisioningService(
            config: new Config(['APP_ENV' => 'production', 'APP_KEY' => 'base64:' . base64_encode(random_bytes(32))]),
            dnsResolver: static fn (): array => ['127.0.0.1'],
            corePdo: $noOrgPdo,
        );

        $result = $service->validate($this->superAdmin(), [
            'name' => 'A',
            'short_name' => '',
            'slug' => 'new',
            'features' => ['invented_feature'],
            'branding' => [
                'primary' => '#ffffff', // fails 4.5:1 against white
                'ink' => '#eeeeee',
                'background' => '#ffffff', // pair fails contrast
                'font_body' => '123-bad-font!',
                'radius_card' => '99px',
            ],
            'app_url' => 'postgresql://gfh_reader:secret-app@db.example:5432/orgdb?sslmode=require',
            'reader_url' => 'postgresql://gfh_app:secret-reader@db.example:5433/orgdb?sslmode=require',
        ]);

        $errors = $result['errors'];
        $this->assertArrayHasKey('name', $errors);
        $this->assertArrayHasKey('short_name', $errors);
        $this->assertArrayHasKey('slug', $errors);
        $this->assertStringContainsString('reserved', strtolower($errors['slug']));
        $this->assertArrayHasKey('features', $errors);
        $this->assertArrayHasKey('branding.primary', $errors);
        $this->assertStringContainsString('contrast', strtolower($errors['branding.primary']));
        $this->assertArrayHasKey('branding.ink', $errors);
        $this->assertStringContainsString('pair', strtolower($errors['branding.ink']));
        $this->assertArrayHasKey('branding.background', $errors);
        $this->assertStringContainsString('pair', strtolower($errors['branding.background']));
        $this->assertArrayHasKey('branding.font_body', $errors);
        $this->assertArrayHasKey('branding.radius_card', $errors);
        $this->assertArrayHasKey('app_url', $errors);
        $this->assertStringContainsString('gfh_app', $errors['app_url']);
        $this->assertArrayHasKey('reader_url', $errors);
        $this->assertStringContainsString('gfh_reader', $errors['reader_url']);

        // Never echo secrets in any validation message.
        $joined = implode("\n", $errors);
        $this->assertStringNotContainsString('secret-app', $joined);
        $this->assertStringNotContainsString('secret-reader', $joined);
    }

    public function testValidateAcceptsPoolerUsernamesValidBrandingAndRepositoryFeatures(): void
    {
        $ignored = [];
        $noOrgPdo = $this->recordingPdoStub(['find_by_slug' => false], $ignored);
        $service = $this->provisioningService(
            config: new Config(['APP_ENV' => 'production', 'APP_KEY' => 'base64:' . base64_encode(random_bytes(32))]),
            dnsResolver: static fn (): array => ['93.184.216.34'],
            corePdo: $noOrgPdo,
        );

        $result = $service->validate($this->superAdmin(), [
            'name' => 'Northwind Hardware',
            'short_name' => 'Northwind',
            'slug' => 'northwind-hw',
            'features' => ['care_notes'],
            'branding' => [
                'primary' => '#2171b5',
                'primary_strong' => '#08519c',
                'background' => '#eff3ff',
                'ink' => '#1a2a3a',
                'font_body' => 'Inter',
                'font_heading' => 'Source Serif 4',
                'radius_card' => '10px',
                'radius_control' => '8',
            ],
            'app_url' => 'postgresql://gfh_app.proj123:pass1@db.example:5432/postgres?sslmode=require',
            'reader_url' => 'postgresql://gfh_reader.proj123:pass2@db.example:5432/postgres?sslmode=require',
        ]);

        $this->assertSame([], $result['errors']);
        $this->assertSame(['care_notes'], $result['normalized']['features']);
        $this->assertSame('8px', $result['normalized']['branding']['radius_control']);
    }

    // ------------------------------------------------------------------ 5. Stubbed connection checks & allowed SQL

    public function testCheckReportsMigrationsPendingAndReadyAndSendsOnlyAllowedReadQueries(): void
    {
        $appStatements = [];
        $pendingReaderStatements = [];
        $appPdo = $this->recordingPdoStub(['current_user' => 'gfh_app'], $appStatements);
        $pendingReaderPdo = $this->recordingPdoStub(['to_regclass' => null], $pendingReaderStatements);

        $pendingService = $this->provisioningService(
            appConnector: static fn (): \PDO => $appPdo,
            readerConnector: static fn (): \PDO => $pendingReaderPdo,
        );

        $appConn = ConnectionString::fromParts('127.0.0.1', 5432, 'gfh_org', 'gfh_app', 'pass', 'prefer');
        $readerConn = ConnectionString::fromParts('127.0.0.1', 5432, 'gfh_org', 'gfh_reader', 'pass', 'prefer');

        $pendingResult = $pendingService->check($this->superAdmin(), $appConn, $readerConn, 'acme');
        $this->assertSame(SuperAdminProvisioningService::APP_STATE_OK, $pendingResult['app']['status']);
        $this->assertSame(SuperAdminProvisioningService::READER_STATE_MIGRATIONS_PENDING, $pendingResult['reader']['status']);
        $this->assertSame(['SELECT current_user'], $appStatements);
        $this->assertSame(["SELECT to_regclass('org_contract.contract_info')"], $pendingReaderStatements);

        $appStatements2 = [];
        $readyReaderStatements = [];
        $appPdo2 = $this->recordingPdoStub(['current_user' => 'gfh_app'], $appStatements2);
        $readyReaderPdo = $this->recordingPdoStub([
            'to_regclass' => 'org_contract.contract_info',
            'contract_version' => 1,
        ], $readyReaderStatements);

        $readyService = $this->provisioningService(
            appConnector: static fn (): \PDO => $appPdo2,
            readerConnector: static fn (): \PDO => $readyReaderPdo,
        );

        $readyResult = $readyService->check($this->superAdmin(), $appConn, $readerConn, 'acme');
        $this->assertSame(SuperAdminProvisioningService::APP_STATE_OK, $readyResult['app']['status']);
        $this->assertSame(SuperAdminProvisioningService::READER_STATE_READY, $readyResult['reader']['status']);
        $this->assertSame(['SELECT current_user'], $appStatements2);
        $this->assertSame([
            "SELECT to_regclass('org_contract.contract_info')",
            'SELECT contract_version FROM org_contract.contract_info LIMIT 1',
        ], $readyReaderStatements);
    }

    // ------------------------------------------------------------------ 6. Grants SQL static check

    public function testCoreGrantScriptGrantsOnlyInsertOnOrgTablesAndColumnLevelUpdateOnStatusAndReader(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 2) . '/database/roles/03_grant_core.sql');
        $withoutComments = (string) preg_replace('/--[^\r\n]*/', '', $script);

        $this->assertMatchesRegularExpression(
            '/GRANT\s+INSERT\s+ON\s+organizations\s*,\s*organization_features\s+TO\s+gfh_core_app\s*;/i',
            $withoutComments,
        );
        $this->assertMatchesRegularExpression(
            '/GRANT\s+UPDATE\s*\(\s*status\s*,\s*reader_connection_encrypted\s*\)\s+ON\s+organizations\s+TO\s+gfh_core_app\s*;/i',
            $withoutComments,
        );
        // Never table-level UPDATE or DELETE on organizations.
        $this->assertDoesNotMatchRegularExpression('/GRANT\s+[^;]*DELETE[^;]*ON\s+[^;]*organizations/i', $withoutComments);
        $this->assertDoesNotMatchRegularExpression('/GRANT\s+[^;]*UPDATE\s+ON\s+[^;]*\borganizations\b/i', $withoutComments);
    }
}
