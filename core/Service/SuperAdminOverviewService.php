<?php

declare(strict_types=1);

namespace Gfh\Core\Service;

use Gfh\Core\Auth\StaffUser;
use Gfh\Core\Config\Config;
use Gfh\Core\Http\HttpException;
use Gfh\Core\Repository\SuperAdminAuditRepository;
use Gfh\Core\Repository\SuperAdminOrganizationRepository;
use Gfh\Core\Support\Decimal;
use Gfh\Core\Support\SuperAdminPeriod;

/**
 * Read-only Super Admin Overview service (SA.1b core registry + SA.3b-2 consolidated org_contract financials).
 *
 * Returns organization status counts, the registry list, the 10 newest core audit events,
 * and (when consolidation/reader services are wired) period financials, 7-day sparklines,
 * current cross-organization operational indicators, and alerts grouped by organization.
 */
final class SuperAdminOverviewService
{
    public const RECENT_LIMIT = 10;

    /** @var array<string, string> */
    public const PRESETS = [
        SuperAdminPeriod::PRESET_TODAY => 'Today',
        SuperAdminPeriod::PRESET_MONTH_TO_DATE => 'Month to date',
        SuperAdminPeriod::PRESET_LAST_30_DAYS => 'Last 30 days',
    ];

    /** @var list<array{key: string, label: string}> */
    private const INDICATOR_DEFS = [
        ['key' => 'open_purchase_orders', 'label' => 'Open purchase orders'],
        ['key' => 'overdue_purchase_orders', 'label' => 'Overdue purchase orders'],
        ['key' => 'low_stock_variants', 'label' => 'Low-stock variants'],
        ['key' => 'out_of_stock_variants', 'label' => 'Out-of-stock variants'],
        ['key' => 'active_orders', 'label' => 'Active orders'],
    ];

    public function __construct(
        private readonly SuperAdminOrganizationRepository $organizations,
        private readonly SuperAdminAuditRepository $audit,
        private readonly PermissionService $permissions,
        private readonly ?SuperAdminConsolidationService $consolidation = null,
        private readonly ?OrganizationContractReader $reader = null,
    ) {
    }

    /**
     * @return array{
     *     counts: array{total: int, active: int, suspended: int, archived: int},
     *     organizations: list<array<string, mixed>>,
     *     recent_activity: list<array<string, mixed>>,
     *     financial: array<string, mixed>,
     * }
     * @throws HttpException 403 when the actor lacks overview:view
     */
    public function overview(
        StaffUser $actor,
        string $preset = SuperAdminPeriod::PRESET_LAST_30_DAYS,
        ?\DateTimeImmutable $now = null,
    ): array {
        $this->permissions->assert($actor, null, 'overview', 'view');

        $counts = $this->organizations->countByStatus();
        $orgRows = $this->organizations->list();
        $recentRows = $this->audit->recent(self::RECENT_LIMIT);

        $normalizedPreset = trim($preset) === '' ? SuperAdminPeriod::PRESET_LAST_30_DAYS : strtolower(trim($preset));
        $period = SuperAdminPeriod::preset($normalizedPreset, $now);

        $financial = $this->buildFinancialSection($actor, $period, $normalizedPreset, $now);

        return [
            'counts' => $counts,
            'organizations' => array_map(
                static fn (array $row): array => SuperAdminOrganizationQueryService::presentListRow($row),
                $orgRows,
            ),
            'recent_activity' => array_map(
                static fn (array $row): array => SuperAdminAuditQueryService::presentEvent($row),
                $recentRows,
            ),
            'financial' => $financial,
        ];
    }

    /** @return array<string, mixed> */
    private function buildFinancialSection(
        StaffUser $actor,
        SuperAdminPeriod $period,
        string $requestedPreset,
        ?\DateTimeImmutable $now,
    ): array {
        if ($this->consolidation === null) {
            return [
                'valid' => true,
                'errors' => [],
                'requested_preset' => $requestedPreset,
                'presets' => self::PRESETS,
                'period' => null,
                'totals' => null,
                'organizations' => [],
                'excluded' => [],
                'sparkline_series' => [],
                'trend_series' => [],
                'indicators' => [],
                'indicators_as_of_manila' => '—',
                'indicators_included_count' => 0,
                'alerts_by_org' => [],
                'alerts_total' => 0,
                'all_down' => false,
            ];
        }

        if (!$period->isValid()) {
            return [
                'valid' => false,
                'errors' => $period->errors,
                'requested_preset' => $requestedPreset,
                'presets' => self::PRESETS,
                'period' => null,
                'totals' => null,
                'organizations' => [],
                'excluded' => [],
                'sparkline_series' => [],
                'trend_series' => [],
                'indicators' => [],
                'indicators_as_of_manila' => '—',
                'indicators_included_count' => 0,
                'alerts_by_org' => [],
                'alerts_total' => 0,
                'all_down' => false,
            ];
        }

        $consolidated = $this->consolidation->consolidate($actor, $period, [], 'overview');
        $series = is_array($consolidated['series'] ?? null) ? $consolidated['series'] : [];
        $sparklineSeries = $series;

        // In Today mode, headline figures stay on today while sparklines and trend show the trailing 7 days.
        if ($period->key === SuperAdminPeriod::PRESET_TODAY) {
            $zone = new \DateTimeZone(Config::TIMEZONE);
            $todayDt = \DateTimeImmutable::createFromFormat('!Y-m-d', $period->to, $zone)
                ?: new \DateTimeImmutable('today', $zone);
            $sevenDaysAgo = $todayDt->modify('-6 days')->format('Y-m-d');
            $trailingPeriod = SuperAdminPeriod::range($sevenDaysAgo, $period->to, $now);
            if ($trailingPeriod->isValid()) {
                $trailing = $this->consolidation->consolidate($actor, $trailingPeriod, [], 'overview');
                $sparklineSeries = is_array($trailing['series'] ?? null) ? $trailing['series'] : $series;
            }
        }

        $includedOrgs = is_array($consolidated['organizations'] ?? null) ? $consolidated['organizations'] : [];
        $excludedOrgs = is_array($consolidated['excluded'] ?? null) ? $consolidated['excluded'] : [];
        $totals = is_array($consolidated['totals'] ?? null) ? $consolidated['totals'] : [];

        [$indicators, $indicatorsAsOf, $indicatorsCount] = $this->aggregateIndicators($includedOrgs);
        [$alertsByOrg, $alertsTotal] = $this->collectAlerts($includedOrgs);

        $allDown = count($includedOrgs) === 0 && count($excludedOrgs) > 0;

        return [
            'valid' => true,
            'errors' => [],
            'requested_preset' => $period->key,
            'presets' => self::PRESETS,
            'period' => $consolidated['period'],
            'totals' => $totals,
            'organizations' => $includedOrgs,
            'excluded' => $excludedOrgs,
            'sparkline_series' => $sparklineSeries,
            'trend_series' => $period->key === SuperAdminPeriod::PRESET_TODAY ? $sparklineSeries : $series,
            'indicators' => $indicators,
            'indicators_as_of_manila' => $indicatorsAsOf,
            'indicators_included_count' => $indicatorsCount,
            'alerts_by_org' => $alertsByOrg,
            'alerts_total' => $alertsTotal,
            'all_down' => $allDown,
        ];
    }

    /**
     * @param list<array<string, mixed>> $includedOrgs
     * @return array{0: list<array{kpi_key: string, label: string, value: int, value_display: string}>, 1: string, 2: int}
     */
    private function aggregateIndicators(array $includedOrgs): array
    {
        $sums = [];
        foreach (self::INDICATOR_DEFS as $def) {
            $sums[$def['key']] = 0;
        }

        $latestAsOf = null;
        $includedCount = 0;

        if ($this->reader !== null) {
            foreach ($includedOrgs as $org) {
                $slug = (string) ($org['slug'] ?? '');
                if ($slug === '') {
                    continue;
                }
                $result = $this->reader->kpis($slug);
                if (!$result->isOk()) {
                    continue;
                }
                $includedCount++;
                if ($result->asOf !== null && ($latestAsOf === null || $result->asOf > $latestAsOf)) {
                    $latestAsOf = $result->asOf;
                }
                $rows = is_array($result->data) ? $result->data : [];
                foreach ($rows as $row) {
                    $key = (string) ($row['kpi_key'] ?? '');
                    if (!array_key_exists($key, $sums)) {
                        continue;
                    }
                    $parsed = Decimal::parse((string) ($row['value'] ?? '0'), 0);
                    if ($parsed !== null) {
                        $sums[$key] += $parsed;
                    }
                }
            }
        }

        $items = [];
        foreach (self::INDICATOR_DEFS as $def) {
            $val = $sums[$def['key']];
            $items[] = [
                'kpi_key' => $def['key'],
                'label' => $def['label'],
                'value' => $val,
                'value_display' => number_format($val),
            ];
        }

        return [
            $items,
            SuperAdminOrganizationQueryService::formatManila($latestAsOf),
            $includedCount,
        ];
    }

    /**
     * @param list<array<string, mixed>> $includedOrgs
     * @return array{0: list<array{slug: string, name: string, short_name: string, as_of_manila: string, total: int, alerts: list<array<string, string>>}>, 1: int}
     */
    private function collectAlerts(array $includedOrgs): array
    {
        if ($this->reader === null) {
            return [[], 0];
        }

        $groups = [];
        $total = 0;

        foreach ($includedOrgs as $org) {
            $slug = (string) ($org['slug'] ?? '');
            if ($slug === '') {
                continue;
            }
            $result = $this->reader->alerts($slug);
            if (!$result->isOk()) {
                continue;
            }
            $rows = is_array($result->data) ? $result->data : [];
            if ($rows === []) {
                continue;
            }

            $alerts = [];
            foreach ($rows as $row) {
                $severity = strtolower(trim((string) ($row['severity'] ?? 'info')));
                $alertType = (string) ($row['alert_type'] ?? '');
                $alerts[] = [
                    'alert_type' => $alertType,
                    'type_label' => SuperAdminOrganizationQueryService::alertTypeLabel($alertType),
                    'severity' => $severity,
                    'severity_label' => SuperAdminOrganizationQueryService::severityLabel($severity),
                    'severity_tone' => SuperAdminOrganizationQueryService::severityTone($severity),
                    'message' => (string) ($row['message'] ?? ''),
                    'raised_at_manila' => SuperAdminOrganizationQueryService::formatManila($row['raised_at'] ?? null),
                ];
            }

            $total += count($alerts);
            $groups[] = [
                'slug' => $slug,
                'name' => (string) ($org['name'] ?? $slug),
                'short_name' => (string) ($org['short_name'] ?? ''),
                'as_of_manila' => SuperAdminOrganizationQueryService::formatManila($result->asOf),
                'total' => count($alerts),
                'alerts' => $alerts,
            ];
        }

        return [$groups, $total];
    }
}
