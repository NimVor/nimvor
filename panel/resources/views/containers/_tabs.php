<?php
/**
 * The tabs of the containers dashboard. Each tab is a page of its own address; nimvor.js swaps it in place, so the
 * address, search and page number survive Back and reload.
 *
 * @var \NimVor\View\View $this
 * @var string $tab the route name of the active tab
 */
?>
<nav class="nim-subtabs" data-nim-nav aria-label="Containers">
    <?php foreach (['containers' => ['Applications', 'boxes'], 'containers.all' => ['Containers', 'box-seam'], 'containers.images' => ['Images', 'layers'], 'containers.volumes' => ['Volumes', 'device-hdd'], 'containers.networks' => ['Networks', 'diagram-3'], 'containers.history' => ['Activity', 'clock-history']] as $route => [$label, $icon]): ?>
        <?php if ($this->routeAllowed($route)): ?><a href="<?= e($this->url($route)) ?>"<?= $tab === $route ? ' class="active" aria-current="page"' : '' ?>><i class="bi bi-<?= e($icon) ?> me-1" aria-hidden="true"></i><?= e($label) ?></a><?php endif; ?>
    <?php endforeach; ?>
</nav>
