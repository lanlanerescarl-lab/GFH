<?php

declare(strict_types=1);

namespace Gfh\Core\Service;

use Gfh\Core\Auth\StaffUser;
use Gfh\Core\Config\Config;
use Gfh\Core\Http\HttpException;
use Gfh\Core\Repository\SuperAdminOrganizationRepository;
use Gfh\Core\Support\Decimal;
use Gfh\Core\Support\Format;
use Gfh\Core\Support\SuperAdminPeriod;

/**
 * Read-only Consolidated Reports service (SA.3b-2).
 *
 * Reads only org_contract views (daily_sales, order_stage_counts, measures) via
 * SuperAdminConsolidationService and OrganizationContractReader. Enforces
 * PermissionService::can($actor, null, 'consolidated_reports', 'view').
 */
final class SuperAdminReportsService
{
    /** @var array<string, string> */
    public const PERIOD_TYPES = [
        SuperAdminPeriod::TYPE_DAY => 'Day',
        SuperAdminPeriod::TYPE_MONTH => 'Month',
        SuperAdminPeriod::TYPE_YEAR => 'Year',
        SuperAdminPeriod::TYPE_RANGE => 'Date range',
    ];

    /** @var array<string, string> */
    public const TABS = [
        'breakdown' => 'Period breakdown',
        'comparison' => 'Organization comparison',
        'stages' => 'Order stages',
        'measures' => 'Extension measures',
    ];

    public function __construct(
        private readonly SuperAdminOrganizationRepository $organizations,
        private readonly SuperAdminConsolidationService $consolidation,
        private readonly OrganizationContractReader $reader,
        private readonly PermissionService $permissions,
    ) {
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     * @throws HttpException 403 when the actor lacks consolidated_reports:view
     */
    public function report(
        StaffUser $actor,
        array $query = [],
        ?\DateTimeImmutable $now = null,
    ): array {
        $this->permissions->assert($actor, null, 'consolidated_reports', 'view');

        $activeOrgs = $this->organizations->list(null, 'active');
        $availableOrgs = [];
        $knownSlugs = [];
        foreach ($activeOrgs as $row) {
            $slug = (string) ($row['slug'] ?? '');
            if ($slug === '') {
                continue;
            }
            $knownSlugs[$slug] = true;
            $availableOrgs[] = [
                'slug' => $slug,
                'name' => (string) ($row['name'] ?? $slug),
                'short_name' => (string) ($row['short_name'] ?? ''),
            ];
        }

        $rawType = is_string($query['type'] ?? null) ? strtolower(trim($query['type'])) : '';
        $type = $rawType === '' ? SuperAdminPeriod::TYPE_MONTH : $rawType;

        $rawTab = is_string($query['tab'] ?? null) ? strtolower(trim($query['tab'])) : '';
        $tab = array_key_exists($rawTab, self::TABS) ? $rawTab : 'breakdown';

        $compare = self::toBool($query['compare'] ?? null);
        $selectedSlugs = self::cleanSelectedSlugs($query['orgs'] ?? null, $knownSlugs);

        $zone = new \DateTimeZone(Config::TIMEZONE);
        $today = $now !== null ? $now->setTimezone($zone) : new \DateTimeImmutable('now', $zone);

        $inputs = [
            'type' => $type,
            'date' => is_string($query['date'] ?? null) && trim($query['date']) !== ''
                ? trim($query['date'])
                : ($type === SuperAdminPeriod::TYPE_DAY ? $today->format('Y-m-d') : ''),
            'month' => is_string($query['month'] ?? null) && trim($query['month']) !== ''
                ? trim($query['month'])
                : ($type === SuperAdminPeriod::TYPE_MONTH ? $today->format('Y-m') : ''),
            'year' => is_string($query['year'] ?? null) && trim($query['year']) !== ''
                ? trim($query['year'])
                : ($type === SuperAdminPeriod::TYPE_YEAR ? $today->format('Y') : ''),
            'from' => is_string($query['from'] ?? null) ? trim($query['from']) : '',
            'to' => is_string($query['to'] ?? null) ? trim($query['to']) : '',
            'tab' => $tab,
            'compare' => $compare,
            'orgs' => $selectedSlugs,
        ];

        $period = SuperAdminPeriod::resolve($type, $query, $now);
        if (!$period->isValid()) {
            return [
                'valid' => false,
                'errors' => $period->errors,
                'inputs' => $inputs,
                'available_orgs' => $availableOrgs,
                'period' => null,
                'totals' => null,
                'breakdown_rows' => [],
                'organizations' => [],
                'excluded' => [],
                'stages' => [],
                'measures' => [],
                'all_down' => false,
            ];
        }

        $consolidated = $this->consolidation->consolidate(
            $actor,
            $period,
            $selectedSlugs,
            'consolidated_reports',
        );

        $includedOrgs = is_array($consolidated['organizations'] ?? null) ? $consolidated['organizations'] : [];
        $excludedOrgs = is_array($consolidated['excluded'] ?? null) ? $consolidated['excluded'] : [];
        $series = is_array($consolidated['series'] ?? null) ? $consolidated['series'] : [];
        $totals = is_array($consolidated['totals'] ?? null) ? $consolidated['totals'] : [];

        $breakdownRows = $type === SuperAdminPeriod::TYPE_YEAR
            ? self::groupSeriesByMonth($series)
            : self::presentDailyBreakdown($series);

        $stages = $tab === 'stages' ? $this->collectStages($includedOrgs) : [];
        $measures = $tab === 'measures' ? $this->collectMeasures($includedOrgs) : [];
        $allDown = count($includedOrgs) === 0 && count($excludedOrgs) > 0;

        return [
            'valid' => true,
            'errors' => [],
            'inputs' => $inputs,
            'available_orgs' => $availableOrgs,
            'period' => $consolidated['period'],
            'totals' => $totals,
            'breakdown_rows' => $breakdownRows,
            'organizations' => $includedOrgs,
            'excluded' => $excludedOrgs,
            'stages' => $stages,
            'measures' => $measures,
            'all_down' => $allDown,
        ];
    }

    /**
     * @param array<string, true> $knownSlugs
     * @return list<string>
     */
    private static function cleanSelectedSlugs(mixed $raw, array $knownSlugs): array
    {
        $items = is_array($raw) ? $raw : (is_string($raw) ? [$raw] : []);
        $selected = [];
        foreach ($items as $item) {
            if (!is_string($item)) {
                continue;
            }
            $slug = strtolower(trim($item));
            if ($slug !== '' && isset($knownSlugs[$slug]) && !in_array($slug, $selected, true)) {
                $selected[] = $slug;
            }
        }

        return $selected;
    }

    private static function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (!is_string($value) && !is_int($value)) {
            return false;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'on', 'yes'], true);
    }

    /**
     * @param list<array<string, mixed>> $series
     * @return list<array<string, mixed>>
     */
    private static function presentDailyBreakdown(array $series): array
    {
        $rows = [];
        foreach ($series as $point) {
            $rows[] = [
                'key' => (string) ($point['date'] ?? ''),
                'label' => (string) ($point['date_display'] ?? $point['date'] ?? ''),
                'has_sales' => (bool) ($point['has_sales'] ?? false),
                'net_revenue' => (string) ($point['net_revenue'] ?? '0.00'),
                'cost' => (string) ($point['cost'] ?? '0.00'),
                'gross_profit' => $point['gross_profit'] ?? null,
                'gross_profit_display' => (string) ($point['gross_profit_display'] ?? SuperAdminConsolidationService::NO_SALES_LABEL),
                'units' => (string) ($point['units'] ?? '0.000'),
                'orders' => (int) ($point['orders'] ?? 0),
                'cost_complete_pct' => $point['cost_complete_pct'] ?? null,
                'cost_complete_display' => (string) ($point['cost_complete_display'] ?? SuperAdminConsolidationService::NO_SALES_LABEL),
            ];
        }

        return $rows;
    }

    /**
     * Groups daily series into calendar months using exact integer Decimal math (never floats).
     *
     * @param list<array<string, mixed>> $series
     * @return list<array<string, mixed>>
     */
    private static function groupSeriesByMonth(array $series): array
    {
        $buckets = [];
        foreach ($series as $point) {
            $date = (string) ($point['date'] ?? '');
            if (strlen($date) < 7) {
                continue;
            }
            $monthKey = substr($date, 0, 7);
            if (!isset($buckets[$monthKey])) {
                $buckets[$monthKey] = [
                    'net' => 0,
                    'cost' => 0,
                    'profit' => 0,
                    'units' => 0,
                    'orders' => 0,
                    'weighted_sum' => 0,
                    'weight_denom' => 0,
                    'unweighted_sum' => 0,
                    'unweighted_count' => 0,
                ];
            }

            $net = Decimal::parse((string) ($point['net_revenue'] ?? '0'), 2) ?? 0;
            $cost = Decimal::parse((string) ($point['cost'] ?? '0'), 2) ?? 0;
            $profit = $point['gross_profit'] !== null
                ? (Decimal::parse((string) $point['gross_profit'], 2) ?? 0)
                : 0;
            $units = Decimal::parse((string) ($point['units'] ?? '0'), 3) ?? 0;
            $orders = (int) ($point['orders'] ?? 0);

            $buckets[$monthKey]['net'] += $net;
            $buckets[$monthKey]['cost'] += $cost;
            $buckets[$monthKey]['profit'] += $profit;
            $buckets[$monthKey]['units'] += $units;
            $buckets[$monthKey]['orders'] += $orders;

            $pctRaw = $point['cost_complete_pct'] ?? null;
            if ($pctRaw !== null && $pctRaw !== '') {
                $pctTenths = Decimal::parse((string) $pctRaw, 1);
                if ($pctTenths !== null) {
                    $buckets[$monthKey]['unweighted_sum'] += $pctTenths;
                    $buckets[$monthKey]['unweighted_count']++;
                    if ($net > 0) {
                        $buckets[$monthKey]['weighted_sum'] += Decimal::mul($net, $pctTenths);
                        $buckets[$monthKey]['weight_denom'] += $net;
                    }
                }
            }
        }

        $zone = new \DateTimeZone(Config::TIMEZONE);
        $rows = [];
        foreach ($buckets as $monthKey => $bucket) {
            $dt = \DateTimeImmutable::createFromFormat('!Y-m', $monthKey, $zone);
            $label = $dt !== false ? $dt->format('M Y') : $monthKey;

            $hasSales = $bucket['orders'] > 0 || $bucket['net'] !== 0 || $bucket['units'] !== 0;
            $pctStr = null;
            if ($hasSales) {
                if ($bucket['weight_denom'] > 0) {
                    $pctTenths = Decimal::mulDiv($bucket['weighted_sum'], 1, $bucket['weight_denom']);
                    $pctStr = Decimal::format($pctTenths, 1);
                } elseif ($bucket['unweighted_count'] > 0) {
                    $pctTenths = Decimal::mulDiv($bucket['unweighted_sum'], 1, $bucket['unweighted_count']);
                    $pctStr = Decimal::format($pctTenths, 1);
                }
            }

            $profitStr = $hasSales ? Decimal::format($bucket['profit'], 2) : null;
            $rows[] = [
                'key' => $monthKey,
                'label' => $label,
                'has_sales' => $hasSales,
                'net_revenue' => Decimal::format($bucket['net'], 2),
                'cost' => Decimal::format($bucket['cost'], 2),
                'gross_profit' => $profitStr,
                'gross_profit_display' => $profitStr !== null
                    ? Format::peso($profitStr)
                    : SuperAdminConsolidationService::NO_SALES_LABEL,
                'units' => Decimal::format($bucket['units'], 3),
                'orders' => $bucket['orders'],
                'cost_complete_pct' => $pctStr,
                'cost_complete_display' => $pctStr !== null
                    ? $pctStr . '%'
                    : SuperAdminConsolidationService::NO_SALES_LABEL,
            ];
        }

        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $includedOrgs
     * @return list<array<string, mixed>>
     */
    private function collectStages(array $includedOrgs): array
    {
        $rows = [];
        foreach ($includedOrgs as $org) {
            $slug = (string) ($org['slug'] ?? '');
            if ($slug === '') {
                continue;
            }
            $result = $this->reader->orderStageCounts($slug);
            if (!$result->isOk()) {
                continue;
            }
            $stageRows = is_array($result->data) ? $result->data : [];
            foreach ($stageRows as $stage) {
                $group = (string) ($stage['mapped_group'] ?? '');
                $rows[] = [
                    'org_slug' => $slug,
                    'org_name' => (string) ($org['name'] ?? $slug),
                    'stage_label' => (string) ($stage['stage_label'] ?? ''),
                    'stage_key' => (string) ($stage['stage_key'] ?? ''),
                    'mapped_group' => $group,
                    'mapped_group_label' => SuperAdminOrganizationQueryService::mappedGroupLabel($group),
                    'mapped_group_tone' => SuperAdminOrganizationQueryService::mappedGroupTone($group),
                    'order_count' => (int) ($stage['order_count'] ?? 0),
                ];
            }
        }

        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $includedOrgs
     * @return list<array<string, mixed>>
     */
    private function collectMeasures(array $includedOrgs): array
    {
        $rows = [];
        foreach ($includedOrgs as $org) {
            $slug = (string) ($org['slug'] ?? '');
            if ($slug === '') {
                continue;
            }
            $result = $this->reader->measures($slug);
            if (!$result->isOk()) {
                continue;
            }
            $measureRows = is_array($result->data) ? $result->data : [];
            foreach ($measureRows as $measure) {
                $rawValue = $measure['value'] ?? null;
                $unit = $measure['unit'] ?? null;
                $rows[] = [
                    'org_slug' => $slug,
                    'org_name' => (string) ($org['name'] ?? $slug),
                    'measure_key' => (string) ($measure['measure_key'] ?? ''),
                    'label' => (string) ($measure['label'] ?? ''),
                    'value_display' => $rawValue !== null && (string) $rawValue !== ''
                        ? SuperAdminOrganizationQueryService::formatNumericString((string) $rawValue)
                        : '—',
                    'unit' => $unit !== null && (string) $unit !== '' ? (string) $unit : '—',
                    'as_of_manila' => SuperAdminOrganizationQueryService::formatManila($measure['as_of'] ?? null),
                ];
            }
        }

        return $rows;
    }
}
