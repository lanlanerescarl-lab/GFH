<?php

declare(strict_types=1);

namespace Gfh\Core\Service;

use Gfh\Core\Auth\StaffUser;
use Gfh\Core\Http\HttpException;
use Gfh\Core\Repository\SuperAdminOrganizationRepository;
use Gfh\Core\Support\Decimal;
use Gfh\Core\Support\Format;
use Gfh\Core\Support\SuperAdminPeriod;

/**
 * Pure read-only sales consolidation across active, connected organizations (SA.3b-1).
 *
 * Reads only org_contract.daily_sales through the memoizing OrganizationContractReader,
 * excludes non-ok organizations with their state, computes exact decimal totals,
 * net-sales-weighted group cost completeness, prior-period comparisons, and per-day series.
 */
final class SuperAdminConsolidationService
{
    public const NO_SALES_LABEL = 'No sales in period';
    public const COST_COMPLETE_BASIS = 'weighted by net sales';

    public function __construct(
        private readonly SuperAdminOrganizationRepository $organizations,
        private readonly OrganizationContractReader $reader,
        private readonly PermissionService $permissions,
    ) {
    }

    /**
     * Consolidates sales across active organizations for the given Asia/Manila period.
     *
     * @param list<string> $organizationSlugs optional slug filter (empty means all active organizations)
     * @return array<string, mixed>
     * @throws HttpException 403 when the actor lacks view permission on $module
     */
    public function consolidate(
        StaffUser $actor,
        SuperAdminPeriod $period,
        array $organizationSlugs = [],
        string $module = 'consolidated_reports',
    ): array {
        if (!in_array($module, ['consolidated_reports', 'overview'], true)) {
            throw HttpException::forbidden();
        }
        $this->permissions->assert($actor, null, $module, 'view');

        if (!$period->isValid()) {
            return [
                'valid' => false,
                'errors' => $period->errors,
                'period' => null,
                'totals' => self::emptyTotals(0, 0),
                'organizations' => [],
                'excluded' => [],
                'series' => [],
            ];
        }

        $orgRows = $this->organizations->list(null, 'active');
        if ($organizationSlugs !== []) {
            $wanted = array_flip(array_values(array_unique(array_map(
                static fn (string $slug): string => strtolower(trim($slug)),
                $organizationSlugs,
            ))));
            $orgRows = array_values(array_filter(
                $orgRows,
                static fn (array $row): bool => isset($wanted[strtolower((string) ($row['slug'] ?? ''))]),
            ));
        }

        $included = [];
        $excluded = [];

        /** @var array<string, list<array{net_centavos: int, cost_centavos: int, profit_centavos: int, units_milli: int, orders: int, pct_hundredths: ?int}>> $dailyBuckets */
        $dailyBuckets = [];
        foreach ($period->dates() as $date) {
            $dailyBuckets[$date] = [];
        }

        foreach ($orgRows as $row) {
            $slug = (string) ($row['slug'] ?? '');
            $currentResult = $this->reader->dailySales($slug, $period->from, $period->to);
            if (!$currentResult->isOk()) {
                $excluded[] = self::presentExcluded($row, $currentResult);
                continue;
            }

            $priorResult = $this->reader->dailySales($slug, $period->priorFrom, $period->priorTo);
            if (!$priorResult->isOk()) {
                $excluded[] = self::presentExcluded($row, $priorResult);
                continue;
            }

            /** @var list<array<string, mixed>> $currentRows */
            $currentRows = is_array($currentResult->data) ? $currentResult->data : [];
            /** @var list<array<string, mixed>> $priorRows */
            $priorRows = is_array($priorResult->data) ? $priorResult->data : [];

            $currentSummary = self::summarizeRows($currentRows);
            $priorSummary = self::summarizeRows($priorRows);

            foreach ($currentRows as $dayRow) {
                $date = (string) ($dayRow['date'] ?? '');
                if (!isset($dailyBuckets[$date])) {
                    continue;
                }
                $dailyBuckets[$date][] = self::parseDayRow($dayRow);
            }

            $included[] = [
                'row' => $row,
                'as_of' => $currentResult->asOf,
                'current' => $currentSummary,
                'prior' => $priorSummary,
            ];
        }

        // Compute group totals by summing included organizations' exact integer figures
        // and weighting cost_complete_pct by each organization's net_revenue for the period.
        $groupCurrent = self::aggregateOrganizationSummaries(array_column($included, 'current'));
        $groupPrior = self::aggregateOrganizationSummaries(array_column($included, 'prior'));

        $groupNetCentavos = $groupCurrent['net_centavos'];
        $orgPresentations = [];
        foreach ($included as $entry) {
            $orgRow = $entry['row'];
            $cur = $entry['current'];
            $pri = $entry['prior'];

            $sharePct = $groupNetCentavos > 0 && $cur['net_centavos'] >= 0
                ? Decimal::format(Decimal::mulDiv($cur['net_centavos'], 1000, $groupNetCentavos), 1)
                : null;

            $orgPresentations[] = [
                'id' => (string) ($orgRow['id'] ?? ''),
                'slug' => (string) ($orgRow['slug'] ?? ''),
                'name' => (string) ($orgRow['name'] ?? ''),
                'short_name' => (string) ($orgRow['short_name'] ?? ''),
                'as_of' => $entry['as_of'],
                'as_of_manila' => SuperAdminOrganizationQueryService::formatManila($entry['as_of']),
                'has_sales' => $cur['has_sales'],
                'net_revenue' => Decimal::format($cur['net_centavos'], 2),
                'cost' => Decimal::format($cur['cost_centavos'], 2),
                'gross_profit' => $cur['has_sales'] ? Decimal::format($cur['profit_centavos'], 2) : null,
                'gross_profit_display' => $cur['has_sales']
                    ? Format::peso(Decimal::format($cur['profit_centavos'], 2))
                    : self::NO_SALES_LABEL,
                'units' => Decimal::format($cur['units_milli'], 3),
                'orders' => $cur['orders'],
                'cost_complete_pct' => $cur['pct_tenths'] !== null ? Decimal::format($cur['pct_tenths'], 1) : null,
                'cost_complete_display' => $cur['has_sales'] && $cur['pct_tenths'] !== null
                    ? Decimal::format($cur['pct_tenths'], 1) . '%'
                    : self::NO_SALES_LABEL,
                'sales_share_pct' => $sharePct,
                'prior' => self::formatSummary($pri, includeBasis: false),
                'comparison' => self::compareSummaries($cur, $pri),
            ];
        }

        $series = [];
        foreach ($dailyBuckets as $date => $dayEntries) {
            $daySummary = self::aggregateDayEntries($dayEntries);
            $series[] = [
                'date' => $date,
                'date_display' => Format::date($date),
                'has_sales' => $daySummary['has_sales'],
                'net_revenue' => Decimal::format($daySummary['net_centavos'], 2),
                'cost' => Decimal::format($daySummary['cost_centavos'], 2),
                'gross_profit' => $daySummary['has_sales'] ? Decimal::format($daySummary['profit_centavos'], 2) : null,
                'gross_profit_display' => $daySummary['has_sales']
                    ? Format::peso(Decimal::format($daySummary['profit_centavos'], 2))
                    : self::NO_SALES_LABEL,
                'units' => Decimal::format($daySummary['units_milli'], 3),
                'orders' => $daySummary['orders'],
                'cost_complete_pct' => $daySummary['pct_tenths'] !== null ? Decimal::format($daySummary['pct_tenths'], 1) : null,
                'cost_complete_display' => $daySummary['has_sales'] && $daySummary['pct_tenths'] !== null
                    ? Decimal::format($daySummary['pct_tenths'], 1) . '%'
                    : self::NO_SALES_LABEL,
            ];
        }

        $totalsCurrent = self::formatSummary($groupCurrent, includeBasis: true);
        $totals = $totalsCurrent + [
            'included_count' => count($included),
            'excluded_count' => count($excluded),
            'prior' => self::formatSummary($groupPrior, includeBasis: true),
            'comparison' => self::compareSummaries($groupCurrent, $groupPrior),
        ];

        return [
            'valid' => true,
            'errors' => [],
            'period' => [
                'key' => $period->key,
                'label' => $period->label,
                'from' => $period->from,
                'to' => $period->to,
                'days' => $period->days,
                'prior_from' => $period->priorFrom,
                'prior_to' => $period->priorTo,
            ],
            'totals' => $totals,
            'organizations' => $orgPresentations,
            'excluded' => $excluded,
            'series' => $series,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: string, slug: string, name: string, short_name: string, state: string, label: string, message: string}
     */
    private static function presentExcluded(array $row, OrganizationContractResult $result): array
    {
        return [
            'id' => (string) ($row['id'] ?? ''),
            'slug' => (string) ($row['slug'] ?? ''),
            'name' => (string) ($row['name'] ?? ''),
            'short_name' => (string) ($row['short_name'] ?? ''),
            'state' => $result->state,
            'label' => $result->label,
            'message' => $result->message ?? OrganizationContractResult::MESSAGE_UNREACHABLE,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{net_centavos: int, cost_centavos: int, profit_centavos: int, units_milli: int, orders: int, pct_hundredths: ?int}
     */
    private static function parseDayRow(array $row): array
    {
        $pctRaw = $row['cost_complete_pct'] ?? null;

        return [
            'net_centavos' => self::parseToScale($row['net_revenue'] ?? '0', 2),
            'cost_centavos' => self::parseToScale($row['cost'] ?? '0', 2),
            'profit_centavos' => self::parseToScale($row['gross_profit'] ?? '0', 2),
            'units_milli' => self::parseToScale($row['units'] ?? '0', 3),
            'orders' => (int) ($row['orders'] ?? 0),
            'pct_hundredths' => $pctRaw !== null && trim((string) $pctRaw) !== ''
                ? self::parseToScale($pctRaw, 2)
                : null,
        ];
    }

    /**
     * Summarizes a single organization's daily_sales rows over a period.
     *
     * @param list<array<string, mixed>> $rows
     * @return array{has_sales: bool, net_centavos: int, cost_centavos: int, profit_centavos: int, units_milli: int, orders: int, pct_hundredths: ?int, pct_tenths: ?int}
     */
    private static function summarizeRows(array $rows): array
    {
        $entries = [];
        foreach ($rows as $row) {
            $entries[] = self::parseDayRow($row);
        }

        return self::aggregateDayEntries($entries);
    }

    /**
     * @param list<array{net_centavos: int, cost_centavos: int, profit_centavos: int, units_milli: int, orders: int, pct_hundredths: ?int}> $entries
     * @return array{has_sales: bool, net_centavos: int, cost_centavos: int, profit_centavos: int, units_milli: int, orders: int, pct_hundredths: ?int, pct_tenths: ?int}
     */
    private static function aggregateDayEntries(array $entries): array
    {
        $net = 0;
        $cost = 0;
        $profit = 0;
        $units = 0;
        $orders = 0;

        $weightedSum = 0;
        $weightDenom = 0;
        $unweightedSum = 0;
        $unweightedCount = 0;

        foreach ($entries as $entry) {
            $net += $entry['net_centavos'];
            $cost += $entry['cost_centavos'];
            $profit += $entry['profit_centavos'];
            $units += $entry['units_milli'];
            $orders += $entry['orders'];

            if ($entry['pct_hundredths'] !== null) {
                $unweightedSum += $entry['pct_hundredths'];
                $unweightedCount++;
                if ($entry['net_centavos'] > 0) {
                    $weightedSum += Decimal::mul($entry['net_centavos'], $entry['pct_hundredths']);
                    $weightDenom += $entry['net_centavos'];
                }
            }
        }

        $hasSales = $orders > 0 || $net !== 0 || $units !== 0;

        $pctHundredths = null;
        $pctTenths = null;
        if ($hasSales) {
            if ($weightDenom > 0) {
                $pctHundredths = Decimal::mulDiv($weightedSum, 1, $weightDenom);
                $pctTenths = Decimal::mulDiv($weightedSum, 1, 10 * $weightDenom);
            } elseif ($unweightedCount > 0) {
                $pctHundredths = Decimal::mulDiv($unweightedSum, 1, $unweightedCount);
                $pctTenths = Decimal::mulDiv($unweightedSum, 1, 10 * $unweightedCount);
            }
        }

        return [
            'has_sales' => $hasSales,
            'net_centavos' => $net,
            'cost_centavos' => $cost,
            'profit_centavos' => $profit,
            'units_milli' => $units,
            'orders' => $orders,
            'pct_hundredths' => $pctHundredths,
            'pct_tenths' => $pctTenths,
        ];
    }

    /**
     * Aggregates per-organization summaries into group totals, weighting cost completeness by each organization's net_revenue.
     *
     * @param list<array{has_sales: bool, net_centavos: int, cost_centavos: int, profit_centavos: int, units_milli: int, orders: int, pct_hundredths: ?int, pct_tenths: ?int}> $summaries
     * @return array{has_sales: bool, net_centavos: int, cost_centavos: int, profit_centavos: int, units_milli: int, orders: int, pct_hundredths: ?int, pct_tenths: ?int}
     */
    private static function aggregateOrganizationSummaries(array $summaries): array
    {
        $entries = [];
        foreach ($summaries as $summary) {
            if (!$summary['has_sales']) {
                continue;
            }
            $entries[] = [
                'net_centavos' => $summary['net_centavos'],
                'cost_centavos' => $summary['cost_centavos'],
                'profit_centavos' => $summary['profit_centavos'],
                'units_milli' => $summary['units_milli'],
                'orders' => $summary['orders'],
                'pct_hundredths' => $summary['pct_hundredths'],
            ];
        }

        return self::aggregateDayEntries($entries);
    }

    /**
     * @param array{has_sales: bool, net_centavos: int, cost_centavos: int, profit_centavos: int, units_milli: int, orders: int, pct_hundredths: ?int, pct_tenths: ?int} $summary
     * @return array<string, mixed>
     */
    private static function formatSummary(array $summary, bool $includeBasis): array
    {
        $hasSales = $summary['has_sales'];
        $pctStr = $hasSales && $summary['pct_tenths'] !== null
            ? Decimal::format($summary['pct_tenths'], 1)
            : null;
        $profitStr = $hasSales ? Decimal::format($summary['profit_centavos'], 2) : null;

        $costCompleteDisplay = self::NO_SALES_LABEL;
        if ($pctStr !== null) {
            $costCompleteDisplay = $includeBasis
                ? $pctStr . '% (' . self::COST_COMPLETE_BASIS . ')'
                : $pctStr . '%';
        }

        $formatted = [
            'has_sales' => $hasSales,
            'net_revenue' => Decimal::format($summary['net_centavos'], 2),
            'cost' => Decimal::format($summary['cost_centavos'], 2),
            'gross_profit' => $profitStr,
            'gross_profit_display' => $profitStr !== null ? Format::peso($profitStr) : self::NO_SALES_LABEL,
            'units' => Decimal::format($summary['units_milli'], 3),
            'orders' => $summary['orders'],
            'cost_complete_pct' => $pctStr,
            'cost_complete_display' => $costCompleteDisplay,
        ];

        if ($includeBasis) {
            $formatted['cost_complete_basis'] = self::COST_COMPLETE_BASIS;
        }

        return $formatted;
    }

    /**
     * @param array{has_sales: bool, net_centavos: int, cost_centavos: int, profit_centavos: int, units_milli: int, orders: int, pct_hundredths: ?int, pct_tenths: ?int} $current
     * @param array{has_sales: bool, net_centavos: int, cost_centavos: int, profit_centavos: int, units_milli: int, orders: int, pct_hundredths: ?int, pct_tenths: ?int} $prior
     * @return array<string, mixed>
     */
    private static function compareSummaries(array $current, array $prior): array
    {
        $netDelta = $current['net_centavos'] - $prior['net_centavos'];
        $costDelta = $current['cost_centavos'] - $prior['cost_centavos'];
        $unitsDelta = $current['units_milli'] - $prior['units_milli'];
        $ordersDelta = $current['orders'] - $prior['orders'];

        $bothHaveSales = $current['has_sales'] && $prior['has_sales'];
        $profitDelta = $bothHaveSales ? ($current['profit_centavos'] - $prior['profit_centavos']) : null;
        $profitPctChange = $bothHaveSales
            ? self::pctChange($profitDelta, $prior['profit_centavos'])
            : null;

        $pctDeltaPp = ($current['pct_tenths'] !== null && $prior['pct_tenths'] !== null)
            ? Decimal::format($current['pct_tenths'] - $prior['pct_tenths'], 1)
            : null;

        return [
            'net_revenue_delta' => Decimal::format($netDelta, 2),
            'net_revenue_pct_change' => self::pctChange($netDelta, $prior['net_centavos']),
            'cost_delta' => Decimal::format($costDelta, 2),
            'cost_pct_change' => self::pctChange($costDelta, $prior['cost_centavos']),
            'gross_profit_delta' => $profitDelta !== null ? Decimal::format($profitDelta, 2) : null,
            'gross_profit_pct_change' => $profitPctChange,
            'units_delta' => Decimal::format($unitsDelta, 3),
            'units_pct_change' => self::pctChange($unitsDelta, $prior['units_milli']),
            'orders_delta' => $ordersDelta,
            'orders_pct_change' => self::pctChange($ordersDelta, $prior['orders']),
            'cost_complete_delta_pp' => $pctDeltaPp,
        ];
    }

    private static function pctChange(int $delta, int $prior): ?string
    {
        if ($prior === 0) {
            return null;
        }

        return Decimal::format(Decimal::mulDiv($delta, 1000, abs($prior)), 1);
    }

    /** @return array<string, mixed> */
    private static function emptyTotals(int $includedCount, int $excludedCount): array
    {
        $empty = self::aggregateDayEntries([]);

        return self::formatSummary($empty, includeBasis: true) + [
            'included_count' => $includedCount,
            'excluded_count' => $excludedCount,
            'prior' => self::formatSummary($empty, includeBasis: true),
            'comparison' => self::compareSummaries($empty, $empty),
        ];
    }

    /**
     * Parses a numeric string/int to integer units at $scale, rounding half away from zero
     * if the source string has more fractional digits than $scale (never converts to float).
     */
    private static function parseToScale(mixed $value, int $scale): int
    {
        $parsed = Decimal::parse($value, $scale);
        if ($parsed !== null) {
            return $parsed;
        }

        $text = is_string($value) || is_int($value) ? trim((string) $value) : '';
        if (preg_match('/^(-?)(\d{1,12})(?:\.(\d+))?$/', $text, $matches) !== 1) {
            return 0;
        }

        $fraction = str_pad($matches[3] ?? '', $scale + 1, '0');
        $kept = $scale === 0 ? '' : substr($fraction, 0, $scale);
        $units = (int) ($matches[2] . $kept);

        if ((int) $fraction[$scale] >= 5) {
            ++$units;
        }

        return $matches[1] === '-' && $units !== 0 ? -$units : $units;
    }
}
