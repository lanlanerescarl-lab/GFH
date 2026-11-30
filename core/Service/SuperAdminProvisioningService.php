<?php

declare(strict_types=1);

namespace Gfh\Core\Service;

use Gfh\Core\Auth\StaffUser;
use Gfh\Core\Config\Config;
use Gfh\Core\Database\ConnectionString;
use Gfh\Core\Database\ConnectionTargetGuard;
use Gfh\Core\Database\Database;
use Gfh\Core\Extension\ExtensionManifest;
use Gfh\Core\Http\HttpException;
use Gfh\Core\Repository\OrganizationReaderRepository;
use Gfh\Core\Repository\OrganizationRepository;
use Gfh\Core\Repository\SuperAdminOrganizationRepository;
use Gfh\Core\Security\SecretBox;
use Gfh\Core\Support\Logger;
use Gfh\Core\Tenancy\Organization;
use Gfh\Core\View\BrandingCss;

/**
 * Core-only organization registration and setup verification service for the Super Admin console (PM.1).
 *
 * Enforces PermissionService::can($actor, null, 'organizations', 'edit') at the service level on every
 * operation. Validates identity, repository-defined feature keys, BrandingCss keys (with WCAG contrast
 * pair-drop reporting), and both connection URLs (gfh_app / gfh_reader role prefixes + ConnectionTargetGuard).
 * Tests both connections read-only (2s connect timeout, 5s statement timeout, default_transaction_read_only = on)
 * running only SELECT current_user, to_regclass, and SELECT on org_contract.contract_info. Registers the
 * organization in one core transaction with status = suspended, encrypted app and reader connections, and
 * one core audit event containing safe user@host:port/database labels (never passwords or ciphertexts).
 */
final class SuperAdminProvisioningService
{
    public const APP_USER_EXACT = 'gfh_app';
    public const APP_USER_PREFIX = 'gfh_app.';

    public const APP_STATE_OK = 'ok';
    public const APP_STATE_FAILED = 'failed';

    public const READER_STATE_READY = 'ready';
    public const READER_STATE_MIGRATIONS_PENDING = 'migrations_pending';
    public const READER_STATE_FAILED = 'failed';
    public const READER_STATE_NOT_CONNECTED = 'not_connected';

    public const READER_REASON_READY = 'ready';
    public const READER_REASON_MIGRATIONS_PENDING = 'migrations_pending';
    public const READER_REASON_CONTRACT_MISMATCH = 'contract_mismatch';
    public const READER_REASON_UNREACHABLE = 'unreachable';
    public const READER_REASON_NOT_CONNECTED = 'not_connected';

    public const BRANDING_COLORS = ['primary', 'primary_strong', 'background', 'ink'];
    public const BRANDING_FONTS = ['font_body', 'font_heading'];
    public const BRANDING_RADII = ['radius_card', 'radius_control'];
    public const BRANDING_KEYS = [
        'primary',
        'primary_strong',
        'background',
        'ink',
        'font_body',
        'font_heading',
        'radius_card',
        'radius_control',
    ];

    private const BRANDING_LABELS = [
        'primary' => 'Primary color',
        'primary_strong' => 'Strong primary color',
        'background' => 'Page background',
        'ink' => 'Body text color',
        'font_body' => 'Body font',
        'font_heading' => 'Heading font',
        'radius_card' => 'Card corner radius',
        'radius_control' => 'Control corner radius',
    ];

    private ?SecretBox $secrets = null;

    /**
     * @param (\Closure(ConnectionString, string): \PDO)|null $appConnector    optional test-only app connector
     * @param (\Closure(ConnectionString, string): \PDO)|null $readerConnector optional test-only reader connector
     */
    public function __construct(
        private readonly \PDO $core,
        private readonly OrganizationRepository $organizations,
        private readonly OrganizationReaderRepository $readerRepository,
        private readonly SuperAdminOrganizationRepository $superAdminOrganizations,
        private readonly OrganizationRegistry $registry,
        private readonly PermissionService $permissions,
        private readonly AuditService $audit,
        private readonly ConnectionTargetGuard $targetGuard,
        private readonly Config $config,
        private readonly Logger $logger,
        private readonly string $rootPath,
        private readonly ?\Closure $appConnector = null,
        private readonly ?\Closure $readerConnector = null,
    ) {
    }

    /** Returns true only for "gfh_app" or "gfh_app.<non-empty-suffix>". */
    public static function isAllowedAppUser(string $user): bool
    {
        if ($user === self::APP_USER_EXACT) {
            return true;
        }

        return str_starts_with($user, self::APP_USER_PREFIX)
            && strlen($user) > strlen(self::APP_USER_PREFIX);
    }

    /**
     * Discovers optional feature keys really defined by extensions/{key}/extension.json in this repository.
     * Extension folder keys use hyphens (e.g. care-notes) while organization_features stores underscores (care_notes),
     * matching ExtensionLoader::load().
     *
     * @return list<array{key: string, extension_key: string, name: string, description: string}>
     */
    public function availableFeatures(StaffUser $actor): array
    {
        $this->permissions->assert($actor, null, 'organizations', 'edit');

        return $this->discoverFeatures();
    }

    /**
     * Validates registration input and returns field errors plus normalized values.
     * Never echoes raw connection URLs or passwords in any error message.
     *
     * @param array<string, mixed> $input
     * @return array{
     *     errors: array<string, string>,
     *     normalized: array{
     *         name: string,
     *         short_name: string,
     *         slug: string,
     *         features: list<string>,
     *         branding: array<string, string>,
     *         app_connection: ?ConnectionString,
     *         reader_connection: ?ConnectionString,
     *     }
     * }
     * @throws HttpException 403 when the actor lacks organizations:edit
     */
    public function validate(StaffUser $actor, array $input): array
    {
        $this->permissions->assert($actor, null, 'organizations', 'edit');

        $errors = [];

        $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
        $nameLen = mb_strlen($name, 'UTF-8');
        if ($nameLen < 2 || $nameLen > 120) {
            $errors['name'] = 'Enter an organization name between 2 and 120 characters.';
        }

        $shortName = is_string($input['short_name'] ?? null) ? trim($input['short_name']) : '';
        $shortLen = mb_strlen($shortName, 'UTF-8');
        if ($shortLen < 1 || $shortLen > 30) {
            $errors['short_name'] = 'Enter a short name between 1 and 30 characters.';
        }

        $slug = is_string($input['slug'] ?? null) ? trim($input['slug']) : '';
        if (preg_match('/^[a-z][a-z0-9-]{1,30}[a-z0-9]$/', $slug) !== 1) {
            $errors['slug'] = 'The slug must be 3 to 32 characters: lower-case letters, digits and hyphens, starting with a letter and not ending with a hyphen.';
        } elseif (in_array($slug, OrganizationRegistry::RESERVED_SLUGS, true)) {
            $errors['slug'] = sprintf('"%s" is reserved and cannot be used as an organization slug.', $slug);
        } elseif ($this->organizations->findBySlug($slug) !== null) {
            $errors['slug'] = sprintf('An organization with the slug "%s" already exists.', $slug);
        }

        $allowedFeatureKeys = array_column($this->discoverFeatures(), 'key');
        $rawFeatures = $input['features'] ?? [];
        $features = [];
        if (!is_array($rawFeatures)) {
            $errors['features'] = 'Choose only listed optional features.';
        } else {
            $invalidFeatures = [];
            foreach ($rawFeatures as $rawKey) {
                if (!is_string($rawKey)) {
                    $invalidFeatures[] = '(invalid)';
                    continue;
                }
                $key = trim($rawKey);
                if ($key === '') {
                    continue;
                }
                if (!in_array($key, $allowedFeatureKeys, true)) {
                    $invalidFeatures[] = $key;
                    continue;
                }
                $features[] = $key;
            }
            if ($invalidFeatures !== []) {
                $errors['features'] = $allowedFeatureKeys === []
                    ? 'No optional features are defined in this repository.'
                    : sprintf('Unknown feature key: %s.', implode(', ', array_unique($invalidFeatures)));
            }
        }
        $features = array_values(array_unique($features));
        sort($features);

        $brandingResult = $this->validateBranding($input['branding'] ?? []);
        foreach ($brandingResult['errors'] as $field => $message) {
            $errors[$field] = $message;
        }
        $validatedBranding = $brandingResult['values'];

        $appConnection = $this->validateConnectionInput(
            $input['app_url'] ?? null,
            'app_url',
            true,
            $errors,
        );
        $readerConnection = $this->validateConnectionInput(
            $input['reader_url'] ?? null,
            'reader_url',
            false,
            $errors,
        );

        return [
            'errors' => $errors,
            'normalized' => [
                'name' => $name,
                'short_name' => $shortName,
                'slug' => $slug,
                'features' => $features,
                'branding' => $validatedBranding,
                'app_connection' => $appConnection,
                'reader_connection' => $readerConnection,
            ],
        ];
    }

    /**
     * Tests both organization database connections read-only (2s connect timeout, 5s statement timeout,
     * default_transaction_read_only = on). Never writes to an organization database and never returns
     * raw PDO/driver exception messages.
     *
     * @return array{
     *     app: array{status: string, label: string, tone: string, message: string},
     *     reader: array{status: string, label: string, tone: string, message: string},
     * }
     * @throws HttpException 403 when the actor lacks organizations:edit
     */
    public function check(
        StaffUser $actor,
        ConnectionString $appConnection,
        ConnectionString $readerConnection,
        string $slug = 'org',
    ): array {
        $this->permissions->assert($actor, null, 'organizations', 'edit');

        return [
            'app' => $this->checkAppConnection($appConnection, $slug),
            'reader' => $this->checkReaderConnection($readerConnection, $slug),
        ];
    }

    /**
     * Validates input, checks both connections read-only, and registers the organization in one core
     * transaction with status = suspended, encrypted app and reader URLs, and one core audit event.
     *
     * @param array<string, mixed> $input
     * @return array{
     *     organization: Organization,
     *     checks: array{
     *         app: array{status: string, label: string, tone: string, message: string},
     *         reader: array{status: string, label: string, tone: string, message: string},
     *     }
     * }
     * @throws HttpException 403 when unauthorized, 422 when validation or connection checks fail
     */
    public function register(StaffUser $actor, array $input): array
    {
        $this->permissions->assert($actor, null, 'organizations', 'edit');

        $validated = $this->validate($actor, $input);
        if ($validated['errors'] !== []) {
            throw HttpException::unprocessable($validated['errors'], 'Please correct the highlighted fields.');
        }

        $normalized = $validated['normalized'];
        $appConnection = $normalized['app_connection'];
        $readerConnection = $normalized['reader_connection'];
        if ($appConnection === null || $readerConnection === null) {
            throw HttpException::unprocessable([
                'app_url' => 'Enter a valid application database URL.',
                'reader_url' => 'Enter a valid reader database URL.',
            ], 'Please correct the highlighted fields.');
        }

        $checks = $this->check($actor, $appConnection, $readerConnection, $normalized['slug']);
        $checkErrors = [];
        if ($checks['app']['status'] !== self::APP_STATE_OK) {
            $checkErrors['app_url'] = $checks['app']['message'];
        }
        if ($checks['reader']['status'] === self::READER_STATE_FAILED) {
            $checkErrors['reader_url'] = $checks['reader']['message'];
        }
        if ($checkErrors !== []) {
            throw HttpException::unprocessable($checkErrors, 'Connection checks failed. Nothing was saved.');
        }

        $encodedReader = OrganizationReaderFactory::encodeCiphertext(
            $this->secrets()->encrypt($readerConnection->toUrl()),
        );

        // Register organization, features, encrypted reader URL, and core audit event in one core transaction.
        // template_version is left null because no template version constant exists in the --from-skeleton path.
        $organization = Database::transaction($this->core, function () use ($actor, $normalized, $appConnection, $readerConnection, $encodedReader): Organization {
            $created = $this->registry->register(
                $normalized['slug'],
                $normalized['name'],
                $normalized['short_name'],
                $appConnection,
                'public',
                $normalized['branding'],
                $normalized['features'],
                'suspended',
            );

            $this->readerRepository->setEncryptedReader($created->id, $encodedReader);

            $this->audit->core(
                'organization.registered',
                $actor->id,
                $created->id,
                'organization',
                $created->id,
                [
                    'slug' => $created->slug,
                    'name' => $created->name,
                    'short_name' => $created->shortName,
                    'status' => $created->status,
                    'features' => $normalized['features'],
                    'branding_keys' => array_keys($normalized['branding']),
                    'app_label' => $appConnection->describe(),
                    'reader_label' => $readerConnection->describe(),
                ],
            );

            return $created;
        });

        return [
            'organization' => $organization,
            'checks' => $checks,
        ];
    }

    /**
     * Read-only status view for /superadmin/organizations/{slug}/setup ("Check again").
     * Decrypts stored URLs in memory only to run the safe read-only checks; never returns any URL,
     * host, password, or ciphertext.
     *
     * @return array<string, mixed>
     * @throws HttpException 403 when unauthorized, 404 when slug is unknown or malformed
     */
    public function setupStatus(StaffUser $actor, string $slug): array
    {
        $this->permissions->assert($actor, null, 'organizations', 'edit');

        if (preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/', $slug) !== 1) {
            throw HttpException::notFound('Organization not found.');
        }

        $safeRow = $this->superAdminOrganizations->findBySlug($slug);
        if ($safeRow === null) {
            throw HttpException::notFound('Organization not found.');
        }

        $orgRecord = $this->organizations->findBySlug($slug);

        $appCheck = [
            'status' => self::APP_STATE_FAILED,
            'label' => 'Failed',
            'tone' => 'danger',
            'message' => 'Could not verify the stored application database connection.',
        ];
        if ($orgRecord !== null && $orgRecord->connectionEncrypted !== '') {
            try {
                $appUrl = $this->secrets()->decrypt($orgRecord->connectionEncrypted);
                $appConn = ConnectionString::parse($appUrl);
                $guardError = $this->targetGuard->check($appConn);
                if ($guardError !== null) {
                    $appCheck['message'] = $guardError;
                } elseif (!self::isAllowedAppUser($appConn->user)) {
                    $appCheck['message'] = 'The stored application database login is not an allowed gfh_app user.';
                } else {
                    $appCheck = $this->checkAppConnection($appConn, $slug);
                }
            } catch (\Throwable $exception) {
                $this->logCheckFailure($slug, 'app', $exception::class);
            }
        }

        $readerCheck = $this->verifyStoredReader($slug);

        $migrationState = match ($readerCheck['status']) {
            self::READER_STATE_READY => self::READER_STATE_READY,
            self::READER_STATE_MIGRATIONS_PENDING => self::READER_STATE_MIGRATIONS_PENDING,
            default => self::READER_STATE_FAILED,
        };

        $rawBranding = is_string($safeRow['branding'] ?? null) ? (json_decode($safeRow['branding'], true) ?: []) : [];
        $validatedBranding = BrandingCss::validated(is_array($rawBranding) ? $rawBranding : []);
        $brandingItems = [];
        foreach ($validatedBranding as $key => $value) {
            $brandingItems[] = [
                'key' => $key,
                'label' => self::BRANDING_LABELS[$key] ?? $key,
                'kind' => in_array($key, self::BRANDING_COLORS, true)
                    ? 'color'
                    : (str_starts_with($key, 'font_') ? 'font' : 'radius'),
                'value' => $value,
            ];
        }

        $status = (string) ($safeRow['status'] ?? 'suspended');

        return [
            'organization' => [
                'id' => (string) $safeRow['id'],
                'slug' => (string) $safeRow['slug'],
                'name' => (string) $safeRow['name'],
                'short_name' => (string) $safeRow['short_name'],
                'status' => $status,
                'status_label' => SuperAdminOrganizationQueryService::statusLabel($status),
                'status_tone' => SuperAdminOrganizationQueryService::statusTone($status),
                'features' => is_array($safeRow['features'] ?? null) ? array_values(array_map('strval', $safeRow['features'])) : [],
                'branding' => $brandingItems,
                'created_at_manila' => SuperAdminOrganizationQueryService::formatManila($safeRow['created_at'] ?? null),
            ],
            'app_check' => $appCheck,
            'reader_check' => $readerCheck,
            'migration_state' => $migrationState,
            'can_activate' => $status === 'suspended' && $readerCheck['status'] === self::READER_STATE_READY,
            'migrator_env_var' => Database::migratorSettingName($slug),
            'migrate_command' => 'php bin/migrate.php --org=' . $slug,
            'grant_script' => 'database/roles/04_grant_org.sql',
        ];
    }

    /**
     * Activates a suspended organization once its reader reports ok with contract version 1 (PM.2).
     *
     * Enforces organizations:edit at the service level, updates only organizations.status from
     * suspended to active, and writes one core audit event organization.activated in one transaction.
     * Refuses every other state with a clear 422 message and changes nothing.
     *
     * @return array{id: string, slug: string, name: string, previous_status: string, status: string}
     * @throws HttpException 403 when unauthorized, 404 when slug is unknown/malformed, 422 when not eligible
     */
    public function activate(StaffUser $actor, string $slug): array
    {
        $this->permissions->assert($actor, null, 'organizations', 'edit');

        if (preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/', $slug) !== 1) {
            throw HttpException::notFound('Organization not found.');
        }

        $safeRow = $this->superAdminOrganizations->findBySlug($slug);
        if ($safeRow === null) {
            throw HttpException::notFound('Organization not found.');
        }

        $organizationId = (string) $safeRow['id'];
        $organizationName = (string) $safeRow['name'];
        $previousStatus = (string) ($safeRow['status'] ?? '');

        if ($previousStatus === 'active') {
            throw HttpException::unprocessable(
                ['status' => 'This organization is already active.'],
                'This organization is already active.',
            );
        }

        if ($previousStatus === 'archived') {
            throw HttpException::unprocessable(
                ['status' => 'Archived organizations cannot be activated.'],
                'Archived organizations cannot be activated.',
            );
        }

        if ($previousStatus !== 'suspended') {
            throw HttpException::unprocessable(
                ['status' => 'Only suspended organizations can be activated.'],
                'Only suspended organizations can be activated.',
            );
        }

        $readerCheck = $this->verifyStoredReader($slug);
        if ($readerCheck['status'] !== self::READER_STATE_READY) {
            $message = match ($readerCheck['reason']) {
                self::READER_REASON_NOT_CONNECTED => 'Cannot activate: no reader connection is configured for this organization.',
                self::READER_REASON_MIGRATIONS_PENDING => 'Cannot activate: organization database migrations or grants are still pending.',
                self::READER_REASON_CONTRACT_MISMATCH => 'Cannot activate: the organization database reports an unsupported reporting contract version.',
                default => 'Cannot activate: the organization database is unreachable or paused.',
            };

            throw HttpException::unprocessable(['reader' => $message], $message);
        }

        Database::transaction($this->core, function () use ($actor, $organizationId, $slug, $previousStatus): void {
            $updated = $this->organizations->activateIfSuspended($organizationId);
            if (!$updated) {
                throw HttpException::unprocessable(
                    ['status' => 'This organization is no longer suspended and cannot be activated.'],
                    'This organization is no longer suspended and cannot be activated.',
                );
            }

            $this->audit->core(
                'organization.activated',
                $actor->id,
                $organizationId,
                'organization',
                $organizationId,
                [
                    'slug' => $slug,
                    'previous_status' => $previousStatus,
                    'status' => 'active',
                ],
            );
        });

        return [
            'id' => $organizationId,
            'slug' => $slug,
            'name' => $organizationName,
            'previous_status' => $previousStatus,
            'status' => 'active',
        ];
    }

    /**
     * Decrypts the stored reader URL in memory and verifies reporting contract v1 read-only.
     *
     * @return array{status: string, reason: string, label: string, tone: string, message: string}
     */
    private function verifyStoredReader(string $slug): array
    {
        $readerRow = $this->readerRepository->findEncryptedReaderBySlug($slug);
        if ($readerRow === null || $readerRow['reader_connection_encrypted'] === null) {
            return [
                'status' => self::READER_STATE_NOT_CONNECTED,
                'reason' => self::READER_REASON_NOT_CONNECTED,
                'label' => 'Not connected',
                'tone' => 'neutral',
                'message' => 'No reader connection is stored for this organization.',
            ];
        }

        try {
            $binary = OrganizationReaderFactory::decodeCiphertext($readerRow['reader_connection_encrypted']);
            $readerUrl = $this->secrets()->decrypt($binary);
            $readerConn = ConnectionString::parse($readerUrl);
            $guardError = $this->targetGuard->check($readerConn);
            if ($guardError !== null) {
                return [
                    'status' => self::READER_STATE_FAILED,
                    'reason' => self::READER_REASON_UNREACHABLE,
                    'label' => 'Failed',
                    'tone' => 'danger',
                    'message' => $guardError,
                ];
            }
            if (!OrganizationReaderFactory::isAllowedReaderUser($readerConn->user)) {
                return [
                    'status' => self::READER_STATE_FAILED,
                    'reason' => self::READER_REASON_UNREACHABLE,
                    'label' => 'Failed',
                    'tone' => 'danger',
                    'message' => 'The stored reader login is not an allowed gfh_reader user.',
                ];
            }

            return $this->checkReaderConnection($readerConn, $slug);
        } catch (\Throwable $exception) {
            $this->logCheckFailure($slug, 'reader', $exception::class);

            return [
                'status' => self::READER_STATE_FAILED,
                'reason' => self::READER_REASON_UNREACHABLE,
                'label' => 'Failed',
                'tone' => 'danger',
                'message' => 'Could not verify the stored reader database connection.',
            ];
        }
    }

    /**
     * @param array<string, string> $errors
     */
    private function validateConnectionInput(mixed $raw, string $field, bool $isApp, array &$errors): ?ConnectionString
    {
        $url = is_string($raw) ? trim($raw) : '';
        if ($url === '') {
            $errors[$field] = $isApp
                ? 'Enter the application database URL (gfh_app).'
                : 'Enter the reader database URL (gfh_reader).';

            return null;
        }

        try {
            $connection = ConnectionString::parse($url);
        } catch (\InvalidArgumentException $exception) {
            $errors[$field] = $exception->getMessage();

            return null;
        }

        if ($isApp) {
            if (!self::isAllowedAppUser($connection->user)) {
                $errors[$field] = 'The application database username must be "gfh_app" or start with "gfh_app.".';

                return null;
            }
        } else {
            if (!OrganizationReaderFactory::isAllowedReaderUser($connection->user)) {
                $errors[$field] = 'The reader database username must be "gfh_reader" or start with "gfh_reader.".';

                return null;
            }
        }

        $guardError = $this->targetGuard->check($connection);
        if ($guardError !== null) {
            $errors[$field] = $guardError;

            return null;
        }

        return $connection;
    }

    /**
     * Validates the eight branding keys through BrandingCss::validated() and turns any dropped
     * key into a clear field error (including the ink/background WCAG 4.5:1 pair-drop notice).
     *
     * @return array{values: array<string, string>, errors: array<string, string>}
     */
    private function validateBranding(mixed $rawBranding): array
    {
        if ($rawBranding === null || $rawBranding === '') {
            return ['values' => [], 'errors' => []];
        }

        if (!is_array($rawBranding)) {
            return ['values' => [], 'errors' => ['branding' => 'Branding settings must be submitted as named fields.']];
        }

        $errors = [];
        $submitted = [];
        foreach ($rawBranding as $rawKey => $rawValue) {
            $key = (string) $rawKey;
            if (!in_array($key, self::BRANDING_KEYS, true)) {
                $errors['branding'] = sprintf('Unknown branding setting "%s".', $key);
                continue;
            }

            if ($rawValue === null) {
                continue;
            }
            if (!is_string($rawValue) && !is_int($rawValue)) {
                $errors['branding.' . $key] = 'Enter a valid branding value.';
                continue;
            }

            $value = is_int($rawValue) ? (string) $rawValue : trim($rawValue);
            if ($value === '') {
                continue;
            }

            // Accept plain whole numbers (e.g. "12") for radii as well as "12px".
            if (in_array($key, self::BRANDING_RADII, true) && preg_match('/^\d{1,2}$/', $value) === 1) {
                $submitted[$key] = (int) $value;
            } else {
                $submitted[$key] = $value;
            }
        }

        if ($submitted === []) {
            return ['values' => [], 'errors' => $errors];
        }

        $validated = BrandingCss::validated($submitted);

        foreach ($submitted as $key => $value) {
            if (array_key_exists($key, $validated)) {
                continue;
            }

            if (in_array($key, self::BRANDING_COLORS, true)) {
                $isValidHex = is_string($value) && preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/D', $value) === 1;
                if (!$isValidHex) {
                    $errors['branding.' . $key] = 'Enter a hex color such as #2171b5.';
                } elseif ($key === 'primary' || $key === 'primary_strong') {
                    $errors['branding.' . $key] = 'This color fails the 4.5:1 WCAG contrast check against white text and was dropped.';
                } else {
                    $errors['branding.' . $key] = 'Body text and page background failed the 4.5:1 WCAG contrast check as a pair and both were dropped.';
                }
                continue;
            }

            if (in_array($key, self::BRANDING_FONTS, true)) {
                $errors['branding.' . $key] = 'Enter a font name of 1 to 40 letters, digits, spaces, or hyphens starting with a letter.';
                continue;
            }

            $errors['branding.' . $key] = 'Enter a corner radius from 0px to 24px.';
        }

        return ['values' => $validated, 'errors' => $errors];
    }

    /** @return array{status: string, label: string, tone: string, message: string} */
    private function checkAppConnection(ConnectionString $connection, string $slug): array
    {
        try {
            $pdo = $this->appConnector !== null
                ? ($this->appConnector)($connection, $slug)
                : self::openReadOnlyAppConnection($connection, $slug);

            $statement = $pdo->prepare('SELECT current_user');
            $statement->execute();
            $currentUser = $statement->fetchColumn();
            $current = is_string($currentUser) ? trim($currentUser) : '';

            if (!self::matchesConnectedUser($connection->user, $current, self::APP_USER_EXACT)) {
                return [
                    'status' => self::APP_STATE_FAILED,
                    'label' => 'Failed',
                    'tone' => 'danger',
                    'message' => 'Connected, but the database session user did not match the submitted gfh_app login.',
                ];
            }

            return [
                'status' => self::APP_STATE_OK,
                'label' => 'Connected',
                'tone' => 'ok',
                'message' => 'Application login connected and verified.',
            ];
        } catch (OrganizationReaderException $exception) {
            $this->logCheckFailure($slug, 'app', $exception->causeClass);

            return [
                'status' => self::APP_STATE_FAILED,
                'label' => 'Failed',
                'tone' => 'danger',
                'message' => 'Could not connect using the application database URL.',
            ];
        } catch (\Throwable $exception) {
            $this->logCheckFailure($slug, 'app', $exception::class);

            return [
                'status' => self::APP_STATE_FAILED,
                'label' => 'Failed',
                'tone' => 'danger',
                'message' => 'Could not connect using the application database URL.',
            ];
        }
    }

    /** @return array{status: string, reason: string, label: string, tone: string, message: string} */
    private function checkReaderConnection(ConnectionString $connection, string $slug): array
    {
        try {
            $pdo = $this->readerConnector !== null
                ? ($this->readerConnector)($connection, $slug)
                : OrganizationReaderFactory::openConnection($connection, $slug);
        } catch (OrganizationReaderException $exception) {
            $this->logCheckFailure($slug, 'reader', $exception->causeClass);

            return [
                'status' => self::READER_STATE_FAILED,
                'reason' => self::READER_REASON_UNREACHABLE,
                'label' => 'Failed',
                'tone' => 'danger',
                'message' => 'Could not connect using the reader database URL.',
            ];
        } catch (\Throwable $exception) {
            $this->logCheckFailure($slug, 'reader', $exception::class);

            return [
                'status' => self::READER_STATE_FAILED,
                'reason' => self::READER_REASON_UNREACHABLE,
                'label' => 'Failed',
                'tone' => 'danger',
                'message' => 'Could not connect using the reader database URL.',
            ];
        }

        try {
            $regStmt = $pdo->prepare("SELECT to_regclass('org_contract.contract_info')");
            $regStmt->execute();
            $regclass = $regStmt->fetchColumn();
            if ($regclass === false || $regclass === null || trim((string) $regclass) === '') {
                return [
                    'status' => self::READER_STATE_MIGRATIONS_PENDING,
                    'reason' => self::READER_REASON_MIGRATIONS_PENDING,
                    'label' => 'Migrations pending',
                    'tone' => 'warn',
                    'message' => 'Reader login connected, but org_contract.contract_info does not exist yet (migrations pending).',
                ];
            }

            $verStmt = $pdo->prepare('SELECT contract_version FROM org_contract.contract_info LIMIT 1');
            $verStmt->execute();
            $version = $verStmt->fetchColumn();
            if ($version !== false && $version !== null && (int) $version === OrganizationContractReader::SUPPORTED_CONTRACT_VERSION) {
                return [
                    'status' => self::READER_STATE_READY,
                    'reason' => self::READER_REASON_READY,
                    'label' => 'Ready',
                    'tone' => 'ok',
                    'message' => 'Reader login connected and reporting contract v1 is ready.',
                ];
            }

            return [
                'status' => self::READER_STATE_FAILED,
                'reason' => self::READER_REASON_CONTRACT_MISMATCH,
                'label' => 'Failed',
                'tone' => 'danger',
                'message' => 'Reader login connected, but org_contract.contract_info did not report contract version 1.',
            ];
        } catch (\PDOException $exception) {
            $sqlState = (string) $exception->getCode();
            // 3F000 = invalid_schema_name, 42P01 = undefined_table, 42501 = insufficient_privilege (04_grant_org.sql pending).
            if (in_array($sqlState, ['3F000', '42P01', '42501'], true)) {
                return [
                    'status' => self::READER_STATE_MIGRATIONS_PENDING,
                    'reason' => self::READER_REASON_MIGRATIONS_PENDING,
                    'label' => 'Migrations pending',
                    'tone' => 'warn',
                    'message' => 'Reader login connected, but org_contract.contract_info is not ready yet (migrations or grants pending).',
                ];
            }

            $this->logCheckFailure($slug, 'reader', $exception::class);

            return [
                'status' => self::READER_STATE_FAILED,
                'reason' => self::READER_REASON_UNREACHABLE,
                'label' => 'Failed',
                'tone' => 'danger',
                'message' => 'Reader login connected, but the reporting contract check failed.',
            ];
        } catch (\Throwable $exception) {
            $this->logCheckFailure($slug, 'reader', $exception::class);

            return [
                'status' => self::READER_STATE_FAILED,
                'reason' => self::READER_REASON_UNREACHABLE,
                'label' => 'Failed',
                'tone' => 'danger',
                'message' => 'Reader login connected, but the reporting contract check failed.',
            ];
        }
    }

    /**
     * Opens a read-only PostgreSQL PDO connection for verifying the gfh_app login with strict timeouts.
     *
     * @throws OrganizationReaderException on any connection or session-setup failure (safe message only)
     */
    private static function openReadOnlyAppConnection(ConnectionString $connection, string $slug): \PDO
    {
        if (!extension_loaded('pdo_pgsql')) {
            throw new OrganizationReaderException(
                'The pdo_pgsql PHP extension is not enabled.',
                \RuntimeException::class,
            );
        }

        if (!self::isAllowedAppUser($connection->user)) {
            throw new OrganizationReaderException(
                'Application username is not allowed.',
                \InvalidArgumentException::class,
            );
        }

        $dsn = $connection->dsn() . ';connect_timeout=' . OrganizationReaderFactory::CONNECT_TIMEOUT_SECONDS;
        $safeSlug = preg_replace('/[^a-z0-9\-]/', '', strtolower($slug)) ?: 'org';

        try {
            $pdo = new \PDO($dsn, $connection->user, $connection->password, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::ATTR_EMULATE_PREPARES => false,
                \PDO::ATTR_TIMEOUT => OrganizationReaderFactory::CONNECT_TIMEOUT_SECONDS,
            ]);

            $pdo->exec("SET TIME ZONE 'UTC'");
            $pdo->exec('SET statement_timeout = ' . OrganizationReaderFactory::STATEMENT_TIMEOUT_MS);
            $pdo->exec('SET default_transaction_read_only = on');
            $pdo->exec('SET application_name = ' . $pdo->quote('gfh-sa-check-' . $safeSlug));

            return $pdo;
        } catch (\Throwable $exception) {
            throw new OrganizationReaderException(
                'Application connection failed.',
                $exception::class,
            );
        }
    }

    private static function matchesConnectedUser(string $expectedUser, string $currentUser, string $baseRole): bool
    {
        if ($currentUser === '') {
            return false;
        }

        if ($currentUser === $expectedUser) {
            return true;
        }

        return str_starts_with($expectedUser, $baseRole . '.') && $currentUser === $baseRole;
    }

    /** @return list<array{key: string, extension_key: string, name: string, description: string}> */
    private function discoverFeatures(): array
    {
        $extensionsDir = rtrim($this->rootPath, '/\\') . '/extensions';
        if (!is_dir($extensionsDir)) {
            return [];
        }

        $names = scandir($extensionsDir) ?: [];
        sort($names);

        $features = [];
        foreach ($names as $name) {
            if ($name === '' || $name[0] === '.') {
                continue;
            }
            $dir = $extensionsDir . '/' . $name;
            if (!is_dir($dir) || is_link($dir)) {
                continue;
            }

            try {
                $manifest = ExtensionManifest::fromDirectory($dir);
            } catch (\Throwable) {
                continue;
            }

            $featureKey = str_replace('-', '_', $manifest->key);
            $features[] = [
                'key' => $featureKey,
                'extension_key' => $manifest->key,
                'name' => $manifest->name,
                'description' => $manifest->description,
            ];
        }

        usort($features, static fn (array $a, array $b): int => strcmp($a['key'], $b['key']));

        return $features;
    }

    private function secrets(): SecretBox
    {
        return $this->secrets ??= SecretBox::fromConfig($this->config);
    }

    private function logCheckFailure(string $slug, string $role, string $exceptionClass): void
    {
        $this->logger->error('Organization provisioning connection check failed.', [
            'organization' => $slug,
            'role' => $role,
            'exception' => $exceptionClass,
        ]);
    }
}
