<?php
/** @var \NimVor\View\View $this */
/** @var string $content */
$pageTitle = $this->section('title') !== '' ? trim(strip_tags($this->section('title'))) : ($panel_name ?? 'NimVor');
?>
<!doctype html>
<html lang="en" data-bs-theme="light"<?= $this->themeAttrs() ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= e($this->csrfToken()) ?>">
    <title><?= e($pageTitle) ?> · <?= e($panel_name ?? 'NimVor') ?></title>
    <link rel="icon" href="<?= e($this->asset('assets/img/favicon.ico')) ?>" sizes="any">
    <link rel="icon" href="<?= e($this->asset('assets/img/favicon-64.png')) ?>" type="image/png" sizes="64x64">
    <link rel="apple-touch-icon" href="<?= e($this->asset('assets/img/apple-touch-icon.png')) ?>">
    <link rel="stylesheet" href="<?= e($this->asset('assets/vendor/bootstrap/css/bootstrap.min.css')) ?>">
    <link rel="stylesheet" href="<?= e($this->asset('assets/vendor/bootstrap-icons/bootstrap-icons.min.css')) ?>">
    <link rel="stylesheet" href="<?= e($this->asset('assets/css/nimvor.css')) ?>">
    <?= $this->partial('partials/theme_assets') ?>
    <script src="<?= e($this->asset('assets/js/theme.js')) ?>"></script>
</head>
<body class="nim-tool">
<header class="nim-tool-bar">
    <?= $this->section('back') ?>
    <div class="nim-tool-title"><?= $this->section('title') ?></div>
    <div class="ms-auto d-flex align-items-center gap-2">
        <?= $this->section('actions') ?>
        <button class="btn btn-sm btn-outline-secondary" type="button" data-nim-theme-toggle aria-label="Toggle dark mode"><i class="bi bi-circle-half"></i></button>
    </div>
</header>
<main class="nim-tool-main">
    <?= $this->partial('partials/impersonation_bar') ?>
    <?= $this->partial('partials/flash') ?>
    <?= $content ?>
</main>
<?= $this->partial('partials/confirm_modal') ?>
<?= $this->partial('partials/job_modal') ?>
<div class="toast-container position-fixed bottom-0 end-0 p-3" id="nim-toasts"></div>
<script src="<?= e($this->asset('assets/vendor/bootstrap/js/bootstrap.bundle.min.js')) ?>"></script>
<script src="<?= e($this->asset('assets/js/nimvor.js')) ?>"></script>
<?= $this->section('scripts') ?>
</body>
</html>
