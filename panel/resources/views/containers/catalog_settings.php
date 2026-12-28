<?php
/**
 * Containers → catalog settings.
 *
 * @var \NimVor\View\View $this
 * @var list<array<string, mixed>> $templates the page shown, each with state, policy and services
 * @var int $total
 * @var int $page
 * @var int $pages
 * @var array{q: string, category: string, status: string, sort: string} $filters
 * @var array<string, string> $newer upstream releases ahead of what is approved, by slug
 */
use NimVor\Services\ContainerTemplateCatalog as Catalog;
?>
<?php $this->start(); ?>Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>Catalog settings<?php $this->end('title'); ?>
<?= $this->partial('containers/_settings_tabs', ['tab' => 'containers.catalog']) ?>

<p class="small nim-muted">Which applications hosting accounts may deploy. Administrators can deploy any of them. A plan also has to allocate containers: see <a href="<?= e($this->url('plans')) ?>">Hosting plans</a>.</p>
<div class="d-flex justify-content-end mb-2"><a class="btn btn-sm btn-primary" href="<?= e($this->url('containers.custom.new')) ?>"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add application</a></div>
<?php $link = fn (int $n): string => $this->url('containers.catalog') . '?' . http_build_query(array_filter($filters) + ['page' => $n]);
$states = ['offered' => ['Offered', 'success'], 'hidden' => ['Not offered', 'secondary'], 'deprecated' => ['Deprecated', 'warning'], 'never' => ['Never offered', 'secondary']]; ?>
<form method="get" action="<?= e($this->url('containers.catalog')) ?>" class="row g-2 mb-3" data-nim-nav-form>
    <div class="col-md-4"><input class="form-control form-control-sm" type="search" name="q" value="<?= e($filters['q']) ?>" placeholder="Search" aria-label="Search the catalog"></div>
    <div class="col-6 col-md-3"><select class="form-select form-select-sm" name="category" aria-label="Category"><option value="">All categories</option><?php foreach (Catalog::CATEGORIES as $k => $label): ?><option value="<?= e($k) ?>"<?= $filters['category'] === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
    <div class="col-6 col-md-2"><select class="form-select form-select-sm" name="status" aria-label="Status"><option value="">Any status</option><?php foreach ($states as $k => $s): ?><option value="<?= e($k) ?>"<?= $filters['status'] === $k ? ' selected' : '' ?>><?= e($s[0]) ?></option><?php endforeach; ?></select></div>
    <div class="col-8 col-md-2"><select class="form-select form-select-sm" name="sort" aria-label="Sort by"><?php foreach (['name' => 'By name', 'category' => 'By category', 'offered' => 'Offered first'] as $k => $label): ?><option value="<?= e($k) ?>"<?= $filters['sort'] === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
    <div class="col-4 col-md-1 d-grid"><button class="btn btn-sm btn-outline-secondary">Apply</button></div>
</form>

<?php if ($templates === []): ?>
    <div class="nim-panel p-4 text-center small nim-muted">No application matches these filters.</div>
<?php else: ?>
<div class="row g-3">
<?php foreach ($templates as $t): $slug = (string) $t['slug']; $p = $t['policy']; [$label, $colour] = $states[$t['state']]; ?>
    <div class="col-sm-6 col-xl-4"><div class="nim-panel h-100 p-3 d-flex flex-column">
        <div class="d-flex align-items-start gap-2 mb-2">
            <?php if (!empty($t['logo'])): ?><img src="<?= e('/assets/img/' . $t['logo']) ?>" alt="" width="32" height="32"><?php else: ?><i class="bi bi-<?= e((string) $t['icon']) ?> fs-3" aria-hidden="true"></i><?php endif; ?>
            <div class="flex-grow-1"><div class="fw-semibold"><?= e((string) $t['title']) ?></div><div class="small nim-muted"><?= e(Catalog::CATEGORIES[$t['category']] ?? '') ?></div></div>
            <?php if (!empty($t['custom'])): ?><span class="badge text-bg-info">Added</span><?php endif; ?>
            <span class="badge text-bg-<?= e($colour) ?>"<?= $t['state'] === 'never' ? ' title="' . e(Catalog::NOT_FOR_ACCOUNTS[$slug]) . '"' : '' ?>><?= e($label) ?></span>
        </div>
        <p class="small mb-2"><?= e((string) $t['description']) ?></p>
        <dl class="small row mb-2 g-0">
            <dt class="col-4 fw-normal nim-muted">Versions</dt><dd class="col-8 mb-0 font-monospace"><?= e((string) $p['versions'] !== '' ? str_replace("\n", ', ', (string) $p['versions']) : Catalog::defaultVersion($slug)) ?><?php if (isset($newer[$slug])): ?> <span class="badge text-bg-info">new release <?= e($newer[$slug]) ?></span><?php endif; ?></dd>
            <dt class="col-4 fw-normal nim-muted">Containers</dt><dd class="col-8 mb-0"><?= (int) $t['services'] ?>, each <?= (int) $p['memory_mb'] ?> MB and <?= (int) $p['cpu_percent'] ?>% CPU</dd>
            <dt class="col-4 fw-normal nim-muted">Runtime</dt><dd class="col-8 mb-0">Docker with Compose</dd>
        </dl>
        <div class="d-flex flex-wrap gap-2 mt-auto">
            <a class="btn btn-sm btn-primary" href="<?= e($this->url('containers.templates.show', ['slug' => $slug])) ?>">Deploy</a>
            <a class="btn btn-sm btn-outline-secondary" href="<?= e($this->url('containers.catalog.edit', ['slug' => $slug])) ?>">Settings</a>
            <?php if ($t['state'] !== 'never'): $on = (int) ($p['customer_enabled'] ?? 0) === 1; ?>
            <form method="post" action="<?= e($this->url('containers.catalog.offer', ['slug' => $slug])) ?>" data-nim-busy><?= $this->csrfField() ?><input type="hidden" name="offer" value="<?= $on ? '0' : '1' ?>"><button class="btn btn-sm btn-outline-<?= $on ? 'warning' : 'success' ?>"><?= $on ? 'Withdraw' : 'Offer' ?></button></form>
            <?php endif; ?>
            <div class="dropdown"><button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?= e('More for ' . $t['title']) ?>">More</button>
                <ul class="dropdown-menu">
                    <li><a class="dropdown-item" href="<?= e($this->url('containers.custom.new') . '?from=' . rawurlencode($slug)) ?>">Duplicate</a></li>
                    <?php if (!empty($t['custom'])): ?>
                    <li><a class="dropdown-item" href="<?= e($this->url('containers.custom.edit', ['slug' => $slug])) ?>">Edit the application</a></li>
                    <li><form method="post" action="<?= e($this->url('containers.custom.delete', ['slug' => $slug])) ?>" data-nim-busy data-nim-confirm="Delete <?= e((string) $t['title']) ?> from the catalog?"><?= $this->csrfField() ?><button class="dropdown-item text-danger">Delete</button></form></li>
                    <?php endif; ?>
                </ul></div>
        </div>
    </div></div>
<?php endforeach; ?>
</div>
<?php endif; ?>
<div class="d-flex justify-content-between align-items-center mt-3 small nim-muted">
    <span><?= (int) $total ?> application<?= $total === 1 ? '' : 's' ?></span>
    <?php if ($pages > 1): ?><nav aria-label="Pages"><ul class="pagination pagination-sm mb-0"><?php for ($n = 1; $n <= $pages; $n++): ?><li class="page-item<?= $n === $page ? ' active' : '' ?>"><a class="page-link" data-nim-nav href="<?= e($link($n)) ?>"><?= $n ?></a></li><?php endfor; ?></ul></nav><?php endif; ?>
</div>
