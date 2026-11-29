<?php

declare(strict_types=1);

namespace Gfh\Tests\Unit;

use Gfh\Core\Config\Config;
use Gfh\Core\Database\ConnectionString;
use Gfh\Core\Repository\OrganizationReaderRepository;
use Gfh\Core\Security\SecretBox;
use Gfh\Core\Security\SecretBoxException;
use Gfh\Core\Service\OrganizationContractReader;
use Gfh\Core\Service\OrganizationContractResult;
use Gfh\Core\Service\OrganizationReaderException;
use Gfh\Core\Service\OrganizationReaderFactory;
use Gfh\Core\Support\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Batch SA.3a-1 unit tests (no database, no SQLite — stubs only):
 * reader username allow-list, SecretBox text encoding round-trip, OrganizationContractReader states
 * (not_connected, unreachable, contract_mismatch, ok), per-request memoization, safe logging, and
 * repository column isolation.
 */
final class SuperAdminBatch3a1UnitTest extends TestCase
{
    private string $logFile = '';

    protected function setUp(): void
    {
        $this->logFile = sys_get_temp_dir() . '/gfh-sa3a1-unit-' . bin2hex(random_bytes(4)) . '.log';
    }

    protected function tearDown(): void
    {
        if ($this->logFile !== '' && is_file($this->logFile)) {
            @unlink($this->logFile);
        }
    }

    private function validAppKey(): string
    {
        return 'base64:' . base64_encode(random_bytes(32));
    }

    private function config(string $appKey): Config
    {
        return new Config([
            'APP_ENV' => 'testing',
            'APP_KEY' => $appKey,
            'LOG_LEVEL' => 'debug',
        ]);
    }

    /** Builds a core PDO stub that returns one organizations row for OrganizationReaderRepository::findEncryptedReaderBySlug. */
    private function coreStubWithEncryptedReader(?string $encryptedText, string $slug = 'demo'): \PDO
    {
        $statement = $this->createStub(\PDOStatement::class);
        $statement->method('execute')->willReturn(true);
        $statement->method('fetch')->willReturn([
            'id' => '00000000-0000-4000-8000-000000000001',
            'slug' => $slug,
            'reader_connection_encrypted' => $encryptedText,
        ]);

        $pdo = $this->createStub(\PDO::class);
        $pdo->method('prepare')->willReturn($statement);

        return $pdo;
    }

    private function readLog(): string
    {
        return is_file($this->logFile) ? (string) file_get_contents($this->logFile) : '';
    }

    /** @return array<string, array{string}> */
    public static function allowedReaderUsers(): array
    {
        return [
            'plain gfh_reader' => ['gfh_reader'],
            'supabase pooler project ref' => ['gfh_reader.abcdefghijklmnop'],
            'dotted numeric suffix' => ['gfh_reader.proj123'],
        ];
    }

    #[DataProvider('allowedReaderUsers')]
    public function testAllowedReaderUsernamesAreAccepted(string $user): void
    {
        $this->assertTrue(OrganizationReaderFactory::isAllowedReaderUser($user));
        OrganizationReaderFactory::assertAllowedReaderUser($user);
    }

    /** @return array<string, array{string}> */
    public static function disallowedReaderUsers(): array
    {
        return [
            'org app user' => ['gfh_app'],
            'migrator user' => ['gfh_migrator'],
            'core app user' => ['gfh_core_app'],
            'superuser postgres' => ['postgres'],
            'trailing dot only' => ['gfh_reader.'],
            'underscore suffix' => ['gfh_reader_extra'],
            'uppercase' => ['GFH_READER'],
            'prefix mismatch' => ['my_gfh_reader'],
            'empty' => [''],
        ];
    }

    #[DataProvider('disallowedReaderUsers')]
    public function testNonReaderUsernamesAreRefused(string $user): void
    {
        $this->assertFalse(OrganizationReaderFactory::isAllowedReaderUser($user));
        $this->expectException(\InvalidArgumentException::class);
        OrganizationReaderFactory::assertAllowedReaderUser($user);
    }

    public function testCiphertextEncodingAndSecretBoxRoundTripAndRejectWrongKeyOrCorruptBase64(): void
    {
        if (!extension_loaded('sodium')) {
            $this->markTestSkipped('The sodium extension is not enabled.');
        }

        $key = $this->validAppKey();
        $box = SecretBox::fromEncodedKey($key);
        $plainUrl = 'postgresql://gfh_reader.ref1:VerySecretPass99@db.example.test:6543/postgres?sslmode=require';

        $encoded = OrganizationReaderFactory::encodeCiphertext($box->encrypt($plainUrl));

        $this->assertNotSame($plainUrl, $encoded);
        $this->assertStringNotContainsString('VerySecretPass99', $encoded);
        $this->assertStringNotContainsString('db.example.test', $encoded);

        $decoded = OrganizationReaderFactory::decodeCiphertext($encoded);
        $this->assertSame($plainUrl, $box->decrypt($decoded));

        $otherBox = SecretBox::fromEncodedKey($this->validAppKey());
        try {
            $otherBox->decrypt($decoded);
            $this->fail('Wrong APP_KEY must fail decryption.');
        } catch (SecretBoxException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(SecretBoxException::class);
        OrganizationReaderFactory::decodeCiphertext('***not-valid-base64***');
    }

    public function testContractReaderReturnsNotConnectedWhenNoReaderUrlIsStored(): void
    {
        $connectCalls = 0;
        $logger = new Logger($this->logFile, 'debug');
        $factory = new OrganizationReaderFactory(
            new OrganizationReaderRepository($this->coreStubWithEncryptedReader(null)),
            $this->config($this->validAppKey()),
            $logger,
            static function () use (&$connectCalls): \PDO {
                $connectCalls++;
                throw new \RuntimeException('Should never be called.');
            },
        );
        $reader = new OrganizationContractReader($factory, $logger);

        foreach ([
            $reader->contractInfo('demo'),
            $reader->kpis('demo'),
            $reader->orderStageCounts('demo'),
            $reader->alerts('demo'),
            $reader->measures('demo'),
        ] as $result) {
            $this->assertSame(OrganizationContractResult::STATE_NOT_CONNECTED, $result->state);
            $this->assertSame(OrganizationContractResult::LABEL_NOT_CONNECTED, $result->label);
            $this->assertFalse($result->isOk());
            $this->assertNull($result->data);
            $this->assertNull($result->asOf);
        }

        $this->assertSame(0, $connectCalls);
        $this->assertSame('', $this->readLog());
    }

    public function testContractReaderReturnsUnreachableOnConnectDecryptAndQueryFailuresWithoutLeakingSecrets(): void
    {
        if (!extension_loaded('sodium')) {
            $this->markTestSkipped('The sodium extension is not enabled.');
        }

        $appKey = $this->validAppKey();
        $secretPass = 'SecretReaderPass88!';
        $secretHost = 'private-db.internal.test';
        $url = 'postgresql://gfh_reader:' . rawurlencode($secretPass) . '@' . $secretHost . ':5432/org_db?sslmode=require';
        $encoded = OrganizationReaderFactory::encodeCiphertext(SecretBox::fromEncodedKey($appKey)->encrypt($url));

        // 1. Connect failure: PDOException containing DSN/host/password must never reach result or log.
        $connectCalls = 0;
        $logger = new Logger($this->logFile, 'debug');
        $factory = new OrganizationReaderFactory(
            new OrganizationReaderRepository($this->coreStubWithEncryptedReader($encoded, 'alpha')),
            $this->config($appKey),
            $logger,
            static function () use (&$connectCalls, $secretHost, $secretPass): \PDO {
                $connectCalls++;
                throw new \PDOException("SQLSTATE[08006] pgsql:host={$secretHost};password={$secretPass}");
            },
        );
        $reader = new OrganizationContractReader($factory, $logger);

        $info = $reader->contractInfo('alpha');
        $kpis = $reader->kpis('alpha');
        $alerts = $reader->alerts('alpha');

        foreach ([$info, $kpis, $alerts] as $result) {
            $this->assertSame(OrganizationContractResult::STATE_UNREACHABLE, $result->state);
            $this->assertSame('Unreachable or paused', $result->label);
            $this->assertNull($result->data);
            $this->assertNull($result->asOf);
            $this->assertStringNotContainsString($secretHost, (string) $result->message);
            $this->assertStringNotContainsString($secretPass, (string) $result->message);
            $this->assertStringNotContainsString('SQLSTATE', (string) $result->message);
        }

        // Memoized: failing org is contacted at most once per request.
        $this->assertSame(1, $connectCalls);

        $log = $this->readLog();
        $this->assertStringContainsString('"organization":"alpha"', $log);
        $this->assertStringContainsString('"exception":"PDOException"', $log);
        $this->assertStringNotContainsString($secretHost, $log);
        $this->assertStringNotContainsString($secretPass, $log);
        $this->assertStringNotContainsString($encoded, $log);
        $this->assertStringNotContainsString('SQLSTATE', $log);

        // 2. Decrypt failure (wrong APP_KEY): returns unreachable, logs only SecretBoxException + slug.
        $otherKey = $this->validAppKey();
        $badFactory = new OrganizationReaderFactory(
            new OrganizationReaderRepository($this->coreStubWithEncryptedReader($encoded, 'beta')),
            $this->config($otherKey),
            $logger,
        );
        $badReader = new OrganizationContractReader($badFactory, $logger);
        $decryptFail = $badReader->kpis('beta');

        $this->assertSame(OrganizationContractResult::STATE_UNREACHABLE, $decryptFail->state);
        $this->assertSame('Unreachable or paused', $decryptFail->label);
        $logAfterDecrypt = $this->readLog();
        $this->assertStringContainsString('"organization":"beta"', $logAfterDecrypt);
        $this->assertStringContainsString('SecretBoxException', $logAfterDecrypt);
        $this->assertStringNotContainsString($encoded, $logAfterDecrypt);
        $this->assertStringNotContainsString($otherKey, $logAfterDecrypt);
    }

    public function testContractReaderReturnsContractMismatchWhenContractVersionIsNotOne(): void
    {
        if (!extension_loaded('sodium')) {
            $this->markTestSkipped('The sodium extension is not enabled.');
        }

        $appKey = $this->validAppKey();
        $encoded = OrganizationReaderFactory::encodeCiphertext(
            SecretBox::fromEncodedKey($appKey)->encrypt('postgresql://gfh_reader:pw@127.0.0.1:5432/gfh_org_test?sslmode=disable'),
        );

        $orgPdo = $this->createStub(\PDO::class);
        $contractStmt = $this->createStub(\PDOStatement::class);
        $contractStmt->method('execute')->willReturn(true);
        $contractStmt->method('fetch')->willReturn([
            'contract_version' => 2,
            'as_of' => '2026-11-29 01:00:00+00',
            'org_migration_version' => 7,
        ]);
        $orgPdo->method('prepare')->willReturn($contractStmt);

        $logger = new Logger($this->logFile, 'debug');
        $factory = new OrganizationReaderFactory(
            new OrganizationReaderRepository($this->coreStubWithEncryptedReader($encoded, 'gamma')),
            $this->config($appKey),
            $logger,
            static fn (): \PDO => $orgPdo,
        );
        $reader = new OrganizationContractReader($factory, $logger);

        foreach ([
            $reader->contractInfo('gamma'),
            $reader->kpis('gamma'),
            $reader->orderStageCounts('gamma'),
            $reader->alerts('gamma'),
            $reader->measures('gamma'),
        ] as $result) {
            $this->assertSame(OrganizationContractResult::STATE_CONTRACT_MISMATCH, $result->state);
            $this->assertNull($result->data);
            $this->assertSame('2026-11-29 01:00:00+00', $result->asOf);
        }
    }

    public function testContractReaderReadsAllFiveViewsAndMemoizesConnectionAndResultsPerRequest(): void
    {
        if (!extension_loaded('sodium')) {
            $this->markTestSkipped('The sodium extension is not enabled.');
        }

        $appKey = $this->validAppKey();
        $encoded = OrganizationReaderFactory::encodeCiphertext(
            SecretBox::fromEncodedKey($appKey)->encrypt('postgresql://gfh_reader.abc:pw@127.0.0.1:5432/gfh_org_test?sslmode=disable'),
        );

        $connectCalls = 0;
        /** @var array<string, int> $queryCounts */
        $queryCounts = [];

        $orgPdo = $this->createStub(\PDO::class);
        $orgPdo->method('prepare')->willReturnCallback(function (string $sql) use (&$queryCounts): \PDOStatement {
            $queryCounts[$sql] = ($queryCounts[$sql] ?? 0) + 1;
            $stmt = $this->createStub(\PDOStatement::class);
            $stmt->method('execute')->willReturn(true);

            if (str_contains($sql, 'org_contract.contract_info')) {
                $stmt->method('fetch')->willReturn([
                    'contract_version' => 1,
                    'as_of' => '2026-11-29 02:30:00+00',
                    'org_migration_version' => 7,
                ]);
            } elseif (str_contains($sql, 'org_contract.kpis')) {
                $stmt->method('fetchAll')->willReturn([
                    ['kpi_key' => 'active_orders', 'label' => 'Active orders', 'value' => '4', 'as_of' => '2026-11-29 02:30:01+00'],
                ]);
            } elseif (str_contains($sql, 'org_contract.order_stage_counts')) {
                $stmt->method('fetchAll')->willReturn([
                    ['stage_key' => 'placed', 'stage_label' => 'Placed', 'mapped_group' => 'open', 'sort_order' => 10, 'order_count' => 3],
                ]);
            } elseif (str_contains($sql, 'org_contract.alerts')) {
                $stmt->method('fetchAll')->willReturn([
                    ['alert_type' => 'low_stock', 'severity' => 'warning', 'entity' => 'product_variant', 'entity_id' => 'v1', 'message' => 'Low stock: SKU-1', 'raised_at' => '2026-11-29 02:29:00+00'],
                ]);
            } elseif (str_contains($sql, 'org_contract.measures')) {
                $stmt->method('fetchAll')->willReturn([
                    ['measure_key' => 'temp_ok', 'label' => 'Cold chain OK', 'value' => '99.5', 'unit' => '%', 'as_of' => '2026-11-29 02:30:02+00'],
                ]);
            }

            return $stmt;
        });

        $logger = new Logger($this->logFile, 'debug');
        $factory = new OrganizationReaderFactory(
            new OrganizationReaderRepository($this->coreStubWithEncryptedReader($encoded, 'delta')),
            $this->config($appKey),
            $logger,
            static function (ConnectionString $connection, string $slug) use (&$connectCalls, $orgPdo): \PDO {
                $connectCalls++;
                return $orgPdo;
            },
        );
        $reader = new OrganizationContractReader($factory, $logger);

        $info = $reader->contractInfo('delta');
        $kpis = $reader->kpis('delta');
        $stages = $reader->orderStageCounts('delta');
        $alerts = $reader->alerts('delta');
        $measures = $reader->measures('delta');

        // Repeated calls must return memoized results without re-querying or reconnecting.
        $this->assertSame($info, $reader->contractInfo('delta'));
        $this->assertSame($kpis, $reader->kpis('delta'));
        $this->assertSame($stages, $reader->orderStageCounts('delta'));
        $this->assertSame($alerts, $reader->alerts('delta'));
        $this->assertSame($measures, $reader->measures('delta'));

        $this->assertSame(1, $connectCalls, 'Organization must be contacted at most once per request.');
        $this->assertCount(5, $queryCounts);
        foreach ($queryCounts as $sql => $count) {
            $this->assertSame(1, $count, 'Expected memoized single query for: ' . $sql);
        }

        $this->assertTrue($info->isOk());
        $this->assertSame(1, $info->data['contract_version']);
        $this->assertSame(7, $info->data['org_migration_version']);
        $this->assertSame('2026-11-29 02:30:00+00', $info->asOf);

        $this->assertTrue($kpis->isOk());
        $this->assertSame('active_orders', $kpis->data[0]['kpi_key']);
        $this->assertSame('4', $kpis->data[0]['value']);

        $this->assertTrue($stages->isOk());
        $this->assertSame('placed', $stages->data[0]['stage_key']);
        $this->assertSame(3, $stages->data[0]['order_count']);

        $this->assertTrue($alerts->isOk());
        $this->assertSame('low_stock', $alerts->data[0]['alert_type']);

        $this->assertTrue($measures->isOk());
        $this->assertSame('temp_ok', $measures->data[0]['measure_key']);
        $this->assertSame('99.5', $measures->data[0]['value']);
    }

    public function testOrganizationReaderExceptionNeverCarriesPreviousException(): void
    {
        $exception = new OrganizationReaderException('Organization reader connection failed.', \PDOException::class);

        $this->assertSame('Organization reader connection failed.', $exception->getMessage());
        $this->assertSame(\PDOException::class, $exception->causeClass);
        $this->assertNull($exception->getPrevious());
    }

    public function testExistingOrganizationRepositoriesNeverSelectReaderConnectionEncrypted(): void
    {
        $root = dirname(__DIR__, 2);
        $files = [
            'core/Repository/OrganizationRepository.php',
            'core/Repository/SuperAdminOrganizationRepository.php',
            'core/Repository/SuperAdminAuditRepository.php',
            'core/Repository/SuperAdminUserRepository.php',
            'core/Repository/SuperAdminPermissionRepository.php',
        ];

        foreach ($files as $relative) {
            $source = (string) file_get_contents($root . '/' . $relative);
            $this->assertStringNotContainsString('reader_connection_encrypted', $source, $relative . ' must not select reader_connection_encrypted');
            $this->assertDoesNotMatchRegularExpression('/SELECT\s+\*\s+FROM\s+organizations/i', $source, $relative . ' must not SELECT * FROM organizations');
        }
    }
}
