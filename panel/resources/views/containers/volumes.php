<?php
/**
 * Containers → Volumes.
 *
 * @var \NimVor\View\View $this
 * @var list<array<string, mixed>> $runtimes
 * @var string|null $runtime
 * @var list<array<string, mixed>> $volumes
 * @var list<array<string, mixed>> $backups
 * @var \NimVor\Agent\AgentException|null $agentError
 * @var string|null $error
 */
$canManage = $this->routeAllowed('containers.volumes.create');
?>
<?php $this->start(); ?>Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>Volumes<?php $this->end('title'); ?>
<?php $this->start(); ?><?= $this->partial('containers/_actions') ?><?php $this->end('actions'); ?>
<?= $this->partial('containers/_tabs', ['tab' => 'containers.volumes']) ?>

<?php if ($agentError !== null): ?><?= $this->partial('partials/agent_error', ['error' => $agentError]) ?><?php return; endif; ?>
<?php if ($runtime === null): ?>
    <div class="alert alert-warning small">No container runtime is installed and answering. <a href="<?= e($this->url('containers.runtime')) ?>">Install or start Docker or Podman</a> first.</div>
<?php return; endif; ?>
<?php if (!empty($error)): ?><div class="alert alert-danger small" role="alert"><?= e((string) $error) ?></div><?php endif; ?>

<p class="small nim-muted">A volume keeps a container's data when the container is removed or replaced. Volumes created for NimVor's containers are listed here. Removing a container never removes its volume; removing a volume deletes its data.</p>

<?php if ($canManage): ?>
<form method="post" action="<?= e($this->url('containers.volumes.create')) ?>" data-nim-busy class="d-flex flex-wrap gap-2 mb-3"><?= $this->csrfField() ?>
    <select class="form-select form-select-sm w-auto" name="runtime" aria-label="Runtime"><?php foreach ($runtimes as $r): ?><option value="<?= e((string) $r['engine']) ?>"<?= $runtime === $r['engine'] ? ' selected' : '' ?>><?= e((string) $r['name']) ?></option><?php endforeach; ?></select>
    <input class="form-control form-control-sm w-auto" name="name" placeholder="volume name" required maxlength="128" aria-label="Volume name" autocomplete="off">
    <button class="btn btn-sm btn-primary">Create volume</button>
</form>
<?php endif; ?>

<div class="nim-panel p-0 mb-3">
<?php if ($volumes === []): ?>
    <p class="small nim-muted p-3 mb-0">No volumes yet. They are created when a container asks for storage, or with the form above.</p>
<?php else: ?>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0"><?php $keep = ['runtime' => (string) $runtime]; $th = fn (string $key, string $label): string => isset($table) ? $this->partial('containers/_th', ['t' => $table, 'route' => 'containers.volumes', 'keep' => $keep, 'key' => $key, 'label' => $label]) : '<th>' . e($label) . '</th>'; ?><thead><tr><?= $th('name', 'Volume') ?><?= $th('used', 'Used by') ?><?= $th('backups', 'Backups') ?><th></th></tr></thead><tbody>
    <?php foreach ($volumes as $v): $v = (array) $v; $used = (array) ($v['used_by'] ?? []); $name = (string) $v['name']; ?>
        <tr>
            <td class="font-monospace small"><?= e($name) ?><div class="nim-muted"><?= e(substr(str_replace('T', ' ', (string) ($v['created'] ?? '')), 0, 16)) ?></div></td>
            <td class="small"><?= $used === [] ? '<span class="nim-muted">no NimVor container</span>' : e(implode(', ', array_map('strval', $used))) ?></td>
            <td class="small"><?= (int) ($v['backups'] ?? 0) ?></td>
            <td class="text-end text-nowrap">
            <?php if ($canManage): ?>
                <form method="post" action="<?= e($this->url('containers.volumes.backup')) ?>" class="d-inline" data-nim-busy><?= $this->csrfField() ?><input type="hidden" name="runtime" value="<?= e((string) $runtime) ?>"><input type="hidden" name="name" value="<?= e($name) ?>"><button class="btn btn-sm btn-outline-secondary">Back up</button></form>
                <?php if ($used === []): ?>
                <form method="post" action="<?= e($this->url('containers.volumes.remove')) ?>" class="d-inline-flex gap-1" data-nim-busy data-nim-confirm="Delete the volume <?= e($name) ?> and ALL its data? This cannot be undone."><?= $this->csrfField() ?><input type="hidden" name="runtime" value="<?= e((string) $runtime) ?>"><input type="hidden" name="name" value="<?= e($name) ?>">
                    <input class="form-control form-control-sm w-auto" name="confirm_name" placeholder="type the name" aria-label="Type <?= e($name) ?> to delete it" autocomplete="off" size="12"><button class="btn btn-sm btn-outline-danger">Delete</button></form>
                <?php endif; ?>
            <?php endif; ?></td>
        </tr>
    <?php endforeach; ?></tbody></table></div>
<?php endif; ?>
</div>

<?php if (isset($table)): ?><?= $this->partial('containers/_pager', ['t' => $table, 'route' => 'containers.volumes', 'keep' => ['runtime' => (string) $runtime], 'noun' => 'volumes']) ?><?php endif; ?>
<div class="nim-panel p-3">
    <div class="fw-semibold mb-1"><i class="bi bi-archive me-1" aria-hidden="true"></i>Backups</div>
    <p class="small nim-muted">Kept on this server in a folder only root can read, so they use disk space here. Copy them elsewhere for a real safety net. Restoring unpacks the files into a new volume, or into an existing one if you confirm: files with the same name are overwritten, other files stay.</p>
    <?php if ($backups === []): ?><p class="small nim-muted mb-0">No backups yet.</p>
    <?php else: ?><div class="table-responsive"><table class="table table-sm small align-middle mb-0"><thead><tr><th>Volume</th><th>When (UTC)</th><th>Size</th><th></th></tr></thead><tbody>
        <?php foreach ($backups as $b): $b = (array) $b; ?>
        <tr><td class="font-monospace"><?= e((string) $b['volume']) ?></td><td><?= e((string) $b['at']) ?></td><td><?= e((string) ($b['size_mb'] ?? 0)) ?> MB</td>
            <td class="text-end text-nowrap"><?php if ($canManage): ?>
                <form method="post" action="<?= e($this->url('containers.volumes.restore')) ?>" class="d-inline-flex flex-wrap gap-1 align-items-center" data-nim-busy><?= $this->csrfField() ?><input type="hidden" name="runtime" value="<?= e((string) $runtime) ?>"><input type="hidden" name="file" value="<?= e((string) $b['file']) ?>">
                    <input class="form-control form-control-sm w-auto" name="volume" value="<?= e((string) $b['volume']) ?>-restored" aria-label="Restore into volume" size="16">
                    <label class="form-check-label small"><input class="form-check-input" type="checkbox" name="overwrite" value="1"> overwrite if it exists</label>
                    <button class="btn btn-sm btn-outline-primary">Restore</button></form>
                <form method="post" action="<?= e($this->url('containers.volumes.backup_delete')) ?>" class="d-inline" data-nim-busy data-nim-confirm="Delete this backup?"><?= $this->csrfField() ?><input type="hidden" name="runtime" value="<?= e((string) $runtime) ?>"><input type="hidden" name="file" value="<?= e((string) $b['file']) ?>"><button class="btn btn-sm btn-outline-danger">Delete</button></form>
            <?php endif; ?></td></tr>
        <?php endforeach; ?></tbody></table></div>
    <?php endif; ?>
</div>
