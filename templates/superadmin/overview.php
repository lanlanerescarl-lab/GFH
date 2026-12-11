<?php
/**
 * Group Overview (/superadmin) — SA.1b core registry + SA.3b-2 consolidated financials.
 *
 * @var \Gfh\Core\View\SuperAdminView $this
 * @var \Gfh\Core\View\SuperAdminAssetUrls $assets
 * @var string $basePath
 * @var array{total: int, active: int, suspended: int, archived: int} $counts
 * @var list<array<string, mixed>> $organizations
 * @var list<array<string, mixed>> $recentActivity
 * @var array<string, mixed> $financial optional
 */

use Gfh\Core\Support\Decimal;
use Gfh\Core\Support\Format;
use Gfh\Core\Service\SuperAdminConsolidationService;
use Gfh\Core\Service\SuperAdminOverviewService;
use Gfh\Core\Support\SuperAdminPeriod;

$counts ??= ['total' => 0, 'active' => 0, 'suspended' => 0, 'archived' => 0];
$organizations ??= [];
$recentActivity ??= [];
$financial ??= [];

$total = (int) ($counts['total'] ?? 0);
$orgNoun = $total === 1 ? 'organization' : 'organizations';
$subtitle = sprintf('Consolidated performance and operational health across %d GFH %s.', $total, $orgNoun);

$presets = is_array($financial['presets'] ?? null) ? $financial['presets'] : SuperAdminOverviewService::PRESETS;
$selectedPreset = (string) ($financial['requested_preset'] ?? SuperAdminPeriod::PRESET_LAST_30_DAYS);
$financialValid = (bool) ($financial['valid'] ?? true);
$financialErrors = is_array($financial['errors'] ?? null) ? $financial['errors'] : [];
$totals = is_array($financial['totals'] ?? null) ? $financial['totals'] : null;
$periodInfo = is_array($financial['period'] ?? null) ? $financial['period'] : null;
$includedOrgs = is_array($financial['organizations'] ?? null) ? $financial['organizations'] : [];
$excludedOrgs = is_array($financial['excluded'] ?? null) ? $financial['excluded'] : [];
$sparklineSeries = is_array($financial['sparkline_series'] ?? null) ? $financial['sparkline_series'] : [];
$trendSeries = is_array($financial['trend_series'] ?? null) ? $financial['trend_series'] : [];
$indicators = is_array($financial['indicators'] ?? null) ? $financial['indicators'] : [];
$alertsByOrg = is_array($financial['alerts_by_org'] ?? null) ? $financial['alerts_by_org'] : [];
$alertsTotal = (int) ($financial['alerts_total'] ?? 0);
$allDown = (bool) ($financial['all_down'] ?? false);

$periodNavHtml = '<nav class="sa-segmented" aria-label="Overview period">';
foreach ($presets as $key => $label) {
    $isActive = $financialValid && $key === $selectedPreset;
    $href = $basePath . '/superadmin?period=' . rawurlencode((string) $key);
    $periodNavHtml .= '<a class="sa-segmented__option' . ($isActive ? ' is-active' : '') . '" href="' . $this->e($href) . '"'
        . ($isActive ? ' aria-current="page"' : '') . '>' . $this->e((string) $label) . '</a>';
}
$periodNavHtml .= '</nav>';

$formatDelta = static function (?string $delta, ?string $pct, bool $money = false): string {
    if ($delta === null) {
        return 'No prior-period sales';
    }
    $num = Decimal::parse($delta, $money ? 2 : 3) ?? 0;
    $sign = $num > 0 ? '+' : '';
    $formattedDelta = $money ? ($sign . Format::peso($delta)) : ($sign . Format::qty($delta));
    if ($pct === null) {
        return $formattedDelta . ' vs prior';
    }
    $pctNum = Decimal::parse($pct, 1) ?? 0;
    $pctSign = $pctNum > 0 ? '+' : '';

    return sprintf('%s (%s%s%%) vs prior', $formattedDelta, $pctSign, $pct);
};

$formatIntDelta = static function (int $delta, ?string $pct): string {
    $sign = $delta > 0 ? '+' : '';
    if ($pct === null) {
        return $sign . $delta . ' vs prior';
    }
    $pctNum = Decimal::parse($pct, 1) ?? 0;
    $pctSign = $pctNum > 0 ? '+' : '';

    return sprintf('%s%d (%s%s%%) vs prior', $sign, $delta, $pctSign, $pct);
};

$this->layout('layout');
$this->start('title');
echo $this->e('Group Overview');
$this->end();

$this->start('head');
?>
    <script src="<?= $this->e($assets->shared('js/vendor/chart.js')) ?>" defer></script>
    <script type="module" src="<?= $this->e($assets->url('js/charts.js')) ?>"></script>
<?php
$this->end();
?>
<?= $this->partial('partials/page-header', [
    'title' => 'Group Overview',
    'subtitle' => $subtitle,
    'actionsHtml' => $periodNavHtml,
]) ?>

<?php if (!$financialValid): ?>
<div class="sa-flash sa-flash--danger" role="alert">
    <p class="sa-flash__title">Invalid period selection</p>
    <p class="sa-flash__message"><?= $this->e((string) ($financialErrors['period'] ?? 'Choose Today, Month to date, or Last 30 days.')) ?></p>
</div>
<?php elseif ($totals !== null): ?>
<?php
    $includedCount = (int) ($totals['included_count'] ?? 0);
    $excludedCount = (int) ($totals['excluded_count'] ?? 0);
    $activeTotal = $includedCount + $excludedCount;
    $comparison = is_array($totals['comparison'] ?? null) ? $totals['comparison'] : [];
    $periodLabel = (string) ($periodInfo['label'] ?? '');
    $periodRange = Format::date((string) ($periodInfo['from'] ?? '')) . ' – ' . Format::date((string) ($periodInfo['to'] ?? ''));

    $sparkLabels = [];
    $sparkGp = [];
    $sparkSales = [];
    $sparkOrders = [];
    $sparkUnits = [];
    $sparkPct = [];
    foreach ($sparklineSeries as $pt) {
        $sparkLabels[] = (string) ($pt['date_display'] ?? $pt['date'] ?? '');
        $sparkGp[] = (string) ($pt['gross_profit'] ?? '0');
        $sparkSales[] = (string) ($pt['net_revenue'] ?? '0');
        $sparkOrders[] = (string) ((int) ($pt['orders'] ?? 0));
        $sparkUnits[] = (string) ($pt['units'] ?? '0');
        $sparkPct[] = (string) ($pt['cost_complete_pct'] ?? '0');
    }

    $trendLabels = [];
    $trendGp = [];
    $trendSales = [];
    foreach ($trendSeries as $pt) {
        $trendLabels[] = (string) ($pt['date_display'] ?? $pt['date'] ?? '');
        $trendGp[] = (string) ($pt['gross_profit'] ?? '0');
        $trendSales[] = (string) ($pt['net_revenue'] ?? '0');
    }

    $orgChartLabels = [];
    $orgChartGp = [];
    $orgChartSales = [];
    foreach ($includedOrgs as $org) {
        $orgChartLabels[] = (string) ($org['name'] ?? $org['slug'] ?? '');
        $orgChartGp[] = (string) ($org['gross_profit'] ?? '0');
        $orgChartSales[] = (string) ($org['net_revenue'] ?? '0');
    }

    $costPctDelta = $comparison['cost_complete_delta_pp'] ?? null;
    $costDeltaLabel = 'No prior-period sales';
    if (is_string($costPctDelta)) {
        $ppNum = Decimal::parse($costPctDelta, 1) ?? 0;
        $ppSign = $ppNum > 0 ? '+' : '';
        $costDeltaLabel = $ppSign . $costPctDelta . ' pp vs prior';
    }
    $sparkHint = $selectedPreset === SuperAdminPeriod::PRESET_TODAY ? 'Trailing 7-day sparkline' : $periodRange;
?>
<section class="sa-section" aria-labelledby="sa-overview-financial-heading">
    <div class="sa-section__head">
        <div>
            <p class="sa-kicker"><?= $this->e($periodLabel) ?> · <?= $this->e($periodRange) ?></p>
            <h2 class="sa-section__title" id="sa-overview-financial-heading">Consolidated financial performance</h2>
        </div>
        <p class="sa-inclusion-note">
            Totals include <?= $this->e((string) $includedCount) ?> of <?= $this->e((string) $activeTotal) ?> active <?= $this->e($activeTotal === 1 ? 'organization' : 'organizations') ?>.
        </p>
    </div>

<?php if ($excludedOrgs !== []): ?>
    <div class="sa-flash sa-flash--warn" role="status">
        <p class="sa-flash__title">Excluded from totals (<?= $this->e((string) count($excludedOrgs)) ?>)</p>
        <p class="sa-flash__message">
<?php
    $excludedParts = [];
    foreach ($excludedOrgs as $ex) {
        $excludedParts[] = (string) ($ex['name'] ?? $ex['slug'] ?? '') . ' (' . (string) ($ex['label'] ?? 'Unavailable') . ')';
    }
    echo $this->e(implode(', ', $excludedParts));
?>
        </p>
    </div>
<?php endif; ?>

<?php if ($allDown): ?>
    <div class="card sa-notice-card">
        <p class="sa-notice-card__text">No connected active organizations are currently reachable. Financial totals, indicators, and alerts will appear once an organization is connected and reachable.</p>
    </div>
<?php else: ?>
    <div class="kpi-grid sa-kpi-grid">
        <article class="kpi-card">
            <div class="kpi-card__header">
                <p class="kpi-card__label">Gross Profit</p>
            </div>
            <p class="kpi-card__value"><?= $this->e((string) ($totals['gross_profit_display'] ?? SuperAdminConsolidationService::NO_SALES_LABEL)) ?></p>
            <p class="sa-kpi-delta"><?= $this->e($formatDelta($comparison['gross_profit_delta'] ?? null, $comparison['gross_profit_pct_change'] ?? null, true)) ?></p>
<?php if ($sparkLabels !== []): ?>
            <div class="sa-sparkline-wrap">
                <canvas data-chart="line" data-chart-sparkline data-chart-labels="<?= $this->e(implode('|', $sparkLabels)) ?>" data-chart-series="<?= $this->e('Gross Profit:' . implode(',', $sparkGp)) ?>" aria-label="Gross profit trend: <?= $this->e($sparkHint) ?>" role="img"></canvas>
            </div>
<?php endif; ?>
            <div class="kpi-card__meta"><span><?= $this->e($sparkHint) ?></span></div>
        </article>

        <article class="kpi-card">
            <div class="kpi-card__header">
                <p class="kpi-card__label">Net Sales (VAT-excl.)</p>
            </div>
            <p class="kpi-card__value"><?= $this->e(Format::peso((string) ($totals['net_revenue'] ?? '0.00'))) ?></p>
            <p class="sa-kpi-delta"><?= $this->e($formatDelta($comparison['net_revenue_delta'] ?? null, $comparison['net_revenue_pct_change'] ?? null, true)) ?></p>
<?php if ($sparkLabels !== []): ?>
            <div class="sa-sparkline-wrap">
                <canvas data-chart="line" data-chart-sparkline data-chart-labels="<?= $this->e(implode('|', $sparkLabels)) ?>" data-chart-series="<?= $this->e('Net Sales:' . implode(',', $sparkSales)) ?>" aria-label="Net sales trend: <?= $this->e($sparkHint) ?>" role="img"></canvas>
            </div>
<?php endif; ?>
            <div class="kpi-card__meta"><span><?= $this->e($sparkHint) ?></span></div>
        </article>

        <article class="kpi-card">
            <div class="kpi-card__header">
                <p class="kpi-card__label">Total Orders</p>
            </div>
            <p class="kpi-card__value"><?= $this->e(number_format((int) ($totals['orders'] ?? 0))) ?></p>
            <p class="sa-kpi-delta"><?= $this->e($formatIntDelta((int) ($comparison['orders_delta'] ?? 0), $comparison['orders_pct_change'] ?? null)) ?></p>
<?php if ($sparkLabels !== []): ?>
            <div class="sa-sparkline-wrap">
                <canvas data-chart="line" data-chart-sparkline data-chart-labels="<?= $this->e(implode('|', $sparkLabels)) ?>" data-chart-series="<?= $this->e('Orders:' . implode(',', $sparkOrders)) ?>" aria-label="Orders trend: <?= $this->e($sparkHint) ?>" role="img"></canvas>
            </div>
<?php endif; ?>
            <div class="kpi-card__meta"><span>Online &amp; POS sales</span></div>
        </article>

        <article class="kpi-card">
            <div class="kpi-card__header">
                <p class="kpi-card__label">Units Sold</p>
            </div>
            <p class="kpi-card__value"><?= $this->e(Format::qty((string) ($totals['units'] ?? '0'))) ?></p>
            <p class="sa-kpi-delta"><?= $this->e($formatDelta($comparison['units_delta'] ?? null, $comparison['units_pct_change'] ?? null, false)) ?></p>
<?php if ($sparkLabels !== []): ?>
            <div class="sa-sparkline-wrap">
                <canvas data-chart="line" data-chart-sparkline data-chart-labels="<?= $this->e(implode('|', $sparkLabels)) ?>" data-chart-series="<?= $this->e('Units:' . implode(',', $sparkUnits)) ?>" aria-label="Units sold trend: <?= $this->e($sparkHint) ?>" role="img"></canvas>
            </div>
<?php endif; ?>
            <div class="kpi-card__meta"><span>Across included organizations</span></div>
        </article>

        <article class="kpi-card">
            <div class="kpi-card__header">
                <p class="kpi-card__label">Cost Completeness</p>
            </div>
            <p class="kpi-card__value"><?= $this->e($totals['cost_complete_pct'] !== null ? (string) $totals['cost_complete_pct'] . '%' : SuperAdminConsolidationService::NO_SALES_LABEL) ?></p>
            <p class="sa-kpi-delta"><?= $this->e($costDeltaLabel) ?></p>
<?php if ($sparkLabels !== []): ?>
            <div class="sa-sparkline-wrap">
                <canvas data-chart="line" data-chart-sparkline data-chart-labels="<?= $this->e(implode('|', $sparkLabels)) ?>" data-chart-series="<?= $this->e('Cost completeness:' . implode(',', $sparkPct)) ?>" aria-label="Cost completeness trend: <?= $this->e($sparkHint) ?>" role="img"></canvas>
            </div>
<?php endif; ?>
            <div class="kpi-card__meta"><span><?= $this->e((string) ($totals['cost_complete_basis'] ?? SuperAdminConsolidationService::COST_COMPLETE_BASIS)) ?></span></div>
        </article>
    </div>

    <div class="sa-chart-grid">
        <article class="card sa-detail-card">
            <div class="card__header">
                <div>
                    <h3 class="card__title">Gross Profit and Net Sales Trend</h3>
                    <p class="sa-muted"><?= $this->e($selectedPreset === SuperAdminPeriod::PRESET_TODAY ? 'Trailing 7 days (Asia/Manila)' : $periodRange . ' (Asia/Manila)') ?></p>
                </div>
            </div>
<?php if ($trendSeries === [] || !($totals['has_sales'] ?? false) && $selectedPreset !== SuperAdminPeriod::PRESET_TODAY): ?>
            <?= $this->partial('partials/empty-state', [
                'title' => SuperAdminConsolidationService::NO_SALES_LABEL,
                'body' => 'Completed orders and POS sales will chart here once recorded.',
            ]) ?>
<?php else: ?>
            <div class="sa-chart-wrap">
                <canvas data-chart="line" data-chart-labels="<?= $this->e(implode('|', $trendLabels)) ?>" data-chart-series="<?= $this->e('Gross Profit (₱):' . implode(',', $trendGp) . ';Net Sales (₱):' . implode(',', $trendSales)) ?>" aria-label="Gross Profit and Net Sales Trend from <?= $this->e($trendLabels[0] ?? '') ?> to <?= $this->e($trendLabels[count($trendLabels) - 1] ?? '') ?>" role="img"></canvas>
            </div>
            <details class="sa-chart-table-toggle">
                <summary>View trend figures table</summary>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th scope="col">Date</th>
                                <th scope="col" class="sa-cell-num">Gross Profit</th>
                                <th scope="col" class="sa-cell-num">Net Sales</th>
                                <th scope="col" class="sa-cell-num">Orders</th>
                                <th scope="col" class="sa-cell-num">Cost completeness</th>
                            </tr>
                        </thead>
                        <tbody>
<?php foreach ($trendSeries as $pt): ?>
                            <tr>
                                <td><?= $this->e((string) ($pt['date_display'] ?? $pt['date'] ?? '')) ?></td>
                                <td class="sa-cell-num"><?= $this->e((string) ($pt['gross_profit_display'] ?? SuperAdminConsolidationService::NO_SALES_LABEL)) ?></td>
                                <td class="sa-cell-num"><?= $this->e(Format::peso((string) ($pt['net_revenue'] ?? '0.00'))) ?></td>
                                <td class="sa-cell-num"><?= $this->e((string) ((int) ($pt['orders'] ?? 0))) ?></td>
                                <td class="sa-cell-num"><?= $this->e((string) ($pt['cost_complete_display'] ?? SuperAdminConsolidationService::NO_SALES_LABEL)) ?></td>
                            </tr>
<?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </details>
<?php endif; ?>
        </article>

        <article class="card sa-detail-card">
            <div class="card__header">
                <div>
                    <h3 class="card__title">Organization Performance</h3>
                    <p class="sa-muted"><?= $this->e($periodLabel) ?> (<?= $this->e($periodRange) ?>)</p>
                </div>
            </div>
<?php if ($includedOrgs === []): ?>
            <?= $this->partial('partials/empty-state', [
                'title' => SuperAdminConsolidationService::NO_SALES_LABEL,
                'body' => 'No active connected organizations to compare.',
            ]) ?>
<?php else: ?>
            <div class="sa-chart-wrap">
                <canvas data-chart="bar" data-chart-labels="<?= $this->e(implode('|', $orgChartLabels)) ?>" data-chart-series="<?= $this->e('Gross Profit (₱):' . implode(',', $orgChartGp) . ';Net Sales (₱):' . implode(',', $orgChartSales)) ?>" aria-label="Organization Performance comparing Gross Profit and Net Sales across <?= $this->e((string) count($includedOrgs)) ?> organizations" role="img"></canvas>
            </div>
            <details class="sa-chart-table-toggle">
                <summary>View organization figures table</summary>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th scope="col">Organization</th>
                                <th scope="col" class="sa-cell-num">Gross Profit</th>
                                <th scope="col" class="sa-cell-num">Net Sales</th>
                                <th scope="col" class="sa-cell-num">Orders</th>
                                <th scope="col" class="sa-cell-num">Cost completeness</th>
                            </tr>
                        </thead>
                        <tbody>
<?php foreach ($includedOrgs as $org): ?>
                            <tr>
                                <td><?= $this->e((string) ($org['name'] ?? $org['slug'] ?? '')) ?></td>
                                <td class="sa-cell-num"><?= $this->e((string) ($org['gross_profit_display'] ?? SuperAdminConsolidationService::NO_SALES_LABEL)) ?></td>
                                <td class="sa-cell-num"><?= $this->e(Format::peso((string) ($org['net_revenue'] ?? '0.00'))) ?></td>
                                <td class="sa-cell-num"><?= $this->e((string) ((int) ($org['orders'] ?? 0))) ?></td>
                                <td class="sa-cell-num"><?= $this->e((string) ($org['cost_complete_display'] ?? SuperAdminConsolidationService::NO_SALES_LABEL)) ?></td>
                            </tr>
<?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </details>
<?php endif; ?>
        </article>
    </div>
<?php endif; ?>
</section>

<?php if (!$allDown): ?>
<section class="sa-section" aria-labelledby="sa-overview-indicators-heading">
    <div class="sa-section__head">
        <div>
            <p class="sa-kicker">Operational snapshot</p>
            <h2 class="sa-section__title" id="sa-overview-indicators-heading">Current cross-organization indicators</h2>
        </div>
        <span class="sa-muted">As of <?= $this->e((string) ($financial['indicators_as_of_manila'] ?? '—')) ?></span>
    </div>
    <p class="sa-snapshot-note">Current snapshot, not filtered by the period.</p>

<?php if ($indicators === [] || (int) ($financial['indicators_included_count'] ?? 0) === 0): ?>
    <?= $this->partial('partials/empty-state', [
        'title' => 'No operational indicators yet',
        'body' => 'Connect an active organization to see live cross-organization operational indicators.',
    ]) ?>
<?php else: ?>
    <div class="kpi-grid sa-kpi-grid">
<?php foreach ($indicators as $ind): ?>
        <article class="kpi-card">
            <div class="kpi-card__header">
                <p class="kpi-card__label"><?= $this->e((string) $ind['label']) ?></p>
            </div>
            <p class="kpi-card__value"><?= $this->e((string) $ind['value_display']) ?></p>
            <div class="kpi-card__meta"><span>Across <?= $this->e((string) ($financial['indicators_included_count'] ?? 0)) ?> organizations</span></div>
        </article>
<?php endforeach; ?>
    </div>
<?php endif; ?>
</section>

<section class="sa-section" aria-labelledby="sa-overview-alerts-heading">
    <div class="sa-section__head">
        <div>
            <p class="sa-kicker">Attention needed</p>
            <h2 class="sa-section__title" id="sa-overview-alerts-heading">Important organization alerts</h2>
        </div>
        <span class="sa-muted"><?= $this->e((string) $alertsTotal) ?> active</span>
    </div>

<?php if ($alertsByOrg === []): ?>
    <?= $this->partial('partials/empty-state', [
        'title' => 'No active alerts',
        'body' => 'Stock levels, batches, deliveries and POS syncs are clear across connected organizations.',
    ]) ?>
<?php else: ?>
    <div class="sa-overview-alert-groups">
<?php foreach ($alertsByOrg as $orgGroup): ?>
        <article class="card sa-detail-card">
            <div class="card__header">
                <div>
                    <h3 class="card__title">
                        <a class="sa-table-link" href="<?= $this->e($basePath . '/superadmin/organizations/' . rawurlencode((string) $orgGroup['slug'])) ?>"><?= $this->e((string) $orgGroup['name']) ?></a>
                    </h3>
                    <p class="sa-muted">As of <?= $this->e((string) $orgGroup['as_of_manila']) ?></p>
                </div>
                <?= $this->partial('partials/badge', ['label' => (string) $orgGroup['total'] . ' alerts', 'tone' => 'warn']) ?>
            </div>
            <ul class="sa-overview-alert-list">
<?php foreach ($orgGroup['alerts'] as $alert): ?>
                <li class="sa-overview-alert-item">
                    <div class="sa-overview-alert-item__main">
                        <?= $this->partial('partials/badge', ['label' => (string) $alert['severity_label'], 'tone' => (string) $alert['severity_tone']]) ?>
                        <span class="sa-overview-alert-item__type"><?= $this->e((string) $alert['type_label']) ?></span>
                        <span class="sa-overview-alert-item__msg"><?= $this->e((string) $alert['message']) ?></span>
                    </div>
                    <span class="sa-muted sa-cell-nowrap"><?= $this->e((string) $alert['raised_at_manila']) ?></span>
                </li>
<?php endforeach; ?>
            </ul>
        </article>
<?php endforeach; ?>
    </div>
<?php endif; ?>
</section>
<?php endif; ?>
<?php endif; ?>

<section class="sa-section" aria-labelledby="sa-overview-counts-heading">
    <p class="sa-kicker" id="sa-overview-counts-heading">Organization registry</p>
    <div class="kpi-grid sa-kpi-grid">
        <article class="kpi-card">
            <div class="kpi-card__header">
                <p class="kpi-card__label">Organizations</p>
                <?= $this->partial('partials/badge', ['label' => 'Total', 'tone' => 'info']) ?>
            </div>
            <p class="kpi-card__value"><?= $this->e((string) $total) ?></p>
            <div class="kpi-card__meta"><span>Registered in core</span></div>
        </article>
        <article class="kpi-card">
            <div class="kpi-card__header">
                <p class="kpi-card__label">Active</p>
                <?= $this->partial('partials/badge', ['label' => 'Active', 'tone' => 'ok']) ?>
            </div>
            <p class="kpi-card__value"><?= $this->e((string) ($counts['active'] ?? 0)) ?></p>
            <div class="kpi-card__meta"><span>Serving shops, POS and Admin</span></div>
        </article>
        <article class="kpi-card">
            <div class="kpi-card__header">
                <p class="kpi-card__label">Suspended</p>
                <?= $this->partial('partials/badge', ['label' => 'Suspended', 'tone' => 'warn']) ?>
            </div>
            <p class="kpi-card__value"><?= $this->e((string) ($counts['suspended'] ?? 0)) ?></p>
            <div class="kpi-card__meta"><span>Temporarily unavailable</span></div>
        </article>
        <article class="kpi-card">
            <div class="kpi-card__header">
                <p class="kpi-card__label">Archived</p>
                <?= $this->partial('partials/badge', ['label' => 'Archived', 'tone' => 'neutral']) ?>
            </div>
            <p class="kpi-card__value"><?= $this->e((string) ($counts['archived'] ?? 0)) ?></p>
            <div class="kpi-card__meta"><span>Retired from service</span></div>
        </article>
    </div>
</section>

<section class="sa-section" aria-labelledby="sa-overview-orgs-heading">
    <div class="sa-section__head">
        <div>
            <p class="sa-kicker">Registry</p>
            <h2 class="sa-section__title" id="sa-overview-orgs-heading">Organizations</h2>
        </div>
        <a class="button button--secondary button--sm sa-action-link" href="<?= $this->e($basePath . '/superadmin/organizations') ?>">View all organizations</a>
    </div>

<?php if ($organizations === []): ?>
    <?= $this->partial('partials/empty-state', [
        'title' => 'No organizations registered yet',
        'body' => 'Register an organization in the core database using php bin/make-org.php to see it here.',
    ]) ?>
<?php else: ?>
    <div class="card data-table-card">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th scope="col">Organization</th>
                        <th scope="col">Slug</th>
                        <th scope="col">Status</th>
                        <th scope="col">Migration</th>
                        <th scope="col">Template</th>
                        <th scope="col"><span class="visually-hidden">Details</span></th>
                    </tr>
                </thead>
                <tbody>
<?php foreach ($organizations as $org): ?>
                    <tr>
                        <td>
                            <a class="sa-table-link" href="<?= $this->e($basePath . '/superadmin/organizations/' . rawurlencode((string) $org['slug'])) ?>"><?= $this->e((string) $org['name']) ?></a>
                            <span class="sa-cell-sub"><?= $this->e((string) $org['short_name']) ?></span>
                        </td>
                        <td><code class="sa-mono"><?= $this->e((string) $org['slug']) ?></code></td>
                        <td><?= $this->partial('partials/badge', ['label' => (string) $org['status_label'], 'tone' => (string) $org['status_tone']]) ?></td>
                        <td><code class="sa-mono"><?= $this->e((string) $org['migration_label']) ?></code></td>
                        <td><?= $org['template_version'] !== null ? '<code class="sa-mono">' . $this->e((string) $org['template_version']) . '</code>' : '<span class="sa-muted">—</span>' ?></td>
                        <td class="sa-cell-action">
                            <a class="button button--ghost button--sm sa-action-link" href="<?= $this->e($basePath . '/superadmin/organizations/' . rawurlencode((string) $org['slug'])) ?>">Details</a>
                        </td>
                    </tr>
<?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>
</section>

<section class="sa-section" aria-labelledby="sa-overview-activity-heading">
    <div class="sa-section__head">
        <div>
            <p class="sa-kicker">Core audit log</p>
            <h2 class="sa-section__title" id="sa-overview-activity-heading">Recent system activity</h2>
        </div>
        <a class="button button--secondary button--sm sa-action-link" href="<?= $this->e($basePath . '/superadmin/audit') ?>">View audit log</a>
    </div>

<?php if ($recentActivity === []): ?>
    <?= $this->partial('partials/empty-state', [
        'title' => 'No system activity recorded yet',
        'body' => 'Group sign-ins, account changes and registry actions will appear here as they happen.',
    ]) ?>
<?php else: ?>
    <div class="card data-table-card">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th scope="col">Time</th>
                        <th scope="col">Acting user</th>
                        <th scope="col">Action</th>
                        <th scope="col">Summary</th>
                    </tr>
                </thead>
                <tbody>
<?php foreach ($recentActivity as $event): ?>
                    <tr>
                        <td class="sa-cell-nowrap"><?= $this->e((string) $event['occurred_at_manila']) ?></td>
                        <td><?= $this->e((string) $event['actor_name']) ?></td>
                        <td><code class="sa-mono"><?= $this->e((string) $event['action']) ?></code></td>
                        <td><?= $this->e((string) $event['summary']) ?></td>
                    </tr>
<?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>
</section>
