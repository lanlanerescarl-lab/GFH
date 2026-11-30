<?php
/**
 * Organization detail (/superadmin/organizations/{slug}) — SA.1b, SA.3a-2, PM.2.
 * Displays general registry information, enabled feature keys, validated branding values,
 * setup badges/activation action for suspended organizations, and read-only org_contract
 * health panels (or a single top notice when not ok).
 * Never displays connection strings, hosts, passwords, tokens, hashes, or ciphertext.
 *
 * @var \Gfh\Core\View\SuperAdminView $this
 * @var string $basePath
 * @var array<string, mixed> $organization
 * @var bool $canEdit
 * @var string $csrf
 * @var string|null $activationError
 */
$canEdit ??= false;
$csrf ??= '';
$activationError ??= null;
$listUrl = $basePath . '/superadmin/organizations';
$slug = (string) ($organization['slug'] ?? '');
$activateUrl = $listUrl . '/' . rawurlencode($slug) . '/activate';
$setupBadge = is_array($organization['setup_badge'] ?? null) ? $organization['setup_badge'] : null;
$readyToActivate = (bool) ($organization['ready_to_activate'] ?? false);
$features = is_array($organization['features'] ?? null) ? $organization['features'] : [];
$branding = is_array($organization['branding'] ?? null) ? $organization['branding'] : [];
$health = is_array($organization['health'] ?? null) ? $organization['health'] : [
    'state' => 'not_connected',
    'is_ok' => false,
    'badge_label' => 'Not connected',
    'badge_tone' => 'neutral',
    'notice_title' => 'Not connected',
    'notice_message' => 'No reader connection is configured for this organization.',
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
    'alerts' => ['total' => 0, 'groups' => []],
    'alerts_as_of_manila' => null,
    'alerts_notice' => null,
];
$healthIsOk = (bool) ($health['is_ok'] ?? false);

$this->layout('layout');
$this->start('title');
echo $this->e((string) $organization['name']);
$this->end();
?>
<p class="sa-breadcrumb">
    <a class="sa-back-link" href="<?= $this->e($listUrl) ?>">← Back to organizations</a>
</p>

<?= $this->partial('partials/page-header', [
    'title' => (string) $organization['name'],
    'subtitle' => 'Organization registry record (' . (string) $organization['slug'] . ').',
]) ?>

<div class="sa-info-banner" role="note">
    <?= $this->partial('partials/badge', ['label' => 'Read-only record', 'tone' => 'neutral']) ?>
    <p class="sa-info-banner__text">Existing organization registry records are read-only from this console. Connection details are never displayed.</p>
</div>

<?php if (is_string($activationError) && $activationError !== ''): ?>
<div class="sa-error-summary" role="alert">
    <p class="sa-error-summary__title">Could not activate organization</p>
    <p class="sa-info-banner__text"><?= $this->e($activationError) ?></p>
</div>
<?php endif; ?>

<?php if ($canEdit && $readyToActivate): ?>
<section class="card sa-detail-card sa-section sa-activate-card" aria-labelledby="sa-org-activate-heading">
    <div class="card__header">
        <div>
            <p class="sa-kicker">Activation</p>
            <h2 class="card__title" id="sa-org-activate-heading">Ready to activate</h2>
        </div>
        <?= $this->partial('partials/badge', ['label' => 'Ready to activate', 'tone' => 'ok']) ?>
    </div>
    <p class="sa-muted">This suspended organization&apos;s reader reports reporting contract v1. Activating it changes its status to active.</p>
    <div class="sa-form-actions">
        <form class="sa-inline-form" method="post" action="<?= $this->e($activateUrl) ?>">
            <input type="hidden" name="_csrf" value="<?= $this->e($csrf) ?>">
            <input type="hidden" name="from" value="detail">
            <button class="button sa-filter-btn" type="submit">Activate organization</button>
        </form>
    </div>
</section>
<?php endif; ?>

<?php if (!$healthIsOk): ?>
<?php
$noticeTone = (string) ($health['badge_tone'] ?? 'neutral');
if (!in_array($noticeTone, ['ok', 'warn', 'danger', 'info', 'neutral'], true)) {
    $noticeTone = 'neutral';
}
?>
<section class="sa-health-notice sa-health-notice--<?= $this->e($noticeTone) ?>" role="status" aria-labelledby="sa-org-health-notice-title">
    <div class="sa-health-notice__head">
        <?= $this->partial('partials/badge', ['label' => (string) ($health['badge_label'] ?? 'Not connected'), 'tone' => $noticeTone]) ?>
        <h2 class="sa-health-notice__title" id="sa-org-health-notice-title"><?= $this->e((string) ($health['notice_title'] ?? 'Not connected')) ?></h2>
    </div>
    <p class="sa-health-notice__text"><?= $this->e((string) ($health['notice_message'] ?? '')) ?></p>
</section>
<?php endif; ?>

<section class="card sa-detail-card sa-section" aria-labelledby="sa-org-general-heading">
    <div class="card__header">
        <div>
            <p class="sa-kicker">Registry metadata</p>
            <h2 class="card__title" id="sa-org-general-heading">General information</h2>
        </div>
        <div class="sa-badge-stack">
            <?= $this->partial('partials/badge', ['label' => (string) $organization['status_label'], 'tone' => (string) $organization['status_tone']]) ?>
<?php if ($setupBadge !== null): ?>
            <?= $this->partial('partials/badge', ['label' => (string) $setupBadge['label'], 'tone' => (string) $setupBadge['tone']]) ?>
<?php endif; ?>
        </div>
    </div>

    <dl class="sa-dl sa-dl--grid">
        <div class="sa-dl__row">
            <dt>Name</dt>
            <dd><?= $this->e((string) $organization['name']) ?></dd>
        </div>
        <div class="sa-dl__row">
            <dt>Short name</dt>
            <dd><?= $this->e((string) $organization['short_name']) ?></dd>
        </div>
        <div class="sa-dl__row">
            <dt>Slug</dt>
            <dd><code class="sa-mono"><?= $this->e((string) $organization['slug']) ?></code></dd>
        </div>
        <div class="sa-dl__row">
            <dt>Status</dt>
            <dd>
                <div class="sa-badge-stack">
                    <?= $this->partial('partials/badge', ['label' => (string) $organization['status_label'], 'tone' => (string) $organization['status_tone']]) ?>
<?php if ($setupBadge !== null): ?>
                    <?= $this->partial('partials/badge', ['label' => (string) $setupBadge['label'], 'tone' => (string) $setupBadge['tone']]) ?>
<?php endif; ?>
                </div>
<?php if (($organization['status'] ?? '') === 'suspended'): ?>
                <p class="sa-table-hint">A suspended organization may still be awaiting setup or may have been suspended on purpose.</p>
<?php endif; ?>
            </dd>
        </div>
        <div class="sa-dl__row">
            <dt>Template version</dt>
            <dd><?= $organization['template_version'] !== null ? '<code class="sa-mono">' . $this->e((string) $organization['template_version']) . '</code>' : '<span class="sa-muted">—</span>' ?></dd>
        </div>
        <div class="sa-dl__row">
            <dt>Migration version</dt>
            <dd><code class="sa-mono"><?= $this->e((string) $organization['migration_label']) ?></code></dd>
        </div>
        <div class="sa-dl__row">
            <dt>Created</dt>
            <dd><?= $this->e((string) $organization['created_at_manila']) ?></dd>
        </div>
        <div class="sa-dl__row">
            <dt>Updated</dt>
            <dd><?= $this->e((string) $organization['updated_at_manila']) ?></dd>
        </div>
    </dl>

    <div class="sa-detail-subsection">
        <h3 class="sa-kicker">Enabled features</h3>
<?php if ($features === []): ?>
        <p class="sa-muted">No features enabled.</p>
<?php else: ?>
        <div class="sa-tags">
<?php foreach ($features as $feature): ?>
            <span class="tag"><?= $this->e((string) $feature) ?></span>
<?php endforeach; ?>
        </div>
<?php endif; ?>
    </div>

    <div class="sa-detail-subsection">
        <h3 class="sa-kicker">Branding values</h3>
<?php if ($branding === []): ?>
        <p class="sa-muted">Default GFH branding (no validated overrides).</p>
<?php else: ?>
        <ul class="sa-branding-list">
<?php foreach ($branding as $entry): ?>
            <li class="sa-branding-item">
                <span class="sa-branding-item__label"><?= $this->e((string) $entry['label']) ?></span>
                <span class="sa-branding-item__value">
<?php if ($entry['kind'] === 'color'): ?>
                    <span class="sa-swatch" style="background-color: <?= $this->e((string) $entry['value']) ?>;" aria-hidden="true"></span>
<?php endif; ?>
                    <code class="sa-mono"><?= $this->e((string) $entry['value']) ?></code>
                </span>
            </li>
<?php endforeach; ?>
        </ul>
<?php endif; ?>
    </div>
</section>

<?php if ($healthIsOk): ?>
<?php
$contract = is_array($health['contract'] ?? null) ? $health['contract'] : [];
$kpis = is_array($health['kpis'] ?? null) ? $health['kpis'] : [];
$kpisNotice = is_string($health['kpis_notice'] ?? null) ? $health['kpis_notice'] : null;
$orderStages = is_array($health['order_stages'] ?? null) ? $health['order_stages'] : [];
$orderStagesNotice = is_string($health['order_stages_notice'] ?? null) ? $health['order_stages_notice'] : null;
$measures = is_array($health['measures'] ?? null) ? $health['measures'] : [];
$measuresNotice = is_string($health['measures_notice'] ?? null) ? $health['measures_notice'] : null;
$alertsData = is_array($health['alerts'] ?? null) ? $health['alerts'] : ['total' => 0, 'groups' => []];
$alertGroups = is_array($alertsData['groups'] ?? null) ? $alertsData['groups'] : [];
$alertsTotal = (int) ($alertsData['total'] ?? 0);
$alertsNotice = is_string($health['alerts_notice'] ?? null) ? $health['alerts_notice'] : null;
?>

<section class="card sa-detail-card sa-section" aria-labelledby="sa-org-contract-heading">
    <div class="card__header">
        <div>
            <p class="sa-kicker">Reporting contract</p>
            <h2 class="card__title" id="sa-org-contract-heading">Contract health</h2>
        </div>
        <?= $this->partial('partials/badge', ['label' => 'Connected', 'tone' => 'ok']) ?>
    </div>

    <dl class="sa-dl sa-dl--grid">
        <div class="sa-dl__row">
            <dt>Contract version</dt>
            <dd><code class="sa-mono"><?= $this->e((string) ($contract['contract_version_label'] ?? 'v1')) ?></code></dd>
        </div>
        <div class="sa-dl__row">
            <dt>Organization migration version</dt>
            <dd><code class="sa-mono"><?= $this->e((string) ($contract['org_migration_label'] ?? 'v0')) ?></code></dd>
        </div>
        <div class="sa-dl__row">
            <dt>Refreshed</dt>
            <dd><?= $this->e((string) ($contract['as_of_manila'] ?? '—')) ?></dd>
        </div>
    </dl>
</section>

<section class="card sa-detail-card sa-section" aria-labelledby="sa-org-kpis-heading">
    <div class="card__header">
        <div>
            <p class="sa-kicker">Operational snapshot</p>
            <h2 class="card__title" id="sa-org-kpis-heading">KPIs</h2>
        </div>
        <span class="sa-muted">As of <?= $this->e((string) ($health['kpis_as_of_manila'] ?? '—')) ?></span>
    </div>
    <p class="sa-snapshot-note">Current snapshot, not filtered by the period.</p>

<?php if ($kpisNotice !== null): ?>
    <p class="sa-muted"><?= $this->e($kpisNotice) ?></p>
<?php elseif ($kpis === []): ?>
    <?= $this->partial('partials/empty-state', [
        'title' => 'No operational KPIs yet',
        'body' => 'No operational KPI rows are currently reported by this organization.',
    ]) ?>
<?php else: ?>
    <div class="kpi-grid sa-kpi-grid">
<?php foreach ($kpis as $kpi): ?>
        <article class="kpi-card">
            <div class="kpi-card__header">
                <p class="kpi-card__label"><?= $this->e((string) $kpi['label']) ?></p>
            </div>
            <p class="kpi-card__value"><?= $this->e((string) $kpi['value_display']) ?></p>
            <div class="kpi-card__meta"><span>As of <?= $this->e((string) $kpi['as_of_manila']) ?></span></div>
        </article>
<?php endforeach; ?>
    </div>
<?php endif; ?>
</section>

<section class="card sa-detail-card sa-section" aria-labelledby="sa-org-stages-heading">
    <div class="card__header">
        <div>
            <p class="sa-kicker">Fulfilment pipeline</p>
            <h2 class="card__title" id="sa-org-stages-heading">Order progress</h2>
        </div>
        <span class="sa-muted">As of <?= $this->e((string) ($health['order_stages_as_of_manila'] ?? '—')) ?></span>
    </div>

<?php if ($orderStagesNotice !== null): ?>
    <p class="sa-muted"><?= $this->e($orderStagesNotice) ?></p>
<?php elseif ($orderStages === []): ?>
    <?= $this->partial('partials/empty-state', [
        'title' => 'No order-stage rows yet',
        'body' => 'This organization has no configured order progress stages in its reporting contract.',
    ]) ?>
<?php else: ?>
    <div class="table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th scope="col">Stage</th>
                    <th scope="col">Mapped group</th>
                    <th scope="col" class="sa-cell-num">Orders</th>
                </tr>
            </thead>
            <tbody>
<?php foreach ($orderStages as $stage): ?>
                <tr>
                    <td>
                        <span class="sa-stage-name"><?= $this->e((string) $stage['stage_label']) ?></span>
                        <span class="sa-cell-sub"><code class="sa-mono"><?= $this->e((string) $stage['stage_key']) ?></code></span>
                    </td>
                    <td><?= $this->partial('partials/badge', ['label' => (string) $stage['mapped_group_label'], 'tone' => (string) $stage['mapped_group_tone']]) ?></td>
                    <td class="sa-cell-num sa-cell-nowrap"><?= $this->e((string) $stage['order_count_display']) ?></td>
                </tr>
<?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
</section>

<section class="card sa-detail-card sa-section" aria-labelledby="sa-org-measures-heading">
    <div class="card__header">
        <div>
            <p class="sa-kicker">Enabled extensions</p>
            <h2 class="card__title" id="sa-org-measures-heading">Extension measures</h2>
        </div>
        <span class="sa-muted">As of <?= $this->e((string) ($health['measures_as_of_manila'] ?? '—')) ?></span>
    </div>

<?php if ($measuresNotice !== null): ?>
    <p class="sa-muted"><?= $this->e($measuresNotice) ?></p>
<?php elseif ($measures === []): ?>
    <?= $this->partial('partials/empty-state', [
        'title' => 'No extension measures',
        'body' => 'No enabled extensions are publishing custom measures for this organization.',
    ]) ?>
<?php else: ?>
    <div class="table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th scope="col">Measure</th>
                    <th scope="col" class="sa-cell-num">Value</th>
                    <th scope="col">Unit</th>
                    <th scope="col">As of</th>
                </tr>
            </thead>
            <tbody>
<?php foreach ($measures as $measure): ?>
                <tr>
                    <td>
                        <span class="sa-measure-label"><?= $this->e((string) $measure['label']) ?></span>
                        <span class="sa-cell-sub"><code class="sa-mono"><?= $this->e((string) $measure['measure_key']) ?></code></span>
                    </td>
                    <td class="sa-cell-num sa-cell-nowrap"><?= $this->e((string) $measure['value_display']) ?></td>
                    <td><?= $measure['unit'] !== null ? $this->e((string) $measure['unit']) : '<span class="sa-muted">—</span>' ?></td>
                    <td class="sa-cell-nowrap"><?= $this->e((string) $measure['as_of_manila']) ?></td>
                </tr>
<?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
</section>

<section class="card sa-detail-card sa-section" aria-labelledby="sa-org-alerts-heading">
    <div class="card__header">
        <div>
            <p class="sa-kicker">Operational attention</p>
            <h2 class="card__title" id="sa-org-alerts-heading">Active alerts</h2>
        </div>
        <?= $this->partial('partials/badge', [
            'label' => $alertsTotal === 1 ? '1 active' : $alertsTotal . ' active',
            'tone' => $alertsTotal > 0 ? 'warn' : 'ok',
        ]) ?>
    </div>

<?php if ($alertsNotice !== null): ?>
    <p class="sa-muted"><?= $this->e($alertsNotice) ?></p>
<?php elseif ($alertGroups === []): ?>
    <?= $this->partial('partials/empty-state', [
        'title' => 'No active alerts',
        'body' => 'There are no active operational alerts for this organization.',
    ]) ?>
<?php else: ?>
    <div class="sa-alert-groups">
<?php foreach ($alertGroups as $group): ?>
        <div class="sa-alert-group">
            <div class="sa-alert-group__head">
                <?= $this->partial('partials/badge', ['label' => (string) $group['label'], 'tone' => (string) $group['tone']]) ?>
                <span class="sa-muted"><?= $this->e((int) $group['count'] === 1 ? '1 alert' : (int) $group['count'] . ' alerts') ?></span>
            </div>
            <ul class="sa-alert-list">
<?php foreach ($group['items'] as $alert): ?>
                <li class="sa-alert-item sa-alert-item--<?= $this->e((string) $group['tone']) ?>">
                    <div class="sa-alert-item__top">
                        <span class="sa-alert-item__type"><?= $this->e((string) $alert['type_label']) ?></span>
                        <span class="sa-alert-item__time sa-cell-nowrap"><?= $this->e((string) $alert['raised_at_manila']) ?></span>
                    </div>
                    <p class="sa-alert-item__message"><?= $this->e((string) $alert['message']) ?></p>
                    <p class="sa-alert-item__meta">
                        <span><?= $this->e((string) $alert['entity']) ?></span>
                        <code class="sa-mono"><?= $this->e((string) $alert['entity_id']) ?></code>
                    </p>
                </li>
<?php endforeach; ?>
            </ul>
        </div>
<?php endforeach; ?>
    </div>
<?php endif; ?>
</section>
<?php endif; ?>
