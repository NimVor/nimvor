<?php
/**
 * @var \NimVor\View\View $this
 * @var array<string, mixed>|null $storage compose.storage
 * @var string|null $error
 */
?>
<?php if ($error !== null): ?><div class="alert alert-warning small"><?= e($error) ?></div>
<?php elseif ((array) ($storage['volumes'] ?? []) === []): ?><p class="small nim-muted">This application keeps no data in named volumes.</p>
<?php else: ?>
<div class="nim-panel table-responsive mb-2"><table class="table table-sm align-middle mb-0"><thead><tr><th scope="col">Volume</th><th scope="col" class="text-end">Used</th></tr></thead><tbody>
    <?php foreach ((array) $storage['volumes'] as $v): $v = (array) $v; ?>
    <tr><td class="font-monospace small"><?= e((string) ($v['name'] ?? '')) ?></td><td class="text-end small"><?= !empty($v['size_known']) ? e(format_bytes((int) round((float) ($v['size_mb'] ?? 0) * 1048576))) : 'not measured' ?></td></tr>
    <?php endforeach; ?>
    <tr><th scope="row">Total</th><th class="text-end"><?= e(format_bytes((int) round((float) ($storage['total_mb'] ?? 0) * 1048576))) ?><?= empty($storage['complete']) ? ' or more' : '' ?></th></tr>
</tbody></table></div>
<?php if ($this->routeAllowed('containers.volumes')): ?><p class="small mb-0"><a href="<?= e($this->url('containers.volumes')) ?>">Back up or restore a volume</a></p><?php endif; ?>
<?php endif; ?>
