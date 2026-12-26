<?php
/**
 * @var \NimVor\View\View $this
 * @var array<string, array<string, mixed>> $templates
 * @var array<string, mixed> $plan
 * @var array<string, int> $used
 * @var list<string> $categories
 * @var string $q
 * @var string $category
 * @var ?string $unavailable
 */
?>
<?php $this->start(); ?>My Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>New application<?php $this->end('title'); ?>

<?= $this->partial('containers/_my_nav', ['current' => 'new']) ?>

<p class="small"><a href="<?= e($this->url('mycontainers')) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> My Containers</a></p>
<?= $this->partial('containers/_my_usage', ['plan' => $plan, 'used' => $used]) ?>
<?php if ($unavailable !== null): ?>
    <div class="alert alert-warning">Applications cannot be deployed on this server yet. Ask your provider.</div>
<?php endif; ?>
<form method="get" action="<?= e($this->url('mycontainers.new')) ?>" class="row g-2 align-items-end mb-3">
    <div class="col-sm-5"><label class="form-label small" for="q">Search</label><input class="form-control form-control-sm" type="search" id="q" name="q" maxlength="60" value="<?= e($q) ?>"></div>
    <div class="col-sm-3"><label class="form-label small" for="category">Category</label><select class="form-select form-select-sm" id="category" name="category"><option value="">All</option><?php foreach ($categories as $c): ?><option value="<?= e($c) ?>"<?= $c === $category ? ' selected' : '' ?>><?= e(ucfirst($c)) ?></option><?php endforeach; ?></select></div>
    <div class="col-auto"><button class="btn btn-outline-primary btn-sm">Show</button></div>
</form>
<?php if ($templates === []): ?>
    <p class="nim-muted"><?= $q === '' && $category === '' ? 'Your plan offers no applications yet. Ask your provider.' : 'No application matches.' ?></p>
<?php else: ?>
<div class="row g-3">
    <?php foreach ($templates as $slug => $t): ?>
    <div class="col-md-6 col-lg-4"><div class="nim-panel p-3 h-100 d-flex flex-column">
        <div class="d-flex align-items-center gap-2 mb-2"><?php if (!empty($t['logo'])): ?><img src="<?= e('/assets/img/' . $t['logo']) ?>" alt="" width="32" height="32"><?php else: ?><i class="bi bi-<?= e((string) $t['icon']) ?> fs-3" aria-hidden="true"></i><?php endif; ?><div class="fw-semibold"><?= e((string) $t['title']) ?></div></div>
        <p class="small flex-grow-1"><?= e((string) $t['description']) ?></p>
        <p class="small nim-muted"><?= (int) $t['containers'] ?> container<?= (int) $t['containers'] === 1 ? '' : 's' ?> · <?= (int) $t['memory_mb'] ?> MB · <?= (int) $t['cpu_percent'] ?>% CPU</p>
        <a class="btn btn-outline-primary btn-sm align-self-start" href="<?= e($this->url('mycontainers.form', ['slug' => (string) $slug])) ?>">Choose <span class="visually-hidden"><?= e((string) $t['title']) ?></span></a>
    </div></div>
    <?php endforeach; ?>
</div>
<?php endif; ?>
