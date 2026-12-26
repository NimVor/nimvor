<?php
/**
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $app
 * @var array{volumes: list<array<string, mixed>>, total_mb: float, complete: bool} $storage
 * @var list<array{0: int, 1: list<int>}> $caps
 */
?>
<?php $this->start(); ?>My Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>Storage used by <?= e((string) $app['name']) ?><?php $this->end('title'); ?>

<p class="small"><a href="<?= e($this->url('mycontainers.show', ['id' => (string) $app['id']])) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> <?= e((string) $app['name']) ?></a></p>
<div class="nim-panel table-responsive"><table class="table table-sm align-middle mb-0">
    <thead><tr><th scope="col">Volume</th><th scope="col" class="text-end">Size</th></tr></thead>
    <tbody>
    <?php foreach ($storage['volumes'] as $v): ?><tr><td><?= e((string) $v['name']) ?></td><td class="text-end"><?= !empty($v['size_known']) ? e((string) $v['size_mb']) . ' MB' : 'not measured' ?></td></tr><?php endforeach; ?>
    <tr><th scope="row">Total<?= $storage['complete'] ? '' : ' (incomplete)' ?></th><td class="text-end fw-semibold"><?= e((string) $storage['total_mb']) ?> MB</td></tr>
    </tbody>
</table></div>
<?php if ($caps !== []): ?><p class="small nim-muted mt-2">The plan allows <?= (int) min(array_column($caps, 0)) ?> MB across all applications.</p><?php endif; ?>
