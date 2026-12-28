<?php
/**
 * The tabs of Containers → Settings.
 *
 * @var \NimVor\View\View $this
 * @var string $tab the route name of the active tab
 */
?>
<nav class="nim-subtabs" data-nim-nav aria-label="Container settings">
    <?php foreach (['containers.settings' => ['General', 'sliders'], 'containers.runtime' => ['Runtime', 'cpu'], 'containers.catalog' => ['Catalog', 'grid'], 'containers.destinations' => ['Backup destinations', 'cloud-upload'], 'containers.backups' => ['Account backups', 'archive'], 'containers.recovery' => ['Recovery', 'life-preserver']] as $route => [$label, $icon]): ?>
        <?php if ($this->routeAllowed($route)): ?><a href="<?= e($this->url($route)) ?>"<?= $tab === $route ? ' class="active" aria-current="page"' : '' ?>><i class="bi bi-<?= e($icon) ?> me-1" aria-hidden="true"></i><?= e($label) ?></a><?php endif; ?>
    <?php endforeach; ?>
</nav>
