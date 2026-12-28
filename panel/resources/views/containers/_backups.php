<?php
/**
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $app
 * @var list<array<string, mixed>> $backups
 * @var string|null $error
 * @var list<array{0: int, 1: list<int>}> $caps empty: the plan keeps no backups
 * @var bool $admin     shown to an administrator under Containers
 * @var bool $copying  backups are also kept in a storage
 * @var array{copies: list<array<string, mixed>>, errors: list<string>}|null $remote copies no longer on this server
 * @var array{download: bool, delete: bool} $may
 */
use NimVor\Services\ContainerBackupService as Backups;

$id = (string) $app['id'];
$idle = (int) $app['deployed'] === 1 && (int) $app['suspended'] === 0 && !in_array($app['status'], ['deploying', 'removing'], true);
$admin ??= false;
$route = $admin
    ? ['take' => 'containers.backups.take', 'schedule' => 'containers.backups.schedule', 'restore' => 'containers.backups.restore', 'remove' => 'containers.backups.remove', 'copy' => 'containers.backups.copy', 'download' => 'containers.backups.download', 'show' => 'containers.backups.show']
    : ['take' => 'mycontainers.backup', 'schedule' => 'mycontainers.backups.schedule', 'restore' => 'mycontainers.backups.restore', 'remove' => 'mycontainers.backups.remove', 'copy' => 'mycontainers.backups.copy', 'download' => 'mycontainers.backups.download', 'show' => 'mycontainers.backups'];
$mayChange = !$admin || $this->routeAllowed('containers.backups.take');
$idle = $idle && $mayChange;
$kinds = ['manual' => 'Manual', 'scheduled' => 'Scheduled', 'pre-update' => 'Before an update', 'pre-restore' => 'Before a restore'];
$embedded ??= false;
$back = $embedded ? '<input type="hidden" name="back" value="app">' : '';
?>
<?php if ($error !== null): ?><div class="alert alert-warning small" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if ((int) $app['suspended'] === 1): ?><p class="small nim-muted">The application is suspended: nothing can be backed up or restored until it is resumed.</p>
<?php elseif (!$idle && $mayChange): ?><p class="small nim-muted">Something is being done to the application. Reload the page when it has finished.</p><?php endif; ?>

<?php if (!$mayChange): ?>
<?php elseif ($caps === []): ?><p class="small nim-muted">The plan has no space for new backups.</p>
<?php else: ?>
<div class="nim-panel p-3 mb-3">
    <p class="small">A backup holds the application's settings and all its data. The application is stopped while it is copied. The plan allows <?= (int) min(array_column($caps, 0)) ?> MB across all backups.</p>
    <?php if ($idle): ?>
    <?php ob_start(); ?>
    <p class="small">The application is stopped while its settings and data are copied, then started again.</p>
    <form method="post" action="<?= e($this->url($route['take'], ['id' => $id])) ?>" data-nim-busy><?= $this->csrfField() ?><?= $back ?><button class="btn btn-sm btn-primary">Back up now</button></form>
    <?= $this->partial('containers/_modal', ['id' => 'm-backup-' . $id, 'title' => 'New backup', 'button' => 'New backup', 'icon' => 'archive', 'style' => 'btn-primary', 'body' => (string) ob_get_clean()]) ?>
    <?php endif; ?>
    <?php ob_start(); ?>
<form method="post" action="<?= e($this->url($route['schedule'], ['id' => $id])) ?>" class="row g-2 align-items-end" data-nim-busy><?= $this->csrfField() ?><?= $back ?>
        <div class="col-auto"><label class="form-label small" for="every">Automatically</label><select class="form-select form-select-sm" id="every" name="every"><?php foreach (Backups::SCHEDULES as $k => $label): ?><option value="<?= e($k) ?>"<?= $app['backup_schedule'] === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
        <div class="col-auto"><label class="form-label small" for="keep">Copies to keep</label><input class="form-control form-control-sm" type="number" id="keep" name="keep" min="1" max="<?= Backups::MAX_KEEP ?>" value="<?= (int) $app['backup_keep'] ?>"></div>
        <div class="col-auto"><button class="btn btn-sm btn-outline-primary">Save schedule</button></div>
    </form>
<?= $this->partial('containers/_modal', ['id' => 'm-schedule-' . $id, 'title' => 'Automatic backups', 'button' => 'Schedule', 'icon' => 'clock', 'style' => 'btn-outline-primary', 'body' => (string) ob_get_clean()]) ?>
</div>
<?php endif; ?>

<div class="nim-panel table-responsive"><table class="table table-sm align-middle small mb-0">
    <thead><tr><th scope="col">Taken (UTC)</th><th scope="col">Kind</th><th scope="col" class="text-end">Size</th><?php if ($copying): ?><th scope="col">Off this server</th><?php endif; ?><th scope="col"></th></tr></thead>
    <tbody>
    <?php if ($backups === []): ?><tr><td colspan="5" class="nim-muted">No backup yet.</td></tr><?php endif; ?>
    <?php foreach ($backups as $i => $b): ?>
        <tr><td><?= e((string) $b['at']) ?></td><td><?= e($kinds[$b['kind']] ?? (string) $b['kind']) ?></td><td class="text-end"><?= e((string) round((int) $b['bytes'] / 1048576, 1)) ?> MB</td>
            <?php if ($copying): $copies = (array) ($b['copies'] ?? []); ?>
            <td><?php if ($copies === []): ?><span class="nim-muted">Not copied</span><?php endif; ?>
                <?php foreach ($copies as $c): ?><div><?php if (empty($c['error'])): ?><i class="bi bi-check-circle text-success" aria-hidden="true"></i> <?= e((string) $c['name']) ?><?php else: ?><i class="bi bi-exclamation-triangle text-danger" aria-hidden="true"></i> <?= e((string) $c['name']) ?> failed<?= $admin ? ': ' . e((string) $c['error']) : '' ?><?php endif; ?></div><?php endforeach; ?>
                <?php if ($idle): ?><form method="post" action="<?= e($this->url($route['copy'], ['id' => $id])) ?>" data-nim-busy><?= $this->csrfField() ?><?= $back ?><input type="hidden" name="file" value="<?= e((string) $b['file']) ?>"><button class="btn btn-sm btn-link p-0"><?= $copies === [] ? 'Copy now' : 'Copy again' ?></button></form><?php endif; ?></td>
            <?php endif; ?>
            <td><div class="d-flex flex-wrap justify-content-end gap-3">
                <?php if ($idle): ?>
                <form method="post" action="<?= e($this->url($route['restore'], ['id' => $id])) ?>" class="d-flex gap-2 align-items-center" data-nim-busy data-nim-confirm="Replace the current data with this backup?"><?= $this->csrfField() ?><?= $back ?><input type="hidden" name="file" value="<?= e((string) $b['file']) ?>">
                    <div class="form-check mb-0"><input class="form-check-input" type="checkbox" name="confirm" value="1" id="c<?= (int) $i ?>" required><label class="form-check-label" for="c<?= (int) $i ?>">Replace the current data</label></div>
                    <button class="btn btn-sm btn-outline-danger">Restore</button></form>
                <?php endif; ?>
                <?php if ($may['download'] && $mayChange): ?><a class="small" href="<?= e($this->url($route['download'], ['id' => $id]) . '?file=' . rawurlencode((string) $b['file'])) ?>">Download</a><?php endif; ?>
                <?php if ($mayChange && $may['delete']): ?><form method="post" action="<?= e($this->url($route['remove'], ['id' => $id])) ?>" data-nim-busy data-nim-confirm="Delete this backup and its copies?"><?= $this->csrfField() ?><?= $back ?><input type="hidden" name="file" value="<?= e((string) $b['file']) ?>"><button class="btn btn-sm btn-link p-0">Delete</button></form><?php endif; ?>
            </div></td></tr>
    <?php endforeach; ?>
    </tbody>
</table></div>
<?php if ($copying): ?>
<?php if ($remote === null): ?>
<p class="small mt-3"><a href="<?= e($this->url($route['show'], ['id' => $id]) . '?remote=1') ?>">Show backups that are only in storage</a></p>
<?php else: ?>
<h2 class="h6 mt-4">Only in storage</h2>
<?php foreach ($remote['errors'] as $line): ?><div class="alert alert-warning small" role="alert"><?= e($line) ?></div><?php endforeach; ?>
<div class="nim-panel table-responsive"><table class="table table-sm align-middle small mb-0">
    <thead><tr><th scope="col">Taken (UTC)</th><th scope="col">Storage</th><th scope="col" class="text-end">Size</th><th scope="col"></th></tr></thead>
    <tbody>
    <?php if ($remote['copies'] === []): ?><tr><td colspan="4" class="nim-muted">No backup that is not already listed above.</td></tr><?php endif; ?>
    <?php foreach ($remote['copies'] as $i => $b): ?>
        <tr><td><?= e((string) $b['at']) ?></td><td><?= e((string) $b['storage_name']) ?></td><td class="text-end"><?= e((string) round((int) $b['bytes'] / 1048576, 1)) ?> MB</td>
            <td class="text-end"><?php if ($idle): ?>
                <form method="post" action="<?= e($this->url($route['restore'], ['id' => $id])) ?>" class="d-inline-flex gap-2 align-items-center" data-nim-busy><?= $this->csrfField() ?><?= $back ?><input type="hidden" name="file" value="<?= e((string) $b['file']) ?>"><input type="hidden" name="storage_id" value="<?= (int) $b['storage_id'] ?>">
                    <div class="form-check mb-0"><input class="form-check-input" type="checkbox" name="confirm" value="1" id="r<?= (int) $i ?>" required><label class="form-check-label" for="r<?= (int) $i ?>">Replace the current data</label></div>
                    <button class="btn btn-sm btn-outline-danger">Restore</button></form>
            <?php endif; ?></td></tr>
    <?php endforeach; ?>
    </tbody>
</table></div>
<?php endif; ?>
<?php endif; ?>
