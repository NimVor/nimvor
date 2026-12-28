<?php
/**
 * The tabs of Containers → Settings.
 *
 * @var \NimVor\View\View $this
 * @var string $tab the route name of the active tab, or the section of containers.settings
 */
?>
<nav class="nim-subtabs" data-nim-nav aria-label="Container settings">
    <?php if ($this->routeAllowed('containers.settings')): foreach (['general' => ['General', 'sliders'], 'defaults' => ['Defaults', 'toggles'], 'networking' => ['Networking', 'diagram-3'], 'storage' => ['Storage', 'hdd']] as $section => [$label, $icon]): ?>
        <a href="<?= e($section === 'general' ? $this->url('containers.settings') : $this->url('containers.settings.section', ['section' => $section])) ?>"<?= $tab === $section ? ' class="active" aria-current="page"' : '' ?>><i class="bi bi-<?= e($icon) ?> me-1" aria-hidden="true"></i><?= e($label) ?></a>
    <?php endforeach; endif; ?>
    <?php foreach (['containers.runtime' => ['Runtime', 'cpu'], 'containers.catalog' => ['Catalog', 'grid'], 'containers.destinations' => ['Backup destinations', 'cloud-upload'], 'containers.backups' => ['Account backups', 'archive'], 'containers.recovery' => ['Recovery', 'life-preserver']] as $route => [$label, $icon]): ?>
        <?php if ($this->routeAllowed($route)): ?><a href="<?= e($this->url($route)) ?>"<?= $tab === $route ? ' class="active" aria-current="page"' : '' ?>><i class="bi bi-<?= e($icon) ?> me-1" aria-hidden="true"></i><?= e($label) ?></a><?php endif; ?>
    <?php endforeach; ?>
</nav>
