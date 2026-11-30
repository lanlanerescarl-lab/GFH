<?php

declare(strict_types=1);

namespace Gfh\Core\Service;

use Gfh\Core\Auth\StaffUser;
use Gfh\Core\Config\Config;
use Gfh\Core\Http\HttpException;
use Gfh\Core\Repository\SuperAdminOrganizationRepository;
use Gfh\Core\Support\Format;
use Gfh\Core\View\BrandingCss;

/**
 * Read-only Super Admin queries for the organization registry (SA.1b) and per-organization
 * health views read through OrganizationContractReader (SA.3a-2).
 *
 * Enforces PermissionService::can($actor, null, 'organizations', 'view') at the service level,
 * never writes to an organization database, and never exposes connection_encrypted or any secret.
 */
final class SuperAdminOrganizationQueryService
{
    public const VALID_STATUSES = ['active', 'suspended', 'archived'];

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

    private const BRANDING_COLORS = ['primary', 'primary_strong', 'background', 'ink'];

    public function __construct(
        private readonly SuperAdminOrganizationRepository $organizations,
        private readonly PermissionService $permissions,
        private readonly ?OrganizationContractReader $reader = null,
    ) {
    }

    /**
     * Lists organizations with search and status filtering for /superadmin/organizations,
     * reading data freshness once per organization via OrganizationContractReader::contractInfo().
     *
     * @return array{
     *     items: list<array<string, mixed>>,
     *     counts: array{total: int, active: int, suspended: int, archived: int},
     *     has_any: bool,
     *     filters: array{q: string, status: string},
     * }
     * @throws HttpException 403 when the actor lacks organizations:view
     */
    public function list(StaffUser $actor, ?string $search = null, ?string $status = null): array
    {
        $this->permissions->assert($actor, null, 'organizations', 'view');

        $cleanSearch = self::cleanSearch($search);
        $cleanStatus = self::cleanStatus($status);

        $counts = $this->organizations->countByStatus();
        $rows = $this->organizations->list($cleanSearch, $cleanStatus);

        $items = [];
        foreach ($rows as $row) {
            $slug = (string) ($row['slug'] ?? '');
            $contractInfo = $this->reader !== null
                ? $this->reader->contractInfo($slug)
                : OrganizationContractResult::notConnected();
            $items[] = self::presentListRow($row, $contractInfo);
        }

        return [
            'items' => $items,
            'counts' => $counts,
            'has_any' => $counts['total'] > 0,
            'filters' => [
                'q' => $cleanSearch ?? '',
                'status' => $cleanStatus ?? '',
            ],
        ];
    }

    /**
     * Loads one organization's general registry detail with enabled feature keys, validated branding,
     * and read-only org_contract health panels (SA.3a-2).
     *
     * @return array<string, mixed>
     * @throws HttpException 403 when unauthorized, 404 when the slug does not exist
     */
    public function detail(StaffUser $actor, string $slug): array
    {
        $this->permissions->assert($actor, null, 'organizations', 'view');

        if (preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/', $slug) !== 1) {
            throw HttpException::notFound('Organization not found.');
        }

        $row = $this->organizations->findBySlug($slug);
        if ($row === null) {
            throw HttpException::notFound('Organization not found.');
        }

        $contractInfo = $this->reader !== null
            ? $this->reader->contractInfo($slug)
            : OrganizationContractResult::notConnected();

        $health = $this->buildHealth($slug, $contractInfo);

        return self::presentDetail($row, $contractInfo) + [
            'health' => $health,
        ];
    }

    /**
     * Shared presentation helper so Overview and Organizations list format rows consistently.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function presentListRow(array $row, ?OrganizationContractResult $contractInfo = null): array
    {
        $status = (string) ($row['status'] ?? 'active');
        $migrationVersion = (int) ($row['migration_version'] ?? 0);
        $templateVersion = isset($row['template_version']) && trim((string) $row['template_version']) !== ''
            ? trim((string) $row['template_version'])
            : null;

        /** @var list<string> $features */
        $features = is_array($row['features'] ?? null) ? array_values(array_map('strval', $row['features'])) : [];
        $freshness = self::presentFreshness($contractInfo);
        $setupBadge = self::presentSetupBadge($status, $contractInfo);

        return [
            'id' => (string) $row['id'],
            'slug' => (string) $row['slug'],
            'name' => (string) $row['name'],
            'short_name' => (string) $row['short_name'],
            'status' => $status,
            'status_label' => self::statusLabel($status),
            'status_tone' => self::statusTone($status),
            'setup_badge' => $setupBadge,
            'ready_to_activate' => $setupBadge !== null && $setupBadge['ready'],
            'migration_version' => $migrationVersion,
            'migration_label' => 'v' . $migrationVersion,
            'template_version' => $templateVersion,
            'features' => $features,
            'freshness_state' => $freshness['state'],
            'freshness_label' => $freshness['label'],
            'freshness_tone' => $freshness['tone'],
        ];
    }

    /**
     * Returns the setup badge for a suspended organization using the already-fetched contractInfo()
     * result (no extra organization queries), or null for active or archived organizations.
     *
     * @return array{state: string, label: string, tone: string, ready: bool}|null
     */
    public static function presentSetupBadge(string $status, ?OrganizationContractResult $contractInfo): ?array
    {
        if ($status !== 'suspended') {
            return null;
        }

        $isReady = $contractInfo !== null
            && $contractInfo->isOk()
            && is_array($contractInfo->data)
            && (int) ($contractInfo->data['contract_version'] ?? 0) === OrganizationContractReader::SUPPORTED_CONTRACT_VERSION;

        if ($isReady) {
            return [
                'state' => 'ready_to_activate',
                'label' => 'Ready to activate',
                'tone' => 'ok',
                'ready' => true,
            ];
        }

        return [
            'state' => 'setup_pending',
            'label' => 'Setup pending',
            'tone' => 'warn',
            'ready' => false,
        ];
    }

    /**
     * Formats the Data freshness cell for one organization's contractInfo() result.
     *
     * @return array{state: string, label: string, tone: string}
     */
    public static function presentFreshness(?OrganizationContractResult $contractInfo): array
    {
        if ($contractInfo === null) {
            return [
                'state' => OrganizationContractResult::STATE_NOT_CONNECTED,
                'label' => 'Not connected',
                'tone' => 'neutral',
            ];
        }

        if ($contractInfo->isOk()) {
            $formatted = self::formatManila($contractInfo->asOf);

            return [
                'state' => OrganizationContractResult::STATE_OK,
                'label' => $formatted !== '—' ? $formatted : 'Connected',
                'tone' => 'ok',
            ];
        }

        return [
            'state' => $contractInfo->state,
            'label' => self::stateLabel($contractInfo->state),
            'tone' => self::stateTone($contractInfo->state),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function presentDetail(array $row, ?OrganizationContractResult $contractInfo = null): array
    {
        $base = self::presentListRow($row, $contractInfo);
        $rawBranding = self::decodeJsonObject($row['branding'] ?? null);
        $validatedBranding = BrandingCss::validated($rawBranding);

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

        return $base + [
            'created_at_manila' => self::formatManila($row['created_at'] ?? null),
            'updated_at_manila' => self::formatManila($row['updated_at'] ?? null),
            'branding' => $brandingItems,
        ];
    }

    /**
     * Builds the read-only health view model for /superadmin/organizations/{slug}.
     * When contractInfo() is not ok, stops immediately without querying other views.
     *
     * @return array<string, mixed>
     */
    private function buildHealth(string $slug, OrganizationContractResult $contractInfo): array
    {
        if (!$contractInfo->isOk() || $this->reader === null) {
            return [
                'state' => $contractInfo->state,
                'is_ok' => false,
                'badge_label' => self::stateLabel($contractInfo->state),
                'badge_tone' => self::stateTone($contractInfo->state),
                'notice_title' => self::stateLabel($contractInfo->state),
                'notice_message' => $contractInfo->message ?? self::stateFallbackMessage($contractInfo->state),
                'contract' => null,
                'kpis' => [],
                'kpis_as_of_manila' => null,
                'kpis_notice' => null,
                'order_stages' => [],
                'order_stages_as_of_manila' => null,
                'order_stages_notice' => null,
                'measures' => [],
                'measures_as_of_manila' => null,
                'measures_notice' => null,
                'alerts' => [
                    'total' => 0,
                    'groups' => [],
                ],
                'alerts_as_of_manila' => null,
                'alerts_notice' => null,
            ];
        }

        $contractData = is_array($contractInfo->data) ? $contractInfo->data : [];
        $contractAsOfManila = self::formatManila($contractInfo->asOf);

        $kpisResult = $this->reader->kpis($slug);
        $stagesResult = $this->reader->orderStageCounts($slug);
        $measuresResult = $this->reader->measures($slug);
        $alertsResult = $this->reader->alerts($slug);

        $kpis = $kpisResult->isOk() && is_array($kpisResult->data)
            ? self::presentKpis($kpisResult->data)
            : [];
        $stages = $stagesResult->isOk() && is_array($stagesResult->data)
            ? self::presentOrderStages($stagesResult->data)
            : [];
        $measures = $measuresResult->isOk() && is_array($measuresResult->data)
            ? self::presentMeasures($measuresResult->data)
            : [];
        $alerts = $alertsResult->isOk() && is_array($alertsResult->data)
            ? self::presentAlerts($alertsResult->data)
            : ['total' => 0, 'groups' => []];

        return [
            'state' => OrganizationContractResult::STATE_OK,
            'is_ok' => true,
            'badge_label' => 'Connected',
            'badge_tone' => 'ok',
            'notice_title' => null,
            'notice_message' => null,
            'contract' => [
                'contract_version' => (int) ($contractData['contract_version'] ?? OrganizationContractReader::SUPPORTED_CONTRACT_VERSION),
                'contract_version_label' => 'v' . (int) ($contractData['contract_version'] ?? OrganizationContractReader::SUPPORTED_CONTRACT_VERSION),
                'org_migration_version' => (int) ($contractData['org_migration_version'] ?? 0),
                'org_migration_label' => 'v' . (int) ($contractData['org_migration_version'] ?? 0),
                'as_of_manila' => $contractAsOfManila,
            ],
            'kpis' => $kpis,
            'kpis_as_of_manila' => self::formatManila($kpisResult->asOf ?? $contractInfo->asOf),
            'kpis_notice' => $kpisResult->isOk() ? null : ($kpisResult->message ?? OrganizationContractResult::MESSAGE_UNREACHABLE),
            'order_stages' => $stages,
            'order_stages_as_of_manila' => self::formatManila($stagesResult->asOf ?? $contractInfo->asOf),
            'order_stages_notice' => $stagesResult->isOk() ? null : ($stagesResult->message ?? OrganizationContractResult::MESSAGE_UNREACHABLE),
            'measures' => $measures,
            'measures_as_of_manila' => self::formatManila($measuresResult->asOf ?? $contractInfo->asOf),
            'measures_notice' => $measuresResult->isOk() ? null : ($measuresResult->message ?? OrganizationContractResult::MESSAGE_UNREACHABLE),
            'alerts' => $alerts,
            'alerts_as_of_manila' => self::formatManila($alertsResult->asOf ?? $contractInfo->asOf),
            'alerts_notice' => $alertsResult->isOk() ? null : ($alertsResult->message ?? OrganizationContractResult::MESSAGE_UNREACHABLE),
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{kpi_key: string, label: string, value_display: string, as_of_manila: string}>
     */
    private static function presentKpis(array $rows): array
    {
        $items = [];
        foreach ($rows as $row) {
            $rawValue = isset($row['value']) ? (string) $row['value'] : '0';
            $items[] = [
                'kpi_key' => (string) ($row['kpi_key'] ?? ''),
                'label' => (string) ($row['label'] ?? ''),
                'value_display' => self::formatNumericString($rawValue),
                'as_of_manila' => self::formatManila($row['as_of'] ?? null),
            ];
        }

        return $items;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{stage_key: string, stage_label: string, mapped_group: string, mapped_group_label: string, mapped_group_tone: string, sort_order: int, order_count: int, order_count_display: string}>
     */
    private static function presentOrderStages(array $rows): array
    {
        $items = [];
        foreach ($rows as $row) {
            $group = (string) ($row['mapped_group'] ?? '');
            $count = (int) ($row['order_count'] ?? 0);
            $items[] = [
                'stage_key' => (string) ($row['stage_key'] ?? ''),
                'stage_label' => (string) ($row['stage_label'] ?? ''),
                'mapped_group' => $group,
                'mapped_group_label' => self::mappedGroupLabel($group),
                'mapped_group_tone' => self::mappedGroupTone($group),
                'sort_order' => (int) ($row['sort_order'] ?? 0),
                'order_count' => $count,
                'order_count_display' => Format::qty($count),
            ];
        }

        return $items;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{measure_key: string, label: string, value_display: string, unit: ?string, as_of_manila: string}>
     */
    private static function presentMeasures(array $rows): array
    {
        $items = [];
        foreach ($rows as $row) {
            $rawValue = $row['value'] ?? null;
            $unit = isset($row['unit']) && trim((string) $row['unit']) !== ''
                ? trim((string) $row['unit'])
                : null;

            $items[] = [
                'measure_key' => (string) ($row['measure_key'] ?? ''),
                'label' => (string) ($row['label'] ?? ''),
                'value_display' => $rawValue === null || $rawValue === ''
                    ? '—'
                    : self::formatNumericString((string) $rawValue),
                'unit' => $unit,
                'as_of_manila' => self::formatManila($row['as_of'] ?? null),
            ];
        }

        return $items;
    }

    /**
     * Groups active alerts by severity (critical first, then warning, then any remaining severities).
     *
     * @param list<array<string, mixed>> $rows
     * @return array{
     *     total: int,
     *     groups: list<array{
     *         severity: string,
     *         label: string,
     *         tone: string,
     *         count: int,
     *         items: list<array{
     *             alert_type: string,
     *             type_label: string,
     *             severity: string,
     *             entity: string,
     *             entity_id: string,
     *             message: string,
     *             raised_at_manila: string,
     *         }>,
     *     }>,
     * }
     */
    private static function presentAlerts(array $rows): array
    {
        /** @var array<string, list<array{alert_type: string, type_label: string, severity: string, entity: string, entity_id: string, message: string, raised_at_manila: string}>> $bySeverity */
        $bySeverity = [];
        foreach ($rows as $row) {
            $severity = strtolower(trim((string) ($row['severity'] ?? 'warning')));
            if ($severity === '') {
                $severity = 'warning';
            }
            $type = (string) ($row['alert_type'] ?? '');
            $bySeverity[$severity][] = [
                'alert_type' => $type,
                'type_label' => self::alertTypeLabel($type),
                'severity' => $severity,
                'entity' => (string) ($row['entity'] ?? ''),
                'entity_id' => (string) ($row['entity_id'] ?? ''),
                'message' => (string) ($row['message'] ?? ''),
                'raised_at_manila' => self::formatManila($row['raised_at'] ?? null),
            ];
        }

        $orderedKeys = [];
        foreach (['critical', 'warning', 'info'] as $preferred) {
            if (isset($bySeverity[$preferred])) {
                $orderedKeys[] = $preferred;
            }
        }
        foreach (array_keys($bySeverity) as $key) {
            if (!in_array($key, $orderedKeys, true)) {
                $orderedKeys[] = $key;
            }
        }

        $groups = [];
        foreach ($orderedKeys as $severity) {
            $items = $bySeverity[$severity];
            $groups[] = [
                'severity' => $severity,
                'label' => self::severityLabel($severity),
                'tone' => self::severityTone($severity),
                'count' => count($items),
                'items' => $items,
            ];
        }

        return [
            'total' => count($rows),
            'groups' => $groups,
        ];
    }

    public static function stateLabel(string $state): string
    {
        return match ($state) {
            OrganizationContractResult::STATE_OK => 'Connected',
            OrganizationContractResult::STATE_NOT_CONNECTED => 'Not connected',
            OrganizationContractResult::STATE_UNREACHABLE => 'Unreachable or paused',
            OrganizationContractResult::STATE_CONTRACT_MISMATCH => 'Contract mismatch',
            default => 'Unreachable or paused',
        };
    }

    public static function stateTone(string $state): string
    {
        return match ($state) {
            OrganizationContractResult::STATE_OK => 'ok',
            OrganizationContractResult::STATE_NOT_CONNECTED => 'neutral',
            OrganizationContractResult::STATE_UNREACHABLE => 'warn',
            OrganizationContractResult::STATE_CONTRACT_MISMATCH => 'danger',
            default => 'warn',
        };
    }

    private static function stateFallbackMessage(string $state): string
    {
        return match ($state) {
            OrganizationContractResult::STATE_NOT_CONNECTED => OrganizationContractResult::MESSAGE_NOT_CONNECTED,
            OrganizationContractResult::STATE_CONTRACT_MISMATCH => OrganizationContractResult::MESSAGE_CONTRACT_MISMATCH,
            default => OrganizationContractResult::MESSAGE_UNREACHABLE,
        };
    }

    public static function mappedGroupLabel(string $group): string
    {
        return match ($group) {
            'open' => 'Open',
            'in_progress' => 'In progress',
            'complete' => 'Complete',
            default => Format::attributeLabel($group) !== '' ? Format::attributeLabel($group) : 'Other',
        };
    }

    public static function mappedGroupTone(string $group): string
    {
        return match ($group) {
            'open' => 'info',
            'in_progress' => 'warn',
            'complete' => 'ok',
            default => 'neutral',
        };
    }

    public static function severityLabel(string $severity): string
    {
        return match ($severity) {
            'critical' => 'Critical',
            'warning' => 'Warning',
            'info' => 'Info',
            default => ucfirst($severity),
        };
    }

    public static function severityTone(string $severity): string
    {
        return match ($severity) {
            'critical' => 'danger',
            'warning' => 'warn',
            'info' => 'info',
            default => 'neutral',
        };
    }

    public static function alertTypeLabel(string $type): string
    {
        return match ($type) {
            'low_stock' => 'Low stock',
            'out_of_stock' => 'Out of stock',
            'expiring_batch' => 'Expiring batch',
            'overdue_delivery' => 'Overdue delivery',
            'pos_needs_review' => 'POS needs review',
            default => Format::attributeLabel($type) !== '' ? Format::attributeLabel($type) : 'Alert',
        };
    }

    /** Formats a PostgreSQL numeric string with thousands separators and trimmed trailing fractional zeros (no floats). */
    public static function formatNumericString(string $raw): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '0';
        }

        if (preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $trimmed, $matches) !== 1) {
            return $trimmed;
        }

        $sign = $matches[1];
        $whole = ltrim($matches[2], '0');
        if ($whole === '') {
            $whole = '0';
        }
        $grouped = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole);
        $fraction = isset($matches[3]) ? rtrim($matches[3], '0') : '';

        if ($sign === '-' && $whole === '0' && $fraction === '') {
            $sign = '';
        }

        return $fraction === '' ? $sign . $grouped : $sign . $grouped . '.' . $fraction;
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'active' => 'Active',
            'suspended' => 'Suspended',
            'archived' => 'Archived',
            default => ucfirst($status),
        };
    }

    public static function statusTone(string $status): string
    {
        return match ($status) {
            'active' => 'ok',
            'suspended' => 'warn',
            'archived' => 'neutral',
            default => 'neutral',
        };
    }

    public static function formatManila(mixed $timestamp): string
    {
        if (!is_string($timestamp) || trim($timestamp) === '') {
            return '—';
        }

        try {
            $dt = (new \DateTimeImmutable($timestamp))->setTimezone(new \DateTimeZone(Config::TIMEZONE));

            return $dt->format('d M Y, H:i') . ' ' . Config::TIMEZONE;
        } catch (\Throwable) {
            return '—';
        }
    }

    /** @return array<string, mixed> */
    private static function decodeJsonObject(mixed $json): array
    {
        if (!is_string($json) || $json === '') {
            return [];
        }

        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : [];
    }

    private static function cleanSearch(?string $search): ?string
    {
        if ($search === null) {
            return null;
        }
        $trimmed = trim($search);

        return $trimmed === '' ? null : mb_substr($trimmed, 0, 100, 'UTF-8');
    }

    private static function cleanStatus(?string $status): ?string
    {
        if ($status === null) {
            return null;
        }
        $normalized = strtolower(trim($status));

        return in_array($normalized, self::VALID_STATUSES, true) ? $normalized : null;
    }
}
