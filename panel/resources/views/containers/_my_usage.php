<?php
/**
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $plan
 * @var array<string, int|float> $used
 */
$rows = [
    ['Containers', 'containers', 'max_containers', ''], ['Running', 'running', 'max_running_containers', ''],
    ['Memory', 'memory_mb', 'container_memory_mb', ' MB'], ['CPU', 'cpu_percent', 'container_cpu_percent', '%'],
    ['Storage', 'storage_mb', 'container_storage_mb', ' MB'], ['Domains', 'domains', 'max_container_domains', ''],
    ['Bandwidth this month', 'bandwidth_mb', 'bandwidth_mb', ' MB'],
];
?>
<div class="row g-2 mb-3 small">
<?php foreach ($rows as [$label, $key, $column, $unit]): $have = (int) ($used[$key] ?? 0); $limit = (int) ($plan[$column] ?? 0); ?>
    <div class="col-6 col-md-2"><div class="nim-muted"><?= e($label) ?></div><div><?= e($have . $unit) ?><?= $limit > 0 ? ' of ' . e($limit . $unit) : '' ?></div>
        <?php if ($limit > 0): ?><progress class="w-100" max="<?= $limit ?>" value="<?= min($have, $limit) ?>" aria-label="<?= e($label) ?> used"></progress><div class="nim-muted"><?= e(max(0, $limit - $have) . $unit) ?> left</div><?php endif; ?></div>
<?php endforeach; ?>
    <?php if ((int) ($plan['container_backup_mb'] ?? 0) > 0): ?><div class="col-6 col-md-2"><div class="nim-muted">Backup space</div><div><?= (int) $plan['container_backup_mb'] ?> MB</div></div><?php endif; ?>
</div>
