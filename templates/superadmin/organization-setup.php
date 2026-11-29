<?php
/**
 * Organization registration result and read-only setup status (/superadmin/organizations/{slug}/setup) — PM.1.
 *
 * Shows what was saved in the core registry, the live read-only status of both connections and
 * migrations (migrations_pending or ready), exact migration and grant commands when pending,
 * and a read-only "Check again" link. Never displays connection strings, hosts, passwords, or ciphertext.
 *
 * @var \Gfh\Core\View\SuperAdminView $this
 * @var string $basePath
 * @var array<string, mixed> $setup
 */
$listUrl = $basePath . '/superadmin/organizations';
$org = is_array($setup['organization'] ?? null) ? $setup['organization'] : [];
$slug = (string) ($org['slug'] ?? '');
$setupUrl = $listUrl . '/' . rawurlencode($slug) . '/setup';
$detailUrl = $listUrl . '/' . rawurlencode($slug);

$appCheck = is_array($setup['app_check'] ?? null) ? $setup['app_check'] : ['status' => 'failed', 'label' => 'Failed', 'tone' => 'danger', 'message' => ''];
$readerCheck = is_array($setup['reader_check'] ?? null) ? $setup['reader_check'] : ['status' => 'failed', 'label' => 'Failed', 'tone' => 'danger', 'message' => ''];
$migrationState = (string) ($setup['migration_state'] ?? 'migrations_pending');
$migratorEnvVar = (string) ($setup['migrator_env_var'] ?? 'MIGRATOR_URL_' . strtoupper(str_replace('-', '_', $slug)));
$migrateCommand = (string) ($setup['migrate_command'] ?? 'php bin/migrate.php --org=' . $slug);
$grantScript = (string) ($setup['grant_script'] ?? 'database/roles/04_grant_org.sql');

$features = is_array($org['features'] ?? null) ? $org['features'] : [];
$branding = is_array($org['branding'] ?? null) ? $org['branding'] : [];

$migrationBadge = match ($migrationState) {
    'ready' => ['label' => 'Ready', 'tone' => 'ok'],
    'migrations_pending' => ['label' => 'Migrations pending', 'tone' => 'warn'],
    default => ['label' => 'Check failed', 'tone' => 'danger'],
};

$this->layout('layout');
$this->start('title');
echo $this->e('Setup: ' . (string) ($org['name'] ?? $slug));
$this->end();
?>
<p class="sa-breadcrumb">
    <a class="sa-back-link" href="<?= $this->e($listUrl) ?>">← Back to organizations</a>
</p>

<?= $this->partial('partials/page-header', [
    'title' => (string) ($org['name'] ?? $slug),
    'subtitle' => 'Registration summary and read-only database setup check for ' . $slug . '.',
    'actionsHtml' => '<a class="button sa-filter-btn" href="' . $this->e($setupUrl) . '">Check again</a>'
        . ' <a class="button button--secondary sa-filter-btn" href="' . $this->e($detailUrl) . '">View organization</a>',
]) ?>

<div class="sa-info-banner" role="note">
    <?= $this->partial('partials/badge', ['label' => (string) ($org['status_label'] ?? 'Suspended'), 'tone' => (string) ($org['status_tone'] ?? 'warn')]) ?>
    <p class="sa-info-banner__text">This organization stays suspended until its database migrations and grants are complete and it is activated in a later step (PM.2). Connection URLs are stored encrypted and are never displayed.</p>
</div>

<section class="card sa-detail-card sa-section" aria-labelledby="sa-setup-saved-heading">
    <div class="card__header">
        <div>
            <p class="sa-kicker">Saved in core registry</p>
            <h2 class="card__title" id="sa-setup-saved-heading">Registered details</h2>
        </div>
        <?= $this->partial('partials/badge', ['label' => (string) ($org['status_label'] ?? 'Suspended'), 'tone' => (string) ($org['status_tone'] ?? 'warn')]) ?>
    </div>

    <dl class="sa-dl sa-dl--grid">
        <div class="sa-dl__row">
            <dt>Name</dt>
            <dd><?= $this->e((string) ($org['name'] ?? '')) ?></dd>
        </div>
        <div class="sa-dl__row">
            <dt>Short name</dt>
            <dd><?= $this->e((string) ($org['short_name'] ?? '')) ?></dd>
        </div>
        <div class="sa-dl__row">
            <dt>Slug</dt>
            <dd><code class="sa-mono"><?= $this->e($slug) ?></code></dd>
        </div>
        <div class="sa-dl__row">
            <dt>Status</dt>
            <dd><?= $this->partial('partials/badge', ['label' => (string) ($org['status_label'] ?? 'Suspended'), 'tone' => (string) ($org['status_tone'] ?? 'warn')]) ?></dd>
        </div>
        <div class="sa-dl__row">
            <dt>Registered</dt>
            <dd><?= $this->e((string) ($org['created_at_manila'] ?? '—')) ?></dd>
        </div>
    </dl>

    <div class="sa-detail-subsection">
        <h3 class="sa-kicker">Enabled features</h3>
<?php if ($features === []): ?>
        <p class="sa-muted">No optional features enabled.</p>
<?php else: ?>
        <div class="sa-tags">
<?php foreach ($features as $feature): ?>
            <span class="tag"><?= $this->e((string) $feature) ?></span>
<?php endforeach; ?>
        </div>
<?php endif; ?>
    </div>

    <div class="sa-detail-subsection">
        <h3 class="sa-kicker">Validated branding</h3>
<?php if ($branding === []): ?>
        <p class="sa-muted">Default GFH branding (no overrides saved).</p>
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

<section class="card sa-detail-card sa-section" aria-labelledby="sa-setup-checks-heading">
    <div class="card__header">
        <div>
            <p class="sa-kicker">Read-only verification</p>
            <h2 class="card__title" id="sa-setup-checks-heading">Connection and migration state</h2>
        </div>
        <?= $this->partial('partials/badge', $migrationBadge) ?>
    </div>

    <div class="sa-setup-grid">
        <article class="sa-setup-check">
            <div class="sa-setup-check__head">
                <h3 class="sa-setup-check__title">Application login (<code class="sa-mono">gfh_app</code>)</h3>
                <?= $this->partial('partials/badge', ['label' => (string) $appCheck['label'], 'tone' => (string) $appCheck['tone']]) ?>
            </div>
            <p class="sa-setup-check__message"><?= $this->e((string) $appCheck['message']) ?></p>
        </article>

        <article class="sa-setup-check">
            <div class="sa-setup-check__head">
                <h3 class="sa-setup-check__title">Reader login (<code class="sa-mono">gfh_reader</code>)</h3>
                <?= $this->partial('partials/badge', ['label' => (string) $readerCheck['label'], 'tone' => (string) $readerCheck['tone']]) ?>
            </div>
            <p class="sa-setup-check__message"><?= $this->e((string) $readerCheck['message']) ?></p>
        </article>
    </div>

    <div class="sa-form-actions">
        <a class="button sa-filter-btn" href="<?= $this->e($setupUrl) ?>">Check again</a>
    </div>
</section>

<?php if ($migrationState === 'migrations_pending'): ?>
<section class="card sa-detail-card sa-section" aria-labelledby="sa-setup-steps-heading">
    <div class="card__header">
        <div>
            <p class="sa-kicker">Next steps</p>
            <h2 class="card__title" id="sa-setup-steps-heading">Run organization migrations and grants</h2>
        </div>
        <?= $this->partial('partials/badge', ['label' => 'Migrations pending', 'tone' => 'warn']) ?>
    </div>

    <p class="sa-muted">The Super Admin console never writes to an organization database. Run the migrations from a shell with the migrator login, apply <code class="sa-mono"><?= $this->e($grantScript) ?></code> as a database superuser, and then click <strong>Check again</strong>.</p>

    <div class="sa-detail-subsection">
        <h3 class="sa-section__subhead">On a local machine (PowerShell)</h3>
        <ol class="sa-step-list">
            <li>Set <code class="sa-mono"><?= $this->e($migratorEnvVar) ?></code> in your shell (or in <code class="sa-mono">.env</code>) to the organization database's <code class="sa-mono">gfh_migrator</code> URL.</li>
            <li>Run the organization migrations with <code class="sa-mono"><?= $this->e($migrateCommand) ?></code>.</li>
            <li>Apply <code class="sa-mono"><?= $this->e($grantScript) ?></code> as a database superuser, then clear the temporary environment variable.</li>
        </ol>
        <pre class="sa-code-block"><?= $this->e(
            '$env:' . $migratorEnvVar . ' = "<gfh_migrator connection URL>"' . "\n"
            . $migrateCommand . "\n"
            . 'psql -h 127.0.0.1 -U postgres -d <database> -f ' . $grantScript . "\n"
            . 'Remove-Item Env:' . $migratorEnvVar
        ) ?></pre>
    </div>

    <div class="sa-detail-subsection">
        <h3 class="sa-section__subhead">On the server (shell)</h3>
        <ol class="sa-step-list">
            <li>Export <code class="sa-mono"><?= $this->e($migratorEnvVar) ?></code> for this session only using the organization database's <code class="sa-mono">gfh_migrator</code> URL (with <code class="sa-mono">sslmode=require</code> on managed hosting).</li>
            <li>Run <code class="sa-mono"><?= $this->e($migrateCommand) ?></code>.</li>
            <li>Run <code class="sa-mono"><?= $this->e($grantScript) ?></code> against the organization database as a database superuser, then unset <code class="sa-mono"><?= $this->e($migratorEnvVar) ?></code>.</li>
        </ol>
        <pre class="sa-code-block"><?= $this->e(
            'export ' . $migratorEnvVar . '="<gfh_migrator connection URL>"' . "\n"
            . $migrateCommand . "\n"
            . 'psql -h <host> -U postgres -d <database> -f ' . $grantScript . "\n"
            . 'unset ' . $migratorEnvVar
        ) ?></pre>
    </div>

    <div class="sa-form-actions">
        <a class="button sa-filter-btn" href="<?= $this->e($setupUrl) ?>">Check again</a>
    </div>
</section>
<?php elseif ($migrationState === 'ready'): ?>
<section class="card sa-detail-card sa-section" aria-labelledby="sa-setup-ready-heading">
    <div class="card__header">
        <div>
            <p class="sa-kicker">Database ready</p>
            <h2 class="card__title" id="sa-setup-ready-heading">Ready for activation</h2>
        </div>
        <?= $this->partial('partials/badge', ['label' => 'Ready', 'tone' => 'ok']) ?>
    </div>
    <p class="sa-muted">Both connections work and the reporting contract (version 1) is answering. The organization remains <strong>suspended</strong> until it is activated in PM.2.</p>
</section>
<?php endif; ?>
