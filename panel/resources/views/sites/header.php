<?php
/** @var \NimVor\View\View $this */
/** @var array<string, mixed> $site */
use NimVor\View\SiteMenu;

$active = $tab ?? 'overview';
$scheme = $site['https'] ? 'https://' : 'http://';
$items = SiteMenu::items($this, $site);
// The sidebar shows this website's menu under "Websites".
// A page that is a tab of another (Web firewall under Security, Manual settings under Settings …) lights the entry of its group.
$this->share('site_menu', ['site' => $site, 'active' => SiteMenu::leaderOf($active), 'items' => $items]);
$tabs = SiteMenu::tabs($this, $site, $active);
$current = null;
foreach (SiteMenu::all($this, $site) as $i) {
    if ($i['key'] === $active) {
        $current = $i;
    }
}
?>
<?php $this->start(); ?><?= e($site['domain']) ?><?= !empty($site['is_local']) ? ' <span class="badge text-bg-info">Local</span>' : '' ?><?php $this->end('title'); ?>
<?php $this->start(); ?>
<span class="nim-site-status">
    <?php if (!empty($site['account_suspended'])): ?><span class="nim-state is-error">Account suspended</span>
    <?php elseif ($site['status'] === 'error'): ?><span class="nim-state is-error">Needs attention</span>
    <?php elseif ($site['enabled']): ?><span class="nim-state is-ok">Active</span>
    <?php else: ?><span class="nim-state is-off">Disabled</span><?php endif; ?>
    <?php if ($site['kind'] === 'php'): ?><span>PHP <?= e($site['php_version']) ?></span><?php elseif ($site['kind'] === 'proxy'): ?><span>Application proxy</span><?php else: ?><span>Static website</span><?php endif; ?>
    <span><i class="bi bi-<?= $site['https'] ? 'lock-fill text-success' : 'unlock' ?>" aria-hidden="true"></i> HTTPS <?= $site['https'] ? 'on' : 'off' ?></span>
</span>
<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>
<?php if (!$this->simpleLayout()): ?>
<button class="btn btn-sm btn-outline-secondary d-lg-none" type="button" data-nim-toggle="sidebar" aria-controls="nim-sidebar" data-nim-site-menu-button><i class="bi bi-list-nested"></i> Website menu</button>
<?php endif; ?>
<?php if ($site['owner_id'] !== null && (int) $site['owner_id'] !== (int) (($this->shared('user') ?? [])['id'] ?? 0) && empty($site['account_suspended']) && $this->can(\NimVor\Security\Permissions::USERS_MANAGE) && $this->hasRoute('sites.impersonate') && ($this->shared('impersonator') ?? null) === null): ?>
    <form method="post" action="<?= e($this->url('sites.impersonate', ['id' => (int) $site['id']])) ?>" class="d-inline" data-nim-noajax>
        <?= $this->csrfField() ?>
        <button class="btn btn-sm btn-outline-secondary" type="submit" title="Open the panel as this website's owner"><i class="bi bi-box-arrow-in-right"></i><span class="d-none d-sm-inline"> Sign in as owner</span></button>
    </form>
<?php endif; ?>
<?php if ($site['enabled']): ?>
    <a class="btn btn-sm btn-outline-primary" href="<?= e($scheme . $site['domain']) ?>/" target="_blank" rel="noopener noreferrer"><i class="bi bi-box-arrow-up-right"></i><span class="d-none d-sm-inline"> Visit site</span></a>
<?php endif; ?>
<?php $this->end('actions'); ?>
<nav class="nim-crumbs" aria-label="Breadcrumb">
    <a href="<?= e($this->url('websites')) ?>">Websites</a>
    <i class="bi bi-chevron-right" aria-hidden="true"></i>
    <?php if ($active === 'overview' || $current === null): ?>
        <span aria-current="page"><?= e($site['domain']) ?></span>
    <?php else: ?>
        <a href="<?= e($this->url('sites.show', ['id' => (int) $site['id']])) ?>"><?= e($site['domain']) ?></a>
        <i class="bi bi-chevron-right" aria-hidden="true"></i>
        <span aria-current="page"><i class="bi bi-<?= e($current['icon']) ?> me-1" aria-hidden="true"></i><?= e($current['label']) ?></span>
    <?php endif; ?>
</nav>
<?php if ($tabs !== null): ?>
<div class="nim-subtabs mb-3" role="navigation" aria-label="<?= e($current !== null ? $current['label'] : 'Sections') ?>">
    <?php foreach ($tabs as $t): ?><a href="<?= e($t['url']) ?>"<?= $t['active'] ? ' class="active" aria-current="page"' : '' ?>><?= e($t['label']) ?></a><?php endforeach; ?>
</div>
<?php endif; ?>
