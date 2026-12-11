<?php
/**
 * Super Admin OLAP Analysis (/superadmin/analysis).
 *
 * @var \Gfh\Core\View\SuperAdminView $this
 * @var string $apiBase
 * @var string $assetsBase
 * @var string|null $csrf
 */
$this->layout('layout');
$this->start('title');
echo $this->e('Analysis');
$this->end();
$this->start('head');
?>
<link rel="stylesheet" href="<?= $this->e($assetsBase . '/css/olap.css') ?>">
<script src="<?= $this->e($assetsBase . '/js/vendor/chart.js') ?>" defer></script>
<script type="module" src="<?= $this->e($assetsBase . '/js/olap-mount.js') ?>"></script>
<?php
$this->end();
?>
<div
    id="olap-root"
    data-api-base="<?= $this->e($apiBase) ?>"
    data-mode="group"
    data-csrf="<?= $this->e((string) ($csrf ?? '')) ?>"
></div>
