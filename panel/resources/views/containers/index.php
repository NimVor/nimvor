<?php
/**
 * Containers → list.
 *
 * @var \NimVor\View\View $this
 * @var list<array<string, mixed>> $rows containers with the runtime's live state under "live"
 * @var array<string, string> $errors runtime => why the runtime did not answer
 * @var string $q search text
 * @var string $state state filter
 * @var \NimVor\Support\TableView $table
 * @var int $matched rows that match the search and filter
 * @var int $total containers before any filter
 * @var bool $showOverview
 */
$canManage = $this->routeAllowed('containers.store');
$badge = ['ready' => 'success', 'creating' => 'info', 'failed' => 'danger', 'missing' => 'warning'];
?>
<?php $this->start(); ?>Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>Containers<?php $this->end('title'); ?>

<?php foreach ($errors as $rt => $msg): ?><div class="alert alert-warning small"><strong><?= e(ucfirst((string) $rt)) ?> is not answering:</strong> <?= e((string) $msg) ?></div><?php endforeach; ?>

<?php $this->start(); ?><?= $this->partial('containers/_actions') ?><?php $this->end('actions'); ?>
<?= $this->partial('containers/_tabs', ['tab' => 'containers.all']) ?>
<div class="d-flex justify-content-between align-items-center gap-2 mb-3">
    <p class="small nim-muted mb-0">Single containers and the containers of your applications. Ports listen on this computer only unless you approve more.</p>
    <?php if ($canManage): ?><a class="btn btn-sm btn-outline-primary text-nowrap" href="<?= e($this->url('containers.create')) ?>"><i class="bi bi-plus-lg" aria-hidden="true"></i> Create container</a><?php endif; ?>
</div>
<?php if ($showOverview): ?><details class="mb-3" data-nim-overview-toggle><summary class="small">Runtime use, disk and the busiest containers</summary><div class="mt-2" data-nim-overview="<?= e($this->url('containers.overview')) ?>" aria-busy="true"><p class="small nim-muted">Reading what is running…</p></div></details><?php endif; ?>

<?php if ($total > 0): ?>
<form method="get" action="<?= e($this->url('containers.all')) ?>" class="row g-2 mb-3" data-nim-nav-form>
    <div class="col-md-5"><input class="form-control form-control-sm" type="search" name="q" value="<?= e($q) ?>" placeholder="Search by name or image" aria-label="Search containers"></div>
    <div class="col-md-3"><select class="form-select form-select-sm" name="state" aria-label="State"><option value="">Any state</option><?php foreach (['running' => 'Running', 'stopped' => 'Stopped', 'paused' => 'Paused', 'unhealthy' => 'Unhealthy', 'failed' => 'Failed or missing'] as $v => $label): ?><option value="<?= e($v) ?>"<?= $state === $v ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-4 d-flex gap-2"><button class="btn btn-sm btn-outline-secondary">Filter</button><a class="btn btn-sm btn-link" href="<?= e($this->url('containers.all')) ?>">Reset</a></div>
</form>
<?php endif; ?>

<?php if ($total === 0): ?>
    <div class="nim-panel p-4 text-center">
        <div class="fw-semibold mb-1">No containers yet</div>
        <p class="small nim-muted mb-2">A container runs a ready-made program such as a database or a web application in its own space on this server.</p>
        <?php if ($canManage): ?><a class="btn btn-sm btn-primary" href="<?= e($this->url('containers.create')) ?>">Create the first container</a><?php endif; ?>
    </div>
<?php elseif ($rows === []): ?>
    <div class="nim-panel p-4 text-center small nim-muted">No container matches.</div>
<?php else: ?>
<div class="nim-panel p-0"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
    <thead><tr><?php $keep = ['q' => $q, 'state' => $state]; $th = fn (string $key, string $label): string => $this->partial('containers/_th', ['t' => $table, 'route' => 'containers.all', 'keep' => $keep, 'key' => $key, 'label' => $label]); ?>
        <?= $th('name', 'Name') ?><?= $th('app', 'Application') ?><?= $th('image', 'Image') ?><?= $th('state', 'State') ?><th>Ports</th><th>Runtime</th><?= $th('owner', 'Owner') ?><?php if ($canManage): ?><th><span class="visually-hidden">Actions</span></th><?php endif; ?></tr></thead><tbody>
    <?php foreach ($rows as $r): $live = (array) ($r['live'] ?? []); $status = (string) $r['status']; ?>
        <tr>
            <td><a href="<?= e(isset($r['app_id']) ? $this->url('containers.compose.show', ['id' => (string) $r['app_id']]) : $this->url('containers.show', ['id' => (string) $r['id']])) ?>" class="fw-semibold"><?= e((string) $r['name']) ?></a></td>
            <td class="small"><?php if (isset($r['app_id'])): ?><a href="<?= e($this->url('containers.compose.show', ['id' => (string) $r['app_id']])) ?>"><?= e((string) $r['app']) ?></a><?php else: ?><span class="nim-muted">Single container</span><?php endif; ?></td>
            <td class="small font-monospace"><?= e((string) ($live['image'] ?? $r['image'])) ?></td>
            <td>
                <?php if ($status === 'ready'): $st = (string) ($live['state'] ?? 'unknown'); ?>
                    <span class="badge text-bg-<?= $st === 'running' ? 'success' : ($st === 'paused' ? 'warning' : 'secondary') ?>"><?= e($st) ?></span>
                    <?php if (($live['health'] ?? '') !== ''): ?><span class="small nim-muted"><?= e((string) $live['health']) ?></span><?php endif; ?>
                <?php else: ?>
                    <span class="badge text-bg-<?= e($badge[$status] ?? 'secondary') ?>"><?= e($status === 'missing' ? 'not found' : $status) ?></span>
                <?php endif; ?>
            </td>
            <td class="small font-monospace"><?php foreach ((array) ($live['ports'] ?? []) as $p): $p = (array) $p; ?><div><?= e((string) ($p['host_ip'] ?? '')) ?>:<?= (int) ($p['host_port'] ?? 0) ?> → <?= (int) ($p['container_port'] ?? 0) ?></div><?php endforeach; ?><?php foreach ((array) ($live['port_lines'] ?? []) as $line): ?><div><?= e((string) $line) ?></div><?php endforeach; ?></td>
            <td class="small"><?= e(ucfirst((string) $r['runtime'])) ?></td>
            <td class="small"><?= e((string) ($r['owner_name'] ?? '')) ?></td>
            <?php if ($canManage): ?><td class="text-end"><a class="btn btn-sm btn-outline-danger" href="<?= e(isset($r['app_id']) ? $this->url('containers.compose.show', ['id' => (string) $r['app_id']]) . '#remove-app' : $this->url('containers.show', ['id' => (string) $r['id']]) . '#remove-container') ?>" aria-label="<?= e('Remove ' . (isset($r['app_id']) ? 'the application of ' : '') . $r['name']) ?>"><?= isset($r['app_id']) ? 'Remove app…' : 'Remove…' ?></a></td><?php endif; ?>
        </tr>
    <?php endforeach; ?></tbody></table></div></div>
<?php endif; ?>

<?= $this->partial('containers/_pager', ['t' => $table, 'route' => 'containers.all', 'keep' => ['q' => $q, 'state' => $state], 'noun' => 'containers']) ?>
