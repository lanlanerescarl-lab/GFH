<?php

declare(strict_types=1);

namespace Gfh\Core\Service;

use Gfh\Core\Config\Config;
use Gfh\Core\Database\ConnectionString;
use Gfh\Core\Repository\OrganizationReaderRepository;
use Gfh\Core\Security\SecretBox;
use Gfh\Core\Security\SecretBoxException;
use Gfh\Core\Support\Logger;

/**
 * Decrypts an organization's stored reader URL in memory per request and opens a read-only
 * PDO connection as gfh_reader (or gfh_reader.<project-ref>) with strict timeouts.
 *
 * Security and isolation rules:
 * - Never reads organizations.connection_encrypted and never uses the app connection.
 * - Refuses any username other than "gfh_reader" or "gfh_reader.<suffix>".
 * - Memoizes each organization's connection outcome per request so an organization is
 *   contacted at most once per page load.
 * - Never logs or returns a PDO/driver exception message, DSN, host, password, or ciphertext:
 *   logs only the exception class and the organization slug.
 */
final class OrganizationReaderFactory
{
    public const CONNECT_TIMEOUT_SECONDS = 2;
    public const STATEMENT_TIMEOUT_MS = 5000;
    public const READER_USER_EXACT = 'gfh_reader';
    public const READER_USER_PREFIX = 'gfh_reader.';

    /** @var array<string, array{state: string, pdo: ?\PDO}> */
    private array $connections = [];

    private ?SecretBox $secrets = null;

    /**
     * @param (\Closure(ConnectionString, string): \PDO)|null $connector optional test-only connector
     */
    public function __construct(
        private readonly OrganizationReaderRepository $repository,
        private readonly Config $config,
        private readonly Logger $logger,
        private readonly ?\Closure $connector = null,
    ) {
    }

    /** Returns true only for "gfh_reader" or "gfh_reader.<non-empty-suffix>" (e.g. Supabase pooler usernames). */
    public static function isAllowedReaderUser(string $user): bool
    {
        if ($user === self::READER_USER_EXACT) {
            return true;
        }

        return str_starts_with($user, self::READER_USER_PREFIX)
            && strlen($user) > strlen(self::READER_USER_PREFIX);
    }

    /** @throws \InvalidArgumentException when the username is not an allowed reader login */
    public static function assertAllowedReaderUser(string $user): void
    {
        if (!self::isAllowedReaderUser($user)) {
            throw new \InvalidArgumentException(
                'The reader username must be "gfh_reader" or start with "gfh_reader." so an application login can never be stored as the reader.',
            );
        }
    }

    /** Encodes raw SecretBox bytes as UTF-8 text for organizations.reader_connection_encrypted. */
    public static function encodeCiphertext(string $binaryCiphertext): string
    {
        return base64_encode($binaryCiphertext);
    }

    /**
     * Decodes UTF-8 text from organizations.reader_connection_encrypted back into raw SecretBox bytes.
     *
     * @throws SecretBoxException when the stored text is not valid base64
     */
    public static function decodeCiphertext(string $storedText): string
    {
        $decoded = base64_decode(trim($storedText), true);
        if ($decoded === false || $decoded === '') {
            throw new SecretBoxException('The stored reader secret is not valid base64.');
        }

        return $decoded;
    }

    /**
     * Opens a read-only PostgreSQL PDO connection with a 2-second connect timeout, native prepared
     * statements, 5-second statement_timeout, and default_transaction_read_only = on.
     *
     * @throws OrganizationReaderException on any connection or session-setup failure (safe message only)
     */
    public static function openConnection(ConnectionString $connection, string $slug = 'org'): \PDO
    {
        if (!extension_loaded('pdo_pgsql')) {
            throw new OrganizationReaderException(
                'The pdo_pgsql PHP extension is not enabled.',
                \RuntimeException::class,
            );
        }

        self::assertAllowedReaderUser($connection->user);

        // Pass connect_timeout in both the libpq DSN and PDO::ATTR_TIMEOUT so every platform honors the 2s cap.
        $dsn = $connection->dsn() . ';connect_timeout=' . self::CONNECT_TIMEOUT_SECONDS;
        $safeSlug = preg_replace('/[^a-z0-9\-]/', '', strtolower($slug)) ?: 'org';

        try {
            $pdo = new \PDO($dsn, $connection->user, $connection->password, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::ATTR_EMULATE_PREPARES => false,
                \PDO::ATTR_TIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
                \PDO::ATTR_PERSISTENT => PHP_SAPI !== 'cli',
            ]);

            $pdo->exec(
                "SET TIME ZONE 'UTC'; "
                . 'SET statement_timeout = ' . self::STATEMENT_TIMEOUT_MS . '; '
                . 'SET default_transaction_read_only = on; '
                . 'SET application_name = ' . $pdo->quote('gfh-sa-reader-' . $safeSlug),
            );

            return $pdo;
        } catch (\Throwable $exception) {
            // Never forward the PDO/driver exception message or previous exception (it can include a DSN).
            throw new OrganizationReaderException(
                'Organization reader connection failed.',
                $exception::class,
            );
        }
    }

    /**
     * Returns the memoized reader connection outcome for one organization slug in this request.
     *
     * @return array{state: string, pdo: ?\PDO}
     */
    public function open(string $slug): array
    {
        if (array_key_exists($slug, $this->connections)) {
            return $this->connections[$slug];
        }

        try {
            $row = $this->repository->findEncryptedReaderBySlug($slug);
        } catch (\Throwable $exception) {
            $this->logFailure($slug, $exception::class);

            return $this->connections[$slug] = [
                'state' => OrganizationContractResult::STATE_UNREACHABLE,
                'pdo' => null,
            ];
        }

        if ($row === null || $row['reader_connection_encrypted'] === null) {
            return $this->connections[$slug] = [
                'state' => OrganizationContractResult::STATE_NOT_CONNECTED,
                'pdo' => null,
            ];
        }

        try {
            $binary = self::decodeCiphertext($row['reader_connection_encrypted']);
            $plainUrl = $this->secrets()->decrypt($binary);
            $connection = ConnectionString::parse($plainUrl);
            self::assertAllowedReaderUser($connection->user);

            $pdo = $this->connector !== null
                ? ($this->connector)($connection, $slug)
                : self::openConnection($connection, $slug);

            return $this->connections[$slug] = [
                'state' => OrganizationContractResult::STATE_OK,
                'pdo' => $pdo,
            ];
        } catch (OrganizationReaderException $exception) {
            $this->logFailure($slug, $exception->causeClass);

            return $this->connections[$slug] = [
                'state' => OrganizationContractResult::STATE_UNREACHABLE,
                'pdo' => null,
            ];
        } catch (\Throwable $exception) {
            $this->logFailure($slug, $exception::class);

            return $this->connections[$slug] = [
                'state' => OrganizationContractResult::STATE_UNREACHABLE,
                'pdo' => null,
            ];
        }
    }

    private function secrets(): SecretBox
    {
        return $this->secrets ??= SecretBox::fromConfig($this->config);
    }

    private function logFailure(string $slug, string $exceptionClass): void
    {
        $this->logger->error('Organization reader connection failed.', [
            'organization' => $slug,
            'exception' => $exceptionClass,
        ]);
    }
}
