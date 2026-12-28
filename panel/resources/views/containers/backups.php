<?php
/**
 * Containers → account backups.
 *
 * @var \NimVor\View\View $this
 * @var list<array<string, mixed>> $apps
 * @var array<string, array{count: int, bytes: int, latest: string, owner: string, failed: int}> $held by application name
 * @var string|null $error
 */
use NimVor\Services\ContainerBackupService as Backups;

?>
<?php $this->start(); ?>Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>Account backups<?php $this->end('title'); ?>
<?= $this->partial('containers/_settings_tabs', ['tab' => 'containers.backups']) ?>

<p class="small nim-muted">Backups of the applications hosting accounts run. Volumes of your own containers are backed up on the Volumes page.</p>
<?php if ($error !== null): ?><div class="alert alert-warning small" role="alert"><?= e($error) ?></div><?php endif; ?>

<?php if ($apps === []): ?>
    <div class="nim-panel p-4 text-center"><div class="fw-semibold mb-1">No account runs an application</div></div>
<?php else: ?>
<div class="nim-panel table-responsive"><table class="table table-sm align-middle small mb-0">
    <thead><tr><th scope="col">Application</th><th scope="col">Account</th><th scope="col">Automatic</th><th scope="col" class="text-end">Backups</th><th scope="col" class="text-end">Size</th><th scope="col">Latest (UTC)</th></tr></thead>
    <tbody>
    <?php foreach ($apps as $app): $h = $held[(string) $app['name']] ?? null; $mine = $h !== null && $h['owner'] === (string) $app['owner_user_id']; ?>
        <tr><td><a class="fw-semibold" href="<?= e($this->url('containers.backups.show', ['id' => (string) $app['id']])) ?>"><?= e((string) $app['name']) ?></a></td>
            <td><?= e((string) ($app['owner_name'] ?? '')) ?></td>
            <td><?= e(Backups::SCHEDULES[(string) $app['backup_schedule']] ?? 'Off') ?></td>
            <td class="text-end"><?= $mine ? (int) $h['count'] : 0 ?></td>
            <td class="text-end"><?= $mine ? e((string) round($h['bytes'] / 1048576, 1)) . ' MB' : '—' ?></td>
            <td><?= $mine ? e($h['latest']) : '—' ?><?php if ($mine && $h['failed'] > 0): ?><div class="text-danger"><?= (int) $h['failed'] ?> with a failed copy</div><?php endif; ?></td></tr>
    <?php endforeach; ?>
    </tbody>
</table></div>
<?php endif; ?>
