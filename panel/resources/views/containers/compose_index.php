<?php
/**
 * Containers → Applications.
 *
 * @var \NimVor\View\View $this
 * @var list<array<string, mixed>> $rows
 * @var string|null $error
 */
$canManage = $this->routeAllowed('containers.compose.store');
$badge = ['ready' => 'success', 'deploying' => 'info', 'failed' => 'danger'];
?>
<?php $this->start(); ?>Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>Applications<?php $this->end('title'); ?>

<?php if (!empty($error)): ?><div class="alert alert-warning small"><?= e((string) $error) ?></div><?php endif; ?>
<div class="d-flex justify-content-between align-items-center mb-3">
    <p class="small nim-muted mb-0">Docker Compose applications: several containers described by one file and deployed together. Needs Docker with its compose plugin.</p>
    <?php if ($canManage): ?><a class="btn btn-sm btn-primary" href="<?= e($this->url('containers.compose.new')) ?>"><i class="bi bi-plus-lg" aria-hidden="true"></i> New application</a><?php endif; ?>
</div>

<?php if ($rows === []): ?>
    <div class="nim-panel p-4 text-center"><div class="fw-semibold mb-1">No applications yet</div>
        <p class="small nim-muted mb-2">Paste a compose file for a stack such as an application with its database. NimVor checks it, refuses options that would give a container access to the server, and deploys it.</p>
        <?php if ($canManage): ?><a class="btn btn-sm btn-primary" href="<?= e($this->url('containers.compose.new')) ?>">Create the first application</a><?php endif; ?></div>
<?php else: ?>
<div class="nim-panel p-0"><div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Application</th><th>State</th><th>Services</th><th>Owner</th></tr></thead><tbody>
<?php foreach ($rows as $r): $live = (array) ($r['live'] ?? []); $st = (string) $r['status']; ?>
    <tr><td><a class="fw-semibold" href="<?= e($this->url('containers.compose.show', ['id' => (string) $r['id']])) ?>"><?= e((string) $r['name']) ?></a></td>
        <td><?php if ($st === 'ready' && $live !== []): $run = (int) ($live['running'] ?? 0); $tot = (int) ($live['total'] ?? 0); ?>
            <span class="badge text-bg-<?= $tot > 0 && $run === $tot ? 'success' : ($run > 0 ? 'warning' : 'secondary') ?>"><?= $run ?>/<?= $tot ?> running</span>
            <?php else: ?><span class="badge text-bg-<?= e($badge[$st] ?? 'secondary') ?>"><?= e($st) ?></span><?php endif; ?></td>
        <td class="small"><?= e(implode(', ', array_map(static fn ($s): string => (string) ((array) $s)['name'], (array) ($live['services'] ?? [])))) ?></td>
        <td class="small"><?= e((string) ($r['owner_name'] ?? '')) ?></td></tr>
<?php endforeach; ?></tbody></table></div></div>
<?php endif; ?>
