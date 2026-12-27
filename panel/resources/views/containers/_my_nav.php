<?php
/**
 * @var \NimVor\View\View $this
 * @var string $current
 */
?>
<nav class="nim-subtabs mb-3" aria-label="My Containers">
<?php foreach (['overview' => ['Applications', 'mycontainers'], 'new' => ['Deploy', 'mycontainers.new'], 'domains' => ['Domains', 'mycontainers.all.domains'], 'storage' => ['Storage', 'mycontainers.all.storage'], 'backups' => ['Backups', 'mycontainers.all.backups'], 'usage' => ['Resource usage', 'mycontainers.all.usage'], 'history' => ['Deployment history', 'mycontainers.all.history']] as $key => [$label, $route]): ?>
    <a class="<?= $current === $key ? 'active' : '' ?>"<?= $current === $key ? ' aria-current="page"' : '' ?> href="<?= e($this->url($route)) ?>"><?= e($label) ?></a>
<?php endforeach; ?>
</nav>
