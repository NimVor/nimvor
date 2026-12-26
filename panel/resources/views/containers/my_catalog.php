<?php
/**
 * @var \NimVor\View\View $this
 * @var array<string, array<string, mixed>> $templates
 * @var array<string, mixed> $plan
 * @var array<string, int> $used
 */
?>
<?php $this->start(); ?>My Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>New application<?php $this->end('title'); ?>

<p class="small"><a href="<?= e($this->url('mycontainers')) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> My Containers</a></p>
<?= $this->partial('containers/_my_usage', ['plan' => $plan, 'used' => $used]) ?>
<?php if ($templates === []): ?>
    <p class="nim-muted">Your plan offers no applications yet. Ask your provider.</p>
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
