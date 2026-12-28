<?php
/**
 * The account's applications on its account page.
 *
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $account
 * @var array{apps: list<array<string, mixed>>, used: array<string, int>, plan: array<string, mixed>|null, offered?: array<string, array<string, mixed>>} $containers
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
        <div class="nim-stat"><span class="nim-stat-label">Backups (MB)</span><span class="nim-stat-value" data-nim-fragment="<?= e($this->url('containers.accounts.backup_usage', ['id' => (int) $account['id']])) ?>">…</span></div>
    </div>
    <?php if ($containers['apps'] === []): ?><p class="small nim-muted mb-2">No application yet.</p>
    <?php else: ?><div class="table-responsive"><table class="table table-sm small align-middle mb-2"><thead><tr><th>Application</th><th>Containers</th><th>Memory</th><th>State</th><th></th></tr></thead><tbody>
        <?php foreach ($containers['apps'] as $app): $id = (string) $app['id']; $suspended = (int) $app['suspended'] === 1; ?>
        <tr><td><a class="fw-semibold" href="<?= e($this->url('containers.compose.show', ['id' => $id])) ?>"><?= e((string) $app['name']) ?></a> <span class="nim-muted"><?= e((string) $app['template']) ?></span></td>
            <td><?= (int) $app['containers'] ?></td><td><?= (int) $app['memory_mb'] ?> MB</td>
            <td><?= $suspended ? 'Suspended' : e(ucfirst((string) $app['status'])) . ($app['status'] === 'ready' ? ((int) $app['running'] === 1 ? ', running' : ', stopped') : '') ?></td>
            <td class="text-end"><div class="d-flex justify-content-end gap-2">
                <a class="btn btn-sm btn-outline-secondary" href="<?= e($this->url('containers.compose.show', ['id' => $id])) ?>#backups">Backups</a>
                <?php if ($canManage && !$suspended && (int) $app['deployed'] === 1): $n = max(1, (int) $app['containers']); ob_start(); ?>
                <form method="post" action="<?= e($this->url('containers.accounts.resources', ['id' => $id])) ?>" data-nim-busy class="row g-2 align-items-end"><?= $this->csrfField() ?><input type="hidden" name="back" value="account">
                    <p class="small nim-muted mb-0"><?= $n === 1 ? 'For its container' : 'For each of its ' . $n . ' containers' ?>, within the account's plan. The application restarts.</p>
                    <div class="col-4"><label class="form-label small" for="cpu-<?= e($id) ?>">CPU (%)</label><input class="form-control form-control-sm" type="number" id="cpu-<?= e($id) ?>" name="cpu_percent" min="1" max="6400" value="<?= intdiv((int) $app['cpu_percent'], $n) ?>"></div>
                    <div class="col-4"><label class="form-label small" for="mem-<?= e($id) ?>">Memory (MB)</label><input class="form-control form-control-sm" type="number" id="mem-<?= e($id) ?>" name="memory_mb" min="<?= (int) (($containers['offered'][$app['template']]['memory_mb'] ?? 6) / $n) ?>" max="262144" value="<?= intdiv((int) $app['memory_mb'], $n) ?>"></div>
                    <div class="col-auto"><button class="btn btn-sm btn-primary">Apply limits</button></div>
                </form>
                <?= $this->partial('containers/_modal', ['id' => 'm-res-' . $id, 'title' => 'Limits of ' . $app['name'], 'button' => 'Limits', 'icon' => 'sliders', 'style' => 'btn-outline-secondary', 'body' => (string) ob_get_clean()]) ?>
                <?php endif; ?>
                <?php if ($canManage): ?><form method="post" action="<?= e($this->url($suspended ? 'containers.accounts.resume' : 'containers.accounts.suspend', ['id' => $id])) ?>" data-nim-busy<?= $suspended ? '' : ' data-nim-confirm="Stop ' . e((string) $app['name']) . ' and keep its owner from starting it?"' ?>><?= $this->csrfField() ?><input type="hidden" name="back" value="account"><button class="btn btn-sm <?= $suspended ? 'btn-outline-success' : 'btn-outline-danger' ?>"><?= $suspended ? 'Resume' : 'Suspend' ?></button></form><?php endif; ?>
            </div></td></tr>
        <?php endforeach; ?></tbody></table></div><?php endif; ?>
    <div class="d-flex flex-wrap gap-2">
    <?php if (($containers['offered'] ?? []) !== [] && $this->routeAllowed('containers.accounts.deploy_form')): ?>
    <div class="dropdown"><button type="button" class="btn btn-sm btn-primary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">Deploy for <?= e((string) $account['username']) ?></button>
        <ul class="dropdown-menu"><?php foreach ($containers['offered'] as $slug => $t): ?><li><a class="dropdown-item" href="<?= e($this->url('containers.accounts.deploy_form', ['id' => (int) $account['id'], 'slug' => (string) $slug])) ?>"><?= e((string) $t['title']) ?></a></li><?php endforeach; ?></ul></div>
    <?php endif; ?>
    <?php if ($this->routeAllowed('users.impersonate')): ?>
    <form method="post" action="<?= e($this->url('users.impersonate', ['id' => (int) $account['id']])) ?>" data-nim-noajax><?= $this->csrfField() ?><button class="btn btn-sm btn-outline-primary">Log in as <?= e((string) $account['username']) ?></button></form>
    <?php endif; ?>
    </div>
</div>
