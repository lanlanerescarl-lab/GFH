<?php
/**
 * Register a new organization (/superadmin/organizations/new, posts to /superadmin/organizations) — PM.1.
 *
 * Security rules:
 * - Both connection URL fields are type="password" with autocomplete="off" and are NEVER echoed back.
 * - Every output is escaped via $this->e().
 * - CSRF token is required on POST.
 *
 * @var \Gfh\Core\View\SuperAdminView $this
 * @var string $basePath
 * @var string $csrf
 * @var array{
 *     name: string,
 *     short_name: string,
 *     slug: string,
 *     features: list<string>,
 *     branding: array<string, string>,
 * } $input
 * @var array<string, string> $errors
 * @var list<array{key: string, extension_key: string, name: string, description: string}> $availableFeatures
 * @var bool $reenterConnections
 */
$listUrl = $basePath . '/superadmin/organizations';
$input ??= [
    'name' => '',
    'short_name' => '',
    'slug' => '',
    'features' => [],
    'branding' => [],
];
$errors ??= [];
$availableFeatures ??= [];
$reenterConnections ??= false;

$selectedFeatures = is_array($input['features'] ?? null) ? $input['features'] : [];
$brandingInput = is_array($input['branding'] ?? null) ? $input['branding'] : [];

$brandingFields = [
    'primary' => ['label' => 'Primary color', 'placeholder' => '#2171b5', 'hint' => 'Hex color (#RRGGBB). Must meet 4.5:1 contrast with white text.'],
    'primary_strong' => ['label' => 'Strong primary color', 'placeholder' => '#08519c', 'hint' => 'Hex color (#RRGGBB). Must meet 4.5:1 contrast with white text.'],
    'background' => ['label' => 'Page background', 'placeholder' => '#eff3ff', 'hint' => 'Hex color (#RRGGBB). Checked as a 4.5:1 contrast pair with body text.'],
    'ink' => ['label' => 'Body text color', 'placeholder' => '#1a2a3a', 'hint' => 'Hex color (#RRGGBB). Checked as a 4.5:1 contrast pair with page background.'],
    'font_body' => ['label' => 'Body font', 'placeholder' => 'Inter', 'hint' => 'Self-hosted font name (1 to 40 letters, digits, spaces, or hyphens).'],
    'font_heading' => ['label' => 'Heading font', 'placeholder' => 'Source Serif 4', 'hint' => 'Self-hosted font name (1 to 40 letters, digits, spaces, or hyphens).'],
    'radius_card' => ['label' => 'Card corner radius', 'placeholder' => '10px', 'hint' => 'Whole number from 0px to 24px.'],
    'radius_control' => ['label' => 'Control corner radius', 'placeholder' => '8px', 'hint' => 'Whole number from 0px to 24px.'],
];

$fieldIds = [
    'name' => 'sa-org-name',
    'short_name' => 'sa-org-short-name',
    'slug' => 'sa-org-slug',
    'features' => 'sa-org-features',
    'branding' => 'sa-org-branding',
    'branding.primary' => 'sa-org-branding-primary',
    'branding.primary_strong' => 'sa-org-branding-primary_strong',
    'branding.background' => 'sa-org-branding-background',
    'branding.ink' => 'sa-org-branding-ink',
    'branding.font_body' => 'sa-org-branding-font_body',
    'branding.font_heading' => 'sa-org-branding-font_heading',
    'branding.radius_card' => 'sa-org-branding-radius_card',
    'branding.radius_control' => 'sa-org-branding-radius_control',
    'app_url' => 'sa-org-app-url',
    'reader_url' => 'sa-org-reader-url',
];

$this->layout('layout');
$this->start('title');
echo $this->e('Register organization');
$this->end();
?>
<p class="sa-breadcrumb">
    <a class="sa-back-link" href="<?= $this->e($listUrl) ?>">← Back to organizations</a>
</p>

<?= $this->partial('partials/page-header', [
    'title' => 'Register organization',
    'subtitle' => 'Create a suspended registry record for a prepared organization database. Nothing is written to the organization database.',
]) ?>

<?php if ($errors !== []): ?>
<section class="sa-error-summary" role="alert" aria-labelledby="sa-org-error-summary-title">
    <h2 class="sa-error-summary__title" id="sa-org-error-summary-title">Please fix the following before registering</h2>
    <ul class="sa-error-summary__list">
<?php foreach ($errors as $field => $message): ?>
        <li>
<?php if (isset($fieldIds[$field])): ?>
            <a href="#<?= $this->e($fieldIds[$field]) ?>"><?= $this->e($message) ?></a>
<?php else: ?>
            <?= $this->e($message) ?>
<?php endif; ?>
        </li>
<?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>

<section class="card sa-form-card" aria-labelledby="sa-org-form-heading">
    <div class="card__header">
        <div>
            <p class="sa-kicker">Core registry</p>
            <h2 class="card__title" id="sa-org-form-heading">Organization registration</h2>
            <p class="card__subtitle">The database and its roles (gfh_app, gfh_reader, gfh_migrator) must be prepared first. New organizations start suspended until migrated and activated.</p>
        </div>
    </div>

    <form class="sa-stack-form" method="post" action="<?= $this->e($listUrl) ?>" novalidate>
        <input type="hidden" name="_csrf" value="<?= $this->e($csrf) ?>">

        <fieldset class="sa-form-fieldset">
            <legend class="sa-form-fieldset__legend">Identity</legend>
            <p class="sa-form-fieldset__hint">How the organization appears in the console and in its URL path.</p>

            <div class="sa-form-grid">
                <div class="field">
                    <label class="field__label" for="sa-org-name">Organization name <span class="field__required" aria-hidden="true">*</span></label>
                    <input
                        type="text"
                        id="sa-org-name"
                        name="name"
                        value="<?= $this->e($input['name'] ?? '') ?>"
                        required
                        minlength="2"
                        maxlength="120"
                        autocomplete="off"
                        <?= isset($errors['name']) ? 'aria-invalid="true" aria-describedby="sa-org-name-error"' : '' ?>
                    >
<?php if (isset($errors['name'])): ?>
                    <p class="field-error" id="sa-org-name-error" role="alert"><?= $this->e($errors['name']) ?></p>
<?php endif; ?>
                </div>

                <div class="field">
                    <label class="field__label" for="sa-org-short-name">Short name <span class="field__required" aria-hidden="true">*</span></label>
                    <input
                        type="text"
                        id="sa-org-short-name"
                        name="short_name"
                        value="<?= $this->e($input['short_name'] ?? '') ?>"
                        required
                        minlength="1"
                        maxlength="30"
                        autocomplete="off"
                        <?= isset($errors['short_name']) ? 'aria-invalid="true" aria-describedby="sa-org-short-name-error"' : '' ?>
                    >
<?php if (isset($errors['short_name'])): ?>
                    <p class="field-error" id="sa-org-short-name-error" role="alert"><?= $this->e($errors['short_name']) ?></p>
<?php endif; ?>
                </div>

                <div class="field sa-form-grid__full">
                    <label class="field__label" for="sa-org-slug">Slug <span class="field__required" aria-hidden="true">*</span></label>
                    <input
                        type="text"
                        id="sa-org-slug"
                        name="slug"
                        value="<?= $this->e($input['slug'] ?? '') ?>"
                        required
                        minlength="3"
                        maxlength="32"
                        autocomplete="off"
                        aria-describedby="<?= isset($errors['slug']) ? 'sa-org-slug-error sa-org-slug-help' : 'sa-org-slug-help' ?>"
                        <?= isset($errors['slug']) ? 'aria-invalid="true"' : '' ?>
                    >
                    <p class="field__hint" id="sa-org-slug-help">3 to 32 characters: lower-case letters, digits and hyphens, starting with a letter and not ending with a hyphen.</p>
<?php if (isset($errors['slug'])): ?>
                    <p class="field-error" id="sa-org-slug-error" role="alert"><?= $this->e($errors['slug']) ?></p>
<?php endif; ?>
                </div>
            </div>
        </fieldset>

        <fieldset class="sa-form-fieldset" id="sa-org-features">
            <legend class="sa-form-fieldset__legend">Features</legend>
            <p class="sa-form-fieldset__hint">Optional shared extensions installed in this repository.</p>

<?php if ($availableFeatures === []): ?>
            <p class="sa-muted">No optional extensions are currently installed in this repository.</p>
<?php else: ?>
            <div class="sa-feature-list">
<?php foreach ($availableFeatures as $feature): ?>
<?php $checked = in_array($feature['key'], $selectedFeatures, true); ?>
                <label class="sa-feature-option" for="sa-feature-<?= $this->e($feature['key']) ?>">
                    <input
                        type="checkbox"
                        id="sa-feature-<?= $this->e($feature['key']) ?>"
                        name="features[]"
                        value="<?= $this->e($feature['key']) ?>"
                        <?= $checked ? 'checked' : '' ?>
                    >
                    <span>
                        <span class="sa-feature-option__title"><?= $this->e($feature['name']) ?> (<code class="sa-mono"><?= $this->e($feature['key']) ?></code>)</span>
<?php if ($feature['description'] !== ''): ?>
                        <span class="sa-feature-option__desc"><?= $this->e($feature['description']) ?></span>
<?php endif; ?>
                    </span>
                </label>
<?php endforeach; ?>
            </div>
<?php endif; ?>
<?php if (isset($errors['features'])): ?>
            <p class="field-error sa-inline-error" id="sa-org-features-error" role="alert"><?= $this->e($errors['features']) ?></p>
<?php endif; ?>
        </fieldset>

        <fieldset class="sa-form-fieldset" id="sa-org-branding">
            <legend class="sa-form-fieldset__legend">Branding (optional)</legend>
            <p class="sa-form-fieldset__hint">Leave any field blank to use the default GFH theme. Colors are checked against the 4.5:1 WCAG contrast requirement.</p>
<?php if (isset($errors['branding'])): ?>
            <p class="field-error sa-inline-error" role="alert"><?= $this->e($errors['branding']) ?></p>
<?php endif; ?>

            <div class="sa-form-grid">
<?php foreach ($brandingFields as $key => $meta): ?>
<?php $errorKey = 'branding.' . $key; $fieldId = 'sa-org-branding-' . $key; ?>
                <div class="field">
                    <label class="field__label" for="<?= $this->e($fieldId) ?>"><?= $this->e($meta['label']) ?></label>
                    <input
                        type="text"
                        id="<?= $this->e($fieldId) ?>"
                        name="branding[<?= $this->e($key) ?>]"
                        value="<?= $this->e($brandingInput[$key] ?? '') ?>"
                        placeholder="<?= $this->e($meta['placeholder']) ?>"
                        autocomplete="off"
                        aria-describedby="<?= isset($errors[$errorKey]) ? $this->e($fieldId . '-error ' . $fieldId . '-help') : $this->e($fieldId . '-help') ?>"
                        <?= isset($errors[$errorKey]) ? 'aria-invalid="true"' : '' ?>
                    >
                    <p class="field__hint" id="<?= $this->e($fieldId) ?>-help"><?= $this->e($meta['hint']) ?></p>
<?php if (isset($errors[$errorKey])): ?>
                    <p class="field-error" id="<?= $this->e($fieldId) ?>-error" role="alert"><?= $this->e($errors[$errorKey]) ?></p>
<?php endif; ?>
                </div>
<?php endforeach; ?>
            </div>
        </fieldset>

        <fieldset class="sa-form-fieldset">
            <legend class="sa-form-fieldset__legend">Connections</legend>
            <p class="sa-form-fieldset__hint">Both URLs must use PostgreSQL port 5432 and are stored encrypted with APP_KEY. They are tested read-only before saving and never echoed back.</p>

<?php if ($reenterConnections): ?>
            <p class="sa-info-banner__text" role="status">For security, connection URLs are never repeated after a failed submission. Please enter both URLs again.</p>
<?php endif; ?>

            <div class="sa-form-grid">
                <div class="field sa-form-grid__full">
                    <label class="field__label" for="sa-org-app-url">Application database URL (<code class="sa-mono">gfh_app</code>) <span class="field__required" aria-hidden="true">*</span></label>
                    <input
                        type="password"
                        id="sa-org-app-url"
                        name="app_url"
                        value=""
                        required
                        autocomplete="off"
                        aria-describedby="<?= isset($errors['app_url']) ? 'sa-org-app-url-error sa-org-app-url-help' : 'sa-org-app-url-help' ?>"
                        <?= isset($errors['app_url']) ? 'aria-invalid="true"' : '' ?>
                    >
                    <p class="field__hint" id="sa-org-app-url-help">Username must be gfh_app or gfh_app.&lt;suffix&gt;, port 5432. Tested read-only with SELECT current_user.</p>
<?php if (isset($errors['app_url'])): ?>
                    <p class="field-error" id="sa-org-app-url-error" role="alert"><?= $this->e($errors['app_url']) ?></p>
<?php endif; ?>
                </div>

                <div class="field sa-form-grid__full">
                    <label class="field__label" for="sa-org-reader-url">Reader database URL (<code class="sa-mono">gfh_reader</code>) <span class="field__required" aria-hidden="true">*</span></label>
                    <input
                        type="password"
                        id="sa-org-reader-url"
                        name="reader_url"
                        value=""
                        required
                        autocomplete="off"
                        aria-describedby="<?= isset($errors['reader_url']) ? 'sa-org-reader-url-error sa-org-reader-url-help' : 'sa-org-reader-url-help' ?>"
                        <?= isset($errors['reader_url']) ? 'aria-invalid="true"' : '' ?>
                    >
                    <p class="field__hint" id="sa-org-reader-url-help">Username must be gfh_reader or gfh_reader.&lt;suffix&gt;, port 5432. Tested read-only against org_contract.contract_info.</p>
<?php if (isset($errors['reader_url'])): ?>
                    <p class="field-error" id="sa-org-reader-url-error" role="alert"><?= $this->e($errors['reader_url']) ?></p>
<?php endif; ?>
                </div>
            </div>
        </fieldset>

        <div class="sa-form-actions">
            <button class="button sa-filter-btn" type="submit">Check connections and register</button>
            <a class="button button--ghost sa-filter-btn" href="<?= $this->e($listUrl) ?>">Cancel</a>
        </div>
    </form>
</section>
