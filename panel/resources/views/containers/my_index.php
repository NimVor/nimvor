<?php
/**
 * @var \NimVor\View\View $this
 * @var list<array<string, mixed>> $rows
 * @var array<string, mixed> $plan
 * @var array<string, int> $used
 */
?>
<?php $this->start(); ?>My Containers<?php $this->end('title'); ?>

<?= $this->partial('containers/_my_nav', ['current' => 'overview']) ?>
<?= $this->partial('containers/_my_usage', ['plan' => $plan, 'used' => $used]) ?>
<p><a class="btn btn-primary btn-sm" href="<?= e($this->url('mycontainers.new')) ?>">New application</a></p>
<?php if ($rows === []): ?>
    <p class="nim-muted">You have no applications yet.</p>
<?php else: ?>
<div class="nim-panel table-responsive"><table class="table table-sm align-middle mb-0">
    <thead><tr><th scope="col">Name</th><th scope="col">Application</th><th scope="col">State</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $state = (int) $r['suspended'] === 1 ? 'suspended' : ($r['status'] === 'ready' ? ((int) $r['running'] === 1 ? 'running' : 'stopped') : (string) $r['status']); ?>
        <tr><td><a href="<?= e($this->url('mycontainers.show', ['id' => (string) $r['id']])) ?>"><?= e((string) $r['name']) ?></a></td><td><?= e((string) $r['template']) ?><?= $r['version'] !== '' ? ' <span class="nim-muted">' . e((string) $r['version']) . '</span>' : '' ?></td><td><?= e($state) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
</table></div>
<?php endif; ?>
