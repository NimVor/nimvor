<?php
/** @var \NimVor\View\View $this */
/** @var string $content */
?>
<!doctype html>
<html lang="en" data-bs-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= e($this->csrfToken()) ?>">
    <title><?= e($title ?? 'Sign in') ?> · <?= e($panel_name ?? 'NimVor') ?></title>
    <link rel="icon" href="<?= e($this->asset('assets/img/favicon.ico')) ?>" sizes="any">
    <link rel="icon" href="<?= e($this->asset('assets/img/favicon-64.png')) ?>" type="image/png" sizes="64x64">
    <link rel="apple-touch-icon" href="<?= e($this->asset('assets/img/apple-touch-icon.png')) ?>">
    <link rel="stylesheet" href="<?= e($this->asset('assets/vendor/bootstrap/css/bootstrap.min.css')) ?>">
    <link rel="stylesheet" href="<?= e($this->asset('assets/vendor/bootstrap-icons/bootstrap-icons.min.css')) ?>">
    <link rel="stylesheet" href="<?= e($this->asset('assets/css/nimvor.css')) ?>">
    <script src="<?= e($this->asset('assets/js/theme.js')) ?>"></script>
</head>
<body class="nim-auth-body">
<div class="nim-auth-split">
    <aside class="nim-auth-side">
        <div class="nim-auth-brand">
            <img src="<?= e($this->asset('assets/img/logo-dark.png')) ?>" alt="" width="44" height="44">
            <span><?= e($panel_name ?? 'NimVor') ?></span>
        </div>
        <div class="nim-auth-hero">
            <h2>Run your servers with confidence.</h2>
            <p>Websites, email, databases, SSL and security for your Linux servers, in one open-source panel.</p>
        </div>
        <footer class="nim-auth-sidefoot">
            <span>NimVor <?= e($app_version ?? '') ?></span>
            <nav aria-label="Project links">
                <a href="https://nimvor.com/resources/blog" target="_blank" rel="noopener noreferrer">News</a>
                <a href="https://nimvor.com/docs" target="_blank" rel="noopener noreferrer">Documentation</a>
                <a href="https://nimvor.com/sponsor" target="_blank" rel="noopener noreferrer">Donation</a>
                <a href="https://nimvor.com/api-reference" target="_blank" rel="noopener noreferrer">API</a>
            </nav>
        </footer>
    </aside>
    <main class="nim-auth">
        <?= $content ?>
    </main>
</div>
</body>
</html>
