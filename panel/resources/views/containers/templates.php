<?php
/**
 * Containers → Catalog.
 *
 * @var \NimVor\View\View $this
 * @var list<array<string, mixed>> $templates
 * @var string $q
 * @var string $category
 * @var array<string, string> $categories
 */
?>
<?php $this->start(); ?>Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>Catalog<?php $this->end('title'); ?>

<p class="small nim-muted">Ready-made applications that run in containers. Each one is deployed as an application (Docker with its compose plugin), with a pinned version, its own storage, and ports that only this computer can reach.</p>
<form method="get" action="<?= e($this->url('containers.templates')) ?>" class="d-flex flex-wrap gap-2 mb-3">
    <input class="form-control form-control-sm w-auto" type="search" name="q" value="<?= e($q) ?>" placeholder="Search" aria-label="Search the catalog">
    <select class="form-select form-select-sm w-auto" name="category" aria-label="Category"><option value="">All categories</option><?php foreach ($categories as $k => $label): ?><option value="<?= e($k) ?>"<?= $category === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select>
    <button class="btn btn-sm btn-outline-secondary">Search</button>
</form>

<?php if ($templates === []): ?>
    <div class="nim-panel p-4 text-center small nim-muted">Nothing matches “<?= e($q) ?>”.</div>
<?php else: ?>
<div class="row g-3">
<?php foreach ($templates as $t): ?>
    <div class="col-sm-6 col-lg-4"><div class="nim-panel h-100 p-3 d-flex flex-column">
        <div class="d-flex align-items-center gap-2 mb-2">
            <?php if (!empty($t['logo'])): ?><img src="<?= e('/assets/img/' . $t['logo']) ?>" alt="" width="32" height="32"><?php else: ?><i class="bi bi-<?= e((string) $t['icon']) ?> fs-3" aria-hidden="true"></i><?php endif; ?>
            <div><div class="fw-semibold"><?= e((string) $t['title']) ?></div><div class="small nim-muted"><?= e((string) ($categories[$t['category']] ?? '')) ?></div></div>
        </div>
        <p class="small mb-2"><?= e((string) $t['description']) ?></p>
        <div class="small nim-muted mb-2"><span class="badge text-bg-secondary">Docker</span> <span class="font-monospace"><?= e((string) $t['image']) ?></span><br><?= e((string) $t['needs']) ?></div>
        <a class="btn btn-sm btn-primary mt-auto align-self-start" href="<?= e($this->url('containers.templates.show', ['slug' => (string) $t['slug']])) ?>">Set up</a>
    </div></div>
<?php endforeach; ?>
</div>
<?php endif; ?>
