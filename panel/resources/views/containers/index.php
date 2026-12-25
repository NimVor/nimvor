<?php
/**
 * Containers → list.
 *
 * @var \NimVor\View\View $this
 * @var list<array<string, mixed>> $rows containers with the runtime's live state under "live"
 * @var array<string, string> $errors runtime => why the runtime did not answer
 */
$canManage = $this->routeAllowed('containers.store');
$badge = ['ready' => 'success', 'creating' => 'info', 'failed' => 'danger', 'missing' => 'warning'];
?>
<?php $this->start(); ?>Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>Containers<?php $this->end('title'); ?>

<?php foreach ($errors as $rt => $msg): ?><div class="alert alert-warning small"><strong><?= e(ucfirst((string) $rt)) ?> is not answering:</strong> <?= e((string) $msg) ?></div><?php endforeach; ?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <p class="small nim-muted mb-0">Containers created through NimVor. Ports listen on this computer only unless you approve more.</p>
    <?php if ($canManage): ?><a class="btn btn-sm btn-primary" href="<?= e($this->url('containers.create')) ?>"><i class="bi bi-plus-lg" aria-hidden="true"></i> Create container</a><?php endif; ?>
</div>

<?php if ($rows === []): ?>
    <div class="nim-panel p-4 text-center">
        <div class="fw-semibold mb-1">No containers yet</div>
        <p class="small nim-muted mb-2">A container runs a ready-made program such as a database or a web application in its own space on this server.</p>
        <?php if ($canManage): ?><a class="btn btn-sm btn-primary" href="<?= e($this->url('containers.create')) ?>">Create the first container</a><?php endif; ?>
    </div>
<?php else: ?>
<div class="nim-panel p-0"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
    <thead><tr><th>Name</th><th>Image</th><th>State</th><th>Ports</th><th>Runtime</th><th>Owner</th></tr></thead><tbody>
    <?php foreach ($rows as $r): $live = (array) ($r['live'] ?? []); $status = (string) $r['status']; ?>
        <tr>
            <td><a href="<?= e($this->url('containers.show', ['id' => (string) $r['id']])) ?>" class="fw-semibold"><?= e((string) $r['name']) ?></a></td>
            <td class="small font-monospace"><?= e((string) ($live['image'] ?? $r['image'])) ?></td>
            <td>
                <?php if ($status === 'ready'): $st = (string) ($live['state'] ?? 'unknown'); ?>
                    <span class="badge text-bg-<?= $st === 'running' ? 'success' : ($st === 'paused' ? 'warning' : 'secondary') ?>"><?= e($st) ?></span>
                    <?php if (($live['health'] ?? '') !== ''): ?><span class="small nim-muted"><?= e((string) $live['health']) ?></span><?php endif; ?>
                <?php else: ?>
                    <span class="badge text-bg-<?= e($badge[$status] ?? 'secondary') ?>"><?= e($status === 'missing' ? 'not found' : $status) ?></span>
                <?php endif; ?>
            </td>
            <td class="small font-monospace"><?php foreach ((array) ($live['ports'] ?? []) as $p): $p = (array) $p; ?><div><?= e((string) ($p['host_ip'] ?? '')) ?>:<?= (int) ($p['host_port'] ?? 0) ?> → <?= (int) ($p['container_port'] ?? 0) ?></div><?php endforeach; ?></td>
            <td class="small"><?= e(ucfirst((string) $r['runtime'])) ?></td>
            <td class="small"><?= e((string) ($r['owner_name'] ?? '')) ?></td>
        </tr>
    <?php endforeach; ?></tbody></table></div></div>
<?php endif; ?>
