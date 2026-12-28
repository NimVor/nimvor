<?php
/**
 * The account's applications on its account page.
 *
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $account
 * @var array{apps: list<array<string, mixed>>, used: array<string, int>, plan: array<string, mixed>|null} $containers
 */
$plan = (array) ($containers['plan'] ?? []);
$used = $containers['used'];
$of = static fn (string $key, string $column) => $used[$key] . ' of ' . ((int) ($plan[$column] ?? 0) > 0 ? (int) $plan[$column] : '—');
$canManage = $this->routeAllowed('containers.accounts.suspend');
?>
<div class="nim-panel p-3 mb-3" id="containers">
    <h2 class="h6">Containers</h2>
    <div class="nim-stats mb-3">
        <div class="nim-stat"><span class="nim-stat-label">Applications</span><span class="nim-stat-value"><?= count($containers['apps']) ?></span></div>
        <div class="nim-stat"><span class="nim-stat-label">Containers</span><span class="nim-stat-value"><?= e($of('containers', 'max_containers')) ?></span></div>
        <div class="nim-stat"><span class="nim-stat-label">Running</span><span class="nim-stat-value"><?= (int) $used['running'] ?></span></div>
        <div class="nim-stat"><span class="nim-stat-label">Memory (MB)</span><span class="nim-stat-value"><?= e($of('memory_mb', 'container_memory_mb')) ?></span></div>
        <div class="nim-stat"><span class="nim-stat-label">CPU (%)</span><span class="nim-stat-value"><?= (int) $used['cpu_percent'] ?></span></div>
    </div>
    <?php if ($containers['apps'] === []): ?><p class="small nim-muted mb-2">No application yet.</p>
    <?php else: ?><div class="table-responsive"><table class="table table-sm small align-middle mb-2"><thead><tr><th>Application</th><th>Containers</th><th>Memory</th><th>State</th><th></th></tr></thead><tbody>
        <?php foreach ($containers['apps'] as $app): $id = (string) $app['id']; $suspended = (int) $app['suspended'] === 1; ?>
        <tr><td><a class="fw-semibold" href="<?= e($this->url('containers.compose.show', ['id' => $id])) ?>"><?= e((string) $app['name']) ?></a> <span class="nim-muted"><?= e((string) $app['template']) ?></span></td>
            <td><?= (int) $app['containers'] ?></td><td><?= (int) $app['memory_mb'] ?> MB</td>
            <td><?= $suspended ? 'Suspended' : e(ucfirst((string) $app['status'])) . ($app['status'] === 'ready' ? ((int) $app['running'] === 1 ? ', running' : ', stopped') : '') ?></td>
            <td class="text-end"><div class="d-flex justify-content-end gap-2">
                <a class="btn btn-sm btn-outline-secondary" href="<?= e($this->url('containers.compose.show', ['id' => $id])) ?>#backups">Backups</a>
                <?php if ($canManage): ?><form method="post" action="<?= e($this->url($suspended ? 'containers.accounts.resume' : 'containers.accounts.suspend', ['id' => $id])) ?>" data-nim-busy<?= $suspended ? '' : ' data-nim-confirm="Stop ' . e((string) $app['name']) . ' and keep its owner from starting it?"' ?>><?= $this->csrfField() ?><input type="hidden" name="back" value="account"><button class="btn btn-sm <?= $suspended ? 'btn-outline-success' : 'btn-outline-danger' ?>"><?= $suspended ? 'Resume' : 'Suspend' ?></button></form><?php endif; ?>
            </div></td></tr>
        <?php endforeach; ?></tbody></table></div><?php endif; ?>
    <?php if ($this->routeAllowed('users.impersonate')): ?>
    <form method="post" action="<?= e($this->url('users.impersonate', ['id' => (int) $account['id']])) ?>" data-nim-noajax><?= $this->csrfField() ?><button class="btn btn-sm btn-outline-primary">Log in as <?= e((string) $account['username']) ?> to deploy an application</button></form>
    <?php endif; ?>
</div>
