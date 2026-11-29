<?php

declare(strict_types=1);

namespace Gfh\Core\Console;

use Gfh\Core\App;
use Gfh\Core\Database\ConnectionString;
use Gfh\Core\Database\Database;
use Gfh\Core\Repository\OrganizationReaderRepository;
use Gfh\Core\Security\SecretBox;
use Gfh\Core\Service\AuditService;
use Gfh\Core\Service\OrganizationContractReader;
use Gfh\Core\Service\OrganizationReaderException;
use Gfh\Core\Service\OrganizationReaderFactory;

/**
 * php bin/set-org-reader.php --org=<slug> [--no-test]
 * php bin/set-org-reader.php --org=<slug> --clear
 *
 * Stores or clears the encrypted read-only gfh_reader connection URL for one organization in
 * organizations.reader_connection_encrypted and writes a core audit entry.
 *
 * The reader URL is read only from GFH_READER_URL or a hidden interactive prompt (never from a
 * command-line argument). Output never prints the URL, host, password, ciphertext, or raw PDO
 * exception messages.
 */
final class SetOrgReaderCommand extends Command
{
    /**
     * @param (\Closure(): string)|null                               $prompt       optional hidden-input callback used in tests
     * @param (\Closure(bool, string): void)|null                     $writer       optional output sink ($isError, $message) used in tests
     * @param (\Closure(ConnectionString, string): int)|null          $readerTester optional contract_version probe used in tests
     */
    public function __construct(
        App $app,
        private readonly ?\PDO $coreConnection = null,
        private readonly ?\Closure $prompt = null,
        private readonly ?\Closure $writer = null,
        private readonly ?\Closure $readerTester = null,
    ) {
        parent::__construct($app);
    }

    public function run(array $argv): int
    {
        try {
            $options = Arguments::parse($argv, ['org', 'clear', 'no-test', 'help']);
        } catch (\InvalidArgumentException $exception) {
            $this->err($exception->getMessage());
            $this->usage();

            return 2;
        }

        if (isset($options['org']) && !is_string($options['org'])) {
            $this->err('Option --org needs a value: --org=<slug>');

            return 2;
        }

        foreach (['clear', 'no-test', 'help'] as $flag) {
            if (isset($options[$flag]) && $options[$flag] !== true) {
                $this->err(sprintf('Option --%s does not take a value.', $flag));

                return 2;
            }
        }

        if (isset($options['help'])) {
            $this->usage();

            return 0;
        }

        if (!isset($options['org']) || trim((string) $options['org']) === '') {
            $this->usage();

            return 2;
        }

        if (isset($options['clear']) && isset($options['no-test'])) {
            $this->err('Option --no-test cannot be used with --clear.');

            return 2;
        }

        $slug = trim((string) $options['org']);

        if (isset($options['clear'])) {
            return $this->runClear($slug);
        }

        return $this->runSet($slug, !isset($options['no-test']));
    }

    private function runClear(string $slug): int
    {
        try {
            $core = $this->core();
            $repository = new OrganizationReaderRepository($core);
            $organization = $repository->findOrganizationBySlug($slug);
            if ($organization === null) {
                $this->err(sprintf('No organization with the slug "%s" is registered.', $slug));

                return 1;
            }

            $previousLabel = $this->safePreviousReaderLabel($repository, $slug);
            $audit = new AuditService($core);

            Database::transaction($core, static function () use ($repository, $audit, $organization, $previousLabel): void {
                $repository->clearEncryptedReader($organization['id']);
                $audit->core(
                    'organization.reader_cleared',
                    null,
                    $organization['id'],
                    'organization',
                    $organization['id'],
                    [
                        'slug' => $organization['slug'],
                        'reader' => $previousLabel,
                    ],
                );
            });
        } catch (\Throwable) {
            $this->err(sprintf('Could not clear the reader connection for "%s".', $slug));

            return 1;
        }

        $this->out(sprintf('Cleared reader connection for "%s" (slug %s).', $organization['name'], $organization['slug']));

        return 0;
    }

    private function runSet(string $slug, bool $shouldTest): int
    {
        try {
            $core = $this->core();
            $repository = new OrganizationReaderRepository($core);
            $organization = $repository->findOrganizationBySlug($slug);
            if ($organization === null) {
                $this->err(sprintf('No organization with the slug "%s" is registered.', $slug));

                return 1;
            }

            $connection = ConnectionString::parse($this->readerUrl());
            OrganizationReaderFactory::assertAllowedReaderUser($connection->user);
        } catch (\InvalidArgumentException $exception) {
            $this->err('Could not set reader connection: ' . $exception->getMessage());

            return 1;
        } catch (\Throwable) {
            $this->err(sprintf('Could not set reader connection for "%s".', $slug));

            return 1;
        }

        if ($shouldTest) {
            $this->out(sprintf('Testing reader connection for %s ...', $organization['slug']));

            try {
                $contractVersion = $this->readerTester !== null
                    ? ($this->readerTester)($connection, $organization['slug'])
                    : $this->probeContractVersion($connection, $organization['slug']);
            } catch (OrganizationReaderException) {
                $this->err(sprintf('  failed: could not connect to or query org_contract.contract_info for "%s".', $organization['slug']));

                return 1;
            } catch (\Throwable) {
                $this->err(sprintf('  failed: could not verify org_contract.contract_info for "%s".', $organization['slug']));

                return 1;
            }

            if ($contractVersion !== OrganizationContractReader::SUPPORTED_CONTRACT_VERSION) {
                $this->err(sprintf(
                    '  failed: contract version %d is not supported (expected %d).',
                    $contractVersion,
                    OrganizationContractReader::SUPPORTED_CONTRACT_VERSION,
                ));

                return 1;
            }

            $this->out(sprintf('  passed (contract version %d)', $contractVersion));
        }

        try {
            $secrets = SecretBox::fromConfig($this->app->config());
            $encoded = OrganizationReaderFactory::encodeCiphertext($secrets->encrypt($connection->toUrl()));
            $audit = new AuditService($core);

            Database::transaction($core, static function () use ($repository, $audit, $organization, $encoded, $connection): void {
                $repository->setEncryptedReader($organization['id'], $encoded);
                $audit->core(
                    'organization.reader_set',
                    null,
                    $organization['id'],
                    'organization',
                    $organization['id'],
                    [
                        'slug' => $organization['slug'],
                        'reader' => $connection->describe(),
                    ],
                );
            });
        } catch (\Throwable) {
            $this->err(sprintf('Could not save the encrypted reader connection for "%s".', $organization['slug']));

            return 1;
        }

        $this->out(sprintf('Saved encrypted reader connection for "%s" (slug %s).', $organization['name'], $organization['slug']));

        return 0;
    }

    private function probeContractVersion(ConnectionString $connection, string $slug): int
    {
        $pdo = OrganizationReaderFactory::openConnection($connection, $slug);

        try {
            $statement = $pdo->prepare('SELECT contract_version FROM org_contract.contract_info LIMIT 1');
            $statement->execute();
            $version = $statement->fetchColumn();
        } catch (\Throwable $exception) {
            throw new OrganizationReaderException(
                'Could not read org_contract.contract_info.',
                $exception::class,
            );
        }

        if ($version === false || $version === null) {
            return 0;
        }

        return (int) $version;
    }

    /**
     * Best-effort safe user@host:port/database label of the previously stored reader URL for audit detail on --clear.
     * Never fails --clear if the previous ciphertext is missing, corrupted, or encrypted with an older key.
     */
    private function safePreviousReaderLabel(OrganizationReaderRepository $repository, string $slug): ?string
    {
        try {
            $existing = $repository->findEncryptedReaderBySlug($slug);
            if ($existing === null || $existing['reader_connection_encrypted'] === null) {
                return null;
            }

            $binary = OrganizationReaderFactory::decodeCiphertext($existing['reader_connection_encrypted']);
            $plainUrl = SecretBox::fromConfig($this->app->config())->decrypt($binary);

            return ConnectionString::parse($plainUrl)->describe();
        } catch (\Throwable) {
            return null;
        }
    }

    private function core(): \PDO
    {
        if ($this->coreConnection !== null) {
            return $this->coreConnection;
        }

        return (new Database($this->app->config()))->coreMigrator();
    }

    private function readerUrl(): string
    {
        $fromEnvironment = getenv('GFH_READER_URL');
        if (is_string($fromEnvironment) && trim($fromEnvironment) !== '') {
            return trim($fromEnvironment);
        }

        if ($this->prompt !== null) {
            $line = ($this->prompt)();
            if (is_string($line) && trim($line) !== '') {
                return trim($line);
            }
        }

        if (defined('STDIN') && stream_isatty(STDIN)) {
            $line = $this->readHiddenReaderUrl();
            if (trim($line) !== '') {
                return trim($line);
            }
        }

        throw new \InvalidArgumentException('No reader URL given. Set GFH_READER_URL or run interactively to enter it at the hidden prompt.');
    }

    private function readHiddenReaderUrl(): string
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $script = '$s = Read-Host -AsSecureString -Prompt "Reader URL (input hidden)"; '
                . '$b = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($s); '
                . 'try { [Console]::Out.Write([Runtime.InteropServices.Marshal]::PtrToStringAuto($b)) } '
                . 'finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($b) }';

            $process = proc_open(
                ['powershell', '-NoProfile', '-Command', $script],
                [0 => STDIN, 1 => ['pipe', 'w'], 2 => STDERR],
                $pipes,
            );
            if (!is_resource($process)) {
                throw new \RuntimeException('Could not start a hidden terminal prompt; set GFH_READER_URL instead.');
            }

            $line = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $exit = proc_close($process);
            if ($exit !== 0 || !is_string($line)) {
                throw new \RuntimeException('Could not read from the hidden terminal prompt; set GFH_READER_URL instead.');
            }

            return $line;
        }

        fwrite(STDOUT, 'Reader URL (input hidden): ');
        $disabled = [];
        $code = 0;
        exec('stty -echo 2>/dev/null', $disabled, $code);
        if ($code !== 0) {
            fwrite(STDOUT, PHP_EOL);
            throw new \RuntimeException('Could not hide terminal input; set GFH_READER_URL instead.');
        }

        try {
            $line = fgets(STDIN);
        } finally {
            exec('stty echo 2>/dev/null');
            fwrite(STDOUT, PHP_EOL);
        }

        return is_string($line) ? $line : '';
    }

    protected function out(string $message): void
    {
        if ($this->writer !== null) {
            ($this->writer)(false, $message);

            return;
        }

        parent::out($message);
    }

    protected function err(string $message): void
    {
        if ($this->writer !== null) {
            ($this->writer)(true, $message);

            return;
        }

        parent::err($message);
    }

    private function usage(): void
    {
        $this->out('Usage:');
        $this->out('  php bin/set-org-reader.php --org=<slug> [--no-test]');
        $this->out('  php bin/set-org-reader.php --org=<slug> --clear');
        $this->out('Options:');
        $this->out('  --org=<slug>   registered organization slug');
        $this->out('  --no-test      store without testing org_contract.contract_info first');
        $this->out('  --clear        remove the stored reader connection for this organization');
        $this->out('Reader URL input (never passed on the command line):');
        $this->out('  Set GFH_READER_URL in the environment, or enter it at the hidden prompt.');
        $this->out('  Username must be gfh_reader or start with gfh_reader.');
    }
}
