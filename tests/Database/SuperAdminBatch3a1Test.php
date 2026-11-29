<?php

declare(strict_types=1);

namespace Gfh\Tests\Database;

use Gfh\Core\App;
use Gfh\Core\Console\SetOrgReaderCommand;
use Gfh\Core\Database\ConnectionString;
use Gfh\Core\Repository\OrganizationReaderRepository;
use Gfh\Core\Repository\SuperAdminOrganizationRepository;
use Gfh\Core\Security\SecretBox;
use Gfh\Core\Service\OrganizationContractReader;
use Gfh\Core\Service\OrganizationContractResult;
use Gfh\Core\Service\OrganizationReaderFactory;
use Gfh\Core\Support\Logger;
use Gfh\Core\Support\Services;
use Gfh\Tests\Support\DatabaseTestCase;

/**
 * Batch SA.3a-1 database tests:
 * - Core migration 0003 (organizations.reader_connection_encrypted text NULL) and gfh_core_app SELECT privilege.
 * - bin/set-org-reader.php (SetOrgReaderCommand): validation, non-reader refusal, encryption, audit log, --clear,
 *   secret redaction in CLI output/logs/audit.
 * - OrganizationReaderFactory & OrganizationContractReader: not_connected, unreachable (closed port + 2s timeout +
 *   corrupt ciphertext), contract_mismatch (stubbed), memoization, Services registration (never using app connection).
 * - Live gfh_reader tests against gfh_org_test (when GFH_TEST_READER_URL is set): ok state on all five org_contract
 *   views, read-only session (default_transaction_read_only = on, statement_timeout = 5s, INSERT/UPDATE refused), and
 *   schema isolation (reading tables outside org_contract is refused).
 */
final class SuperAdminBatch3a1Test extends DatabaseTestCase
{
    private string $tempRoot = '';
    private App $tempApp;
    private string|false $previousReaderUrl = false;
    private string $appKey = '';
    /** @var list<string> */
    private array $cliLines = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousReaderUrl = getenv('GFH_READER_URL');
        putenv('GFH_READER_URL');

        $this->appKey = 'base64:' . base64_encode(random_bytes(32));
        $this->tempRoot = sys_get_temp_dir() . '/gfh-sa3a1-' . bin2hex(random_bytes(4));
        mkdir($this->tempRoot . '/storage/logs', 0777, true);
        file_put_contents(
            $this->tempRoot . '/.env',
            "APP_ENV=testing\nLOG_LEVEL=debug\nAPP_KEY={$this->appKey}\n",
        );

        $this->tempApp = App::boot($this->tempRoot);
        restore_error_handler();
        restore_exception_handler();
    }

    protected function tearDown(): void
    {
        putenv($this->previousReaderUrl === false ? 'GFH_READER_URL' : 'GFH_READER_URL=' . $this->previousReaderUrl);
        if ($this->tempRoot !== '' && is_dir($this->tempRoot)) {
            self::removeTree($this->tempRoot);
        }
        parent::tearDown();
    }

    private static function removeTree(string $path): void
    {
        if (!is_dir($path) || is_link($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $child = $path . '/' . $name;
            is_dir($child) && !is_link($child) ? self::removeTree($child) : @unlink($child);
        }
        @rmdir($path);
    }

    /** @param list<string> $arguments */
    private function runSetReader(array $arguments, ?string $envUrl = null, ?\Closure $prompt = null, ?\Closure $tester = null): int
    {
        if ($envUrl !== null) {
            putenv('GFH_READER_URL=' . $envUrl);
        } else {
            putenv('GFH_READER_URL');
        }

        $this->cliLines = [];
        $command = new SetOrgReaderCommand(
            $this->tempApp,
            $this->core,
            $prompt,
            function (bool $isError, string $line): void {
                $this->cliLines[] = ($isError ? 'ERR: ' : 'OUT: ') . $line;
            },
            $tester,
        );

        return $command->run(['bin/set-org-reader.php', ...$arguments]);
    }

    private function cliOutput(): string
    {
        return implode("\n", $this->cliLines);
    }

    private function readAppLog(): string
    {
        $logFile = $this->tempRoot . '/storage/logs/app.log';

        return is_file($logFile) ? (string) file_get_contents($logFile) : '';
    }

    private function rawReaderColumn(string $organizationId): ?string
    {
        $statement = $this->core->prepare('SELECT reader_connection_encrypted FROM organizations WHERE id = :id');
        $statement->execute(['id' => $organizationId]);
        $value = $statement->fetchColumn();

        return is_string($value) ? $value : null;
    }

    private function unusedLocalPort(): int
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if (!is_resource($socket)) {
            return 59999;
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $pos = strrpos($name, ':');

        return $pos === false ? 59999 : (int) substr($name, $pos + 1);
    }

    // ------------------------------------------------------------------ migration & grants

    public function testMigrationAddsNullableTextReaderColumnAndExistingQueriesDoNotSelectIt(): void
    {
        $columnStmt = $this->core->query(
            "SELECT data_type, is_nullable FROM information_schema.columns "
            . "WHERE table_schema = 'public' AND table_name = 'organizations' AND column_name = 'reader_connection_encrypted'",
        );
        $column = $columnStmt !== false ? $columnStmt->fetch() : false;

        $this->assertIsArray($column);
        $this->assertSame('text', $column['data_type']);
        $this->assertSame('YES', $column['is_nullable']);

        // Verify gfh_core_app can SELECT reader_connection_encrypted and still cannot UPDATE connection_encrypted (PM.1 grants column-level UPDATE on status and reader_connection_encrypted).
        $roleExists = (bool) $this->core->query("SELECT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gfh_core_app')")->fetchColumn();
        if ($roleExists) {
            $canSelect = (bool) $this->core->query("SELECT has_column_privilege('gfh_core_app', 'organizations', 'reader_connection_encrypted', 'SELECT')")->fetchColumn();
            $canUpdateAppConn = (bool) $this->core->query("SELECT has_column_privilege('gfh_core_app', 'organizations', 'connection_encrypted', 'UPDATE')")->fetchColumn();
            $this->assertTrue($canSelect, 'gfh_core_app must be able to SELECT organizations.reader_connection_encrypted.');
            $this->assertFalse($canUpdateAppConn, 'gfh_core_app must NOT be able to UPDATE organizations.connection_encrypted.');
        }

        // Existing SuperAdminOrganizationRepository must never return reader_connection_encrypted.
        $org = $this->kit->organization('sa3a1-iso-' . bin2hex(random_bytes(2)));
        $saRow = (new SuperAdminOrganizationRepository($this->core))->findBySlug($org->slug);
        $this->assertIsArray($saRow);
        $this->assertArrayNotHasKey('reader_connection_encrypted', $saRow);
        $this->assertArrayNotHasKey('connection_encrypted', $saRow);
    }

    // ------------------------------------------------------------------ CLI: validation, secrets, encryption, audit, clear

    public function testCliRefusesUrlArgumentNonReaderUsernamesAndInvalidUrlsWithoutLeakingSecrets(): void
    {
        $org = $this->kit->organization('sa3a1-ref-' . bin2hex(random_bytes(2)));
        $secretPass = 'CliSecretPass77!';
        $secretHost = 'refused-host.example.test';

        // 1. Passing URL as a CLI flag must be refused (exit 2) without echoing the secret.
        $exitArg = $this->runSetReader([
            '--org=' . $org->slug,
            '--url=postgresql://gfh_reader:' . $secretPass . '@' . $secretHost . ':5432/gfh_org_test',
        ]);
        $this->assertSame(2, $exitArg);
        $this->assertStringNotContainsString($secretPass, $this->cliOutput());
        $this->assertStringNotContainsString($secretHost, $this->cliOutput());
        $this->assertStringNotContainsString('postgresql://', $this->cliOutput());

        // 2. Non-reader usernames (gfh_app, gfh_migrator, postgres) must be refused without saving or auditing.
        foreach (['gfh_app', 'gfh_migrator', 'postgres', 'gfh_reader.'] as $badUser) {
            $badUrl = sprintf('postgresql://%s:%s@%s:5432/gfh_org_test?sslmode=require', $badUser, rawurlencode($secretPass), $secretHost);
            $exit = $this->runSetReader(['--org=' . $org->slug, '--no-test'], $badUrl);

            $this->assertSame(1, $exit, 'Expected refusal for user ' . $badUser);
            $this->assertStringNotContainsString($secretPass, $this->cliOutput());
            $this->assertStringNotContainsString($secretHost, $this->cliOutput());
            $this->assertStringNotContainsString('postgresql://', $this->cliOutput());
            $this->assertNull($this->rawReaderColumn($org->id));
        }

        // 3. Invalid URL must be refused without echoing the secret.
        $exitInvalid = $this->runSetReader(['--org=' . $org->slug, '--no-test'], 'mysql://gfh_reader:' . $secretPass . '@' . $secretHost . '/db');
        $this->assertSame(1, $exitInvalid);
        $this->assertStringNotContainsString($secretPass, $this->cliOutput());
        $this->assertStringNotContainsString($secretHost, $this->cliOutput());
        $this->assertNull($this->rawReaderColumn($org->id));
        $this->assertSame(0, $this->countAudit('organization.reader_set'));
    }

    public function testCliStoresEncryptedReaderUrlWritesSafeAuditEntryAndClearsIt(): void
    {
        $org = $this->kit->organization('sa3a1-cli-' . bin2hex(random_bytes(2)));
        $secretPass = 'VerySecretReader99#';
        $secretHost = 'pooler.example.test';
        $readerUrl = 'postgresql://gfh_reader.projref42:' . rawurlencode($secretPass) . '@' . $secretHost . ':6543/postgres?sslmode=require';

        $exitSet = $this->runSetReader(['--org=' . $org->slug, '--no-test'], $readerUrl);
        $this->assertSame(0, $exitSet, $this->cliOutput());

        // Stored ciphertext must be encrypted and decrypt back to the normalized URL.
        $stored = $this->rawReaderColumn($org->id);
        $this->assertNotNull($stored);
        $this->assertNotSame($readerUrl, $stored);
        $this->assertStringNotContainsString($secretPass, $stored);
        $this->assertStringNotContainsString($secretHost, $stored);

        $decrypted = SecretBox::fromEncodedKey($this->appKey)->decrypt(
            OrganizationReaderFactory::decodeCiphertext($stored),
        );
        $this->assertSame(ConnectionString::parse($readerUrl)->toUrl(), $decrypted);

        // CLI output must never contain URL, host, password, or ciphertext.
        $setOutput = $this->cliOutput();
        $this->assertStringNotContainsString($secretPass, $setOutput);
        $this->assertStringNotContainsString($secretHost, $setOutput);
        $this->assertStringNotContainsString('postgresql://', $setOutput);
        $this->assertStringNotContainsString($stored, $setOutput);

        // Audit entry: organization.reader_set, actor none, safe slug + user@host:port/database detail, no secret.
        $auditStmt = $this->core->prepare(
            "SELECT actor_user_id, organization_id, entity, entity_id, detail::text AS detail "
            . "FROM audit_log WHERE action = 'organization.reader_set' AND organization_id = :org_id",
        );
        $auditStmt->execute(['org_id' => $org->id]);
        $setAudit = $auditStmt->fetch();
        $this->assertIsArray($setAudit);
        $this->assertNull($setAudit['actor_user_id']);
        $this->assertSame('organization', $setAudit['entity']);
        $this->assertSame($org->id, $setAudit['entity_id']);
        $this->assertStringNotContainsString($secretPass, (string) $setAudit['detail']);
        $this->assertStringNotContainsString($stored, (string) $setAudit['detail']);

        $decodedDetail = json_decode((string) $setAudit['detail'], true);
        $this->assertIsArray($decodedDetail);
        $this->assertSame($org->slug, $decodedDetail['slug']);
        $this->assertSame('gfh_reader.projref42@pooler.example.test:6543/postgres', $decodedDetail['reader']);

        // --clear removes the encrypted value and audits organization.reader_cleared.
        $exitClear = $this->runSetReader(['--org=' . $org->slug, '--clear']);
        $this->assertSame(0, $exitClear, $this->cliOutput());
        $this->assertNull($this->rawReaderColumn($org->id));

        $clearOutput = $this->cliOutput();
        $this->assertStringNotContainsString($secretPass, $clearOutput);
        $this->assertStringNotContainsString($secretHost, $clearOutput);
        $this->assertStringNotContainsString($stored, $clearOutput);

        $clearStmt = $this->core->prepare(
            "SELECT actor_user_id, detail::text AS detail FROM audit_log "
            . "WHERE action = 'organization.reader_cleared' AND organization_id = :org_id",
        );
        $clearStmt->execute(['org_id' => $org->id]);
        $clearAudit = $clearStmt->fetch();
        $this->assertIsArray($clearAudit);
        $this->assertNull($clearAudit['actor_user_id']);
        $this->assertStringNotContainsString($secretPass, (string) $clearAudit['detail']);
        $clearDetail = json_decode((string) $clearAudit['detail'], true);
        $this->assertIsArray($clearDetail);
        $this->assertSame($org->slug, $clearDetail['slug']);
        $this->assertSame('gfh_reader.projref42@pooler.example.test:6543/postgres', $clearDetail['reader']);
    }

    // ------------------------------------------------------------------ Reader states, timeout, memoization, Services

    public function testReaderStatesNotConnectedUnreachableClosedPortTimeoutContractMismatchAndMemoization(): void
    {
        $slugNone = 'sa3a1-none-' . bin2hex(random_bytes(2));
        $this->kit->organization($slugNone);

        $logger = new Logger($this->tempRoot . '/storage/logs/app.log', 'debug');
        $repo = new OrganizationReaderRepository($this->core);
        $factory = new OrganizationReaderFactory($repo, $this->tempApp->config(), $logger);
        $reader = new OrganizationContractReader($factory, $logger);

        // 1. not_connected
        $notConnected = $reader->contractInfo($slugNone);
        $this->assertSame(OrganizationContractResult::STATE_NOT_CONNECTED, $notConnected->state);
        $this->assertSame('Not connected', $notConnected->label);
        $this->assertNull($notConnected->data);
        $this->assertNull($notConnected->asOf);

        // 2. unreachable against a closed local port (honors 2-second timeout, logs only exception class + slug)
        $orgDown = $this->kit->organization('sa3a1-down-' . bin2hex(random_bytes(2)));
        $closedPort = $this->unusedLocalPort();
        $secretPass = 'ClosedPortSecret55!';
        $closedUrl = sprintf('postgresql://gfh_reader:%s@127.0.0.1:%d/gfh_org_test?sslmode=disable', rawurlencode($secretPass), $closedPort);
        $this->assertSame(0, $this->runSetReader(['--org=' . $orgDown->slug, '--no-test'], $closedUrl));

        $started = microtime(true);
        $downInfo = $reader->contractInfo($orgDown->slug);
        $elapsed = microtime(true) - $started;

        $this->assertSame(OrganizationContractResult::STATE_UNREACHABLE, $downInfo->state);
        $this->assertSame('Unreachable or paused', $downInfo->label);
        $this->assertNull($downInfo->data);
        $this->assertNull($downInfo->asOf);
        $this->assertLessThan(4.5, $elapsed, 'Connect attempt must honor the 2-second timeout cap.');

        // Calling other methods on the same request must reuse the memoized failure without logging again.
        $logBefore = $this->readAppLog();
        $downKpis = $reader->kpis($orgDown->slug);
        $downAlerts = $reader->alerts($orgDown->slug);
        $this->assertSame(OrganizationContractResult::STATE_UNREACHABLE, $downKpis->state);
        $this->assertSame(OrganizationContractResult::STATE_UNREACHABLE, $downAlerts->state);
        $this->assertSame($logBefore, $this->readAppLog(), 'Memoized unreachable org must not be contacted or logged again.');

        $this->assertStringContainsString('"organization":"' . $orgDown->slug . '"', $logBefore);
        $this->assertStringContainsString('"exception":"PDOException"', $logBefore);
        $this->assertStringNotContainsString($secretPass, $logBefore);
        $this->assertStringNotContainsString('127.0.0.1', $logBefore);
        $this->assertStringNotContainsString('postgresql://', $logBefore);

        // 3. contract_mismatch (stubbed connector returning contract_version = 2)
        $orgMismatch = $this->kit->organization('sa3a1-mm-' . bin2hex(random_bytes(2)));
        $this->assertSame(0, $this->runSetReader(['--org=' . $orgMismatch->slug, '--no-test'], $closedUrl));

        $connectCount = 0;
        $stubPdo = $this->createStub(\PDO::class);
        $stubStmt = $this->createStub(\PDOStatement::class);
        $stubStmt->method('execute')->willReturn(true);
        $stubStmt->method('fetch')->willReturn([
            'contract_version' => 99,
            'as_of' => '2026-11-29 03:00:00+00',
            'org_migration_version' => 7,
        ]);
        $stubPdo->method('prepare')->willReturn($stubStmt);

        $mismatchFactory = new OrganizationReaderFactory(
            $repo,
            $this->tempApp->config(),
            $logger,
            static function () use (&$connectCount, $stubPdo): \PDO {
                $connectCount++;
                return $stubPdo;
            },
        );
        $mismatchReader = new OrganizationContractReader($mismatchFactory, $logger);

        $this->assertSame(OrganizationContractResult::STATE_CONTRACT_MISMATCH, $mismatchReader->contractInfo($orgMismatch->slug)->state);
        $this->assertSame(OrganizationContractResult::STATE_CONTRACT_MISMATCH, $mismatchReader->kpis($orgMismatch->slug)->state);
        $this->assertSame(OrganizationContractResult::STATE_CONTRACT_MISMATCH, $mismatchReader->measures($orgMismatch->slug)->state);
        $this->assertSame(1, $connectCount);
    }

    public function testServicesRegistersReaderServicesAndNeverUsesAppConnection(): void
    {
        $org = $this->kit->organization('sa3a1-svc-' . bin2hex(random_bytes(2)));
        $appConnectionCalls = 0;

        $services = new Services(
            $this->tempApp,
            false,
            $this->core,
            null,
            null,
            null,
            static function () use (&$appConnectionCalls): \PDO {
                $appConnectionCalls++;
                throw new \RuntimeException('Super Admin reader must never use the app connection.');
            },
        );

        $factory = $services->organizationReaderFactory();
        $reader = $services->organizationContractReader();

        $this->assertSame($factory, $services->organizationReaderFactory());
        $this->assertSame($reader, $services->organizationContractReader());

        $result = $reader->contractInfo($org->slug);
        $this->assertSame(OrganizationContractResult::STATE_NOT_CONNECTED, $result->state);
        $this->assertSame(0, $appConnectionCalls);
    }

    // ------------------------------------------------------------------ Live gfh_reader against gfh_org_test

    public function testLiveGfhReaderReadsContractViewsEnforcesReadOnlyAndBlocksPublicSchema(): void
    {
        $readerUrl = getenv('GFH_TEST_READER_URL');
        if (!is_string($readerUrl) || trim($readerUrl) === '') {
            $this->markTestSkipped('Set GFH_TEST_READER_URL to run live gfh_reader tests against gfh_org_test (see docs/testing.md).');
        }

        $parsed = ConnectionString::parse($readerUrl);
        if (!str_ends_with($parsed->database, '_test')) {
            $this->fail(sprintf('Refusing to run reader tests against "%s": GFH_TEST_READER_URL must point to a _test database.', $parsed->database));
        }
        $this->assertTrue(OrganizationReaderFactory::isAllowedReaderUser($parsed->user), 'GFH_TEST_READER_URL must use gfh_reader or gfh_reader.<ref>.');

        $org = $this->kit->organization('sa3a1-live-' . bin2hex(random_bytes(2)));

        // 1. CLI live test (without --no-test) connects, verifies contract_version = 1, and stores encrypted URL without leaking secrets.
        $exit = $this->runSetReader(['--org=' . $org->slug], $readerUrl);
        $this->assertSame(0, $exit, $this->cliOutput());
        $output = $this->cliOutput();
        $this->assertStringContainsString('passed (contract version 1)', $output);
        $this->assertStringNotContainsString($readerUrl, $output);
        $this->assertStringNotContainsString($parsed->host, $output);
        if ($parsed->password !== '') {
            $this->assertStringNotContainsString($parsed->password, $output);
        }

        // 2. OrganizationContractReader returns ok on all five views with memoized single connection.
        $connectCount = 0;
        $logger = new Logger($this->tempRoot . '/storage/logs/app.log', 'debug');
        $factory = new OrganizationReaderFactory(
            new OrganizationReaderRepository($this->core),
            $this->tempApp->config(),
            $logger,
            static function (ConnectionString $connection, string $slug) use (&$connectCount): \PDO {
                $connectCount++;

                return OrganizationReaderFactory::openConnection($connection, $slug);
            },
        );
        $reader = new OrganizationContractReader($factory, $logger);

        $info = $reader->contractInfo($org->slug);
        $kpis = $reader->kpis($org->slug);
        $stages = $reader->orderStageCounts($org->slug);
        $alerts = $reader->alerts($org->slug);
        $measures = $reader->measures($org->slug);
        $kpisAgain = $reader->kpis($org->slug);

        $this->assertSame(1, $connectCount, 'Live gfh_reader must contact the organization at most once per request.');
        $this->assertSame($kpis, $kpisAgain);

        foreach ([$info, $kpis, $stages, $alerts, $measures] as $result) {
            $this->assertSame(OrganizationContractResult::STATE_OK, $result->state);
            $this->assertNotNull($result->asOf);
            $this->assertIsArray($result->data);
        }

        $this->assertSame(1, $info->data['contract_version']);
        $this->assertGreaterThanOrEqual(5, $info->data['org_migration_version']);
        $kpiKeys = array_column($kpis->data, 'kpi_key');
        $this->assertContains('active_orders', $kpiKeys);
        $this->assertContains('open_purchase_orders', $kpiKeys);

        // 3. Direct session verification: read-only, 5000ms statement_timeout, INSERT/UPDATE fail, public schema blocked.
        $pdo = OrganizationReaderFactory::openConnection($parsed, $org->slug);

        $readOnly = (string) $pdo->query('SHOW default_transaction_read_only')->fetchColumn();
        $stmtTimeout = (string) $pdo->query('SHOW statement_timeout')->fetchColumn();
        $this->assertSame('on', $readOnly);
        $this->assertSame('5s', $stmtTimeout);

        foreach ([
            "INSERT INTO public.brands (name) VALUES ('sa3a1-should-fail')",
            "UPDATE public.settings SET value = '{}'::jsonb WHERE key = 'sa3a1-none'",
            'SELECT id FROM public.products LIMIT 1',
            'SELECT version FROM public.schema_migrations LIMIT 1',
        ] as $forbiddenSql) {
            try {
                $pdo->exec($forbiddenSql);
                $this->fail('Expected gfh_reader to refuse: ' . $forbiddenSql);
            } catch (\PDOException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
