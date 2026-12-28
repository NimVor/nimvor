<?php /** @var \NimVor\View\View $this */ ?>
<div class="d-flex flex-wrap gap-2">
    <?php if ($this->routeAllowed('containers.compose.store')): ?><a class="btn btn-sm btn-primary" href="<?= e($this->url('containers.templates')) ?>"><i class="bi bi-plus-lg" aria-hidden="true"></i> Create application</a><?php endif; ?>
    <?php if ($this->routeAllowed('containers.settings')): ?><a class="btn btn-sm btn-outline-secondary" href="<?= e($this->url('containers.settings')) ?>"><i class="bi bi-gear" aria-hidden="true"></i> Settings</a><?php endif; ?>
    <a class="btn btn-sm btn-outline-secondary" href="" title="Refresh" aria-label="Refresh" data-nim-refresh><i class="bi bi-arrow-clockwise" aria-hidden="true"></i></a>
</div>
