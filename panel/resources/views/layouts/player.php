<?php
/** @var \NimVor\View\View $this */
/** @var string $content */
$theme = isset($info['settings']['theme']) && $info['settings']['theme'] === 'light' ? 'light' : 'dark';
?>
<!doctype html>
<html lang="en" class="radio-<?= e($theme) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title><?= e(isset($info['title']) ? (string) $info['title'] : 'Radio') ?></title>
    <link rel="stylesheet" href="<?= e($this->asset('assets/css/radio-player.css')) ?>">
</head>
<body class="radio-body">
<?= $content ?>
<script src="<?= e($this->asset('assets/js/radio-player.js')) ?>"></script>
</body>
</html>
