<?php
/**
 * Containers → accounts.
 *
 * @var \NimVor\View\View $this
 * @var array<int, array{name: string, plan: array<string, mixed>|null, used: array<string, int>, apps: list<array<string, mixed>>}> $accounts
 * @var list<array<string, mixed>> $targets
 * @var array<int, array<string, mixed>> $latest newest sample by application
 */
$canManage = $this->routeAllowed('containers.accounts.suspend');
$of = static fn (int $used, ?array $plan, string $column): string => $used . ' of ' . ($plan === null || (int) ($plan[$column] ?? 0) <= 0 ? '—' : (string) (int) $plan[$column]);
?>
<?php $this->start(); ?>Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>Accounts<?php $this->end('title'); ?>

<p class="small nim-muted">What hosting accounts run in containers, against what their plans allocate.</p>

<?php if ($accounts === []): ?>
    <div class="nim-panel p-4 text-center"><div class="fw-semibold mb-1">No account runs an application</div>
        <p class="small nim-muted mb-0">Applications that hosting accounts deploy appear here.</p></div>
<?php endif; ?>

<?php foreach ($accounts as $a): $used = $a['used']; $plan = $a['plan']; ?>
<div class="nim-panel p-3 mb-3">
    <div class="d-flex flex-wrap justify-content-between gap-2 mb-2">
        <div class="fw-semibold"><i class="bi bi-person me-1" aria-hidden="true"></i><?= e($a['name']) ?> <span class="small nim-muted fw-normal"><?= e((string) ($plan['name'] ?? 'no plan')) ?></span></div>
        <div class="small nim-muted">Containers <?= e($of($used['containers'], $plan, 'max_containers')) ?> · memory <?= e($of($used['memory_mb'], $plan, 'container_memory_mb')) ?> MB · CPU <?= (int) $used['cpu_percent'] ?>%</div>
    </div>
    <div class="table-responsive"><table class="table table-sm align-middle small mb-0"><thead><tr><th>Application</th><th>Containers</th><th>Memory</th><th>Using now</th><th>State</th><th></th></tr></thead><tbody>
    <?php foreach ($a['apps'] as $app): $id = (string) $app['id']; $suspended = (int) $app['suspended'] === 1; ?>
        <tr>
            <td><a href="<?= e($this->url('containers.compose.show', ['id' => $id])) ?>" class="fw-semibold"><?= e((string) $app['name']) ?></a> <span class="nim-muted"><?= e((string) $app['template']) ?></span></td>
            <td><?= (int) $app['containers'] ?></td>
            <td><?= (int) $app['memory_mb'] ?> MB</td>
            <td><?php $now = $latest[(int) $app['id']] ?? null; ?><?= $now === null ? '—' : e(round((float) $now['cpu_percent'], 1) . '% CPU · ' . round((int) $now['mem_bytes'] / 1048576) . ' MB') ?></td>
            <td><?php if ($suspended): ?><span class="badge text-bg-warning">suspended<?= $app['suspended_reason'] === 'account' ? ' with the account' : '' ?></span>
                <?php else: ?><span class="badge text-bg-<?= $app['status'] === 'ready' ? 'success' : ($app['status'] === 'failed' ? 'danger' : 'info') ?>"><?= e((string) $app['status']) ?></span><?php endif; ?></td>
            <td class="text-end"><?php if ($canManage): ?><div class="d-flex flex-wrap justify-content-end gap-2">
                <form method="post" action="<?= e($this->url($suspended ? 'containers.accounts.resume' : 'containers.accounts.suspend', ['id' => $id])) ?>" data-nim-busy<?= $suspended ? '' : ' data-nim-confirm="Stop ' . e((string) $app['name']) . ' and keep its owner from starting it?"' ?>><?= $this->csrfField() ?><button class="btn btn-sm <?= $suspended ? 'btn-outline-success' : 'btn-outline-danger' ?>"><?= $suspended ? 'Resume' : 'Suspend' ?></button></form>
                <form method="post" action="<?= e($this->url('containers.accounts.transfer', ['id' => $id])) ?>" class="d-flex gap-1" data-nim-busy data-nim-confirm="Give <?= e((string) $app['name']) ?> and its data to the chosen account?"><?= $this->csrfField() ?>
                    <select class="form-select form-select-sm w-auto" name="owner" aria-label="Transfer <?= e((string) $app['name']) ?> to" required><option value="">Transfer to…</option><?php foreach ($targets as $t): if ((int) $t['id'] === (int) $app['owner_user_id']) { continue; } ?><option value="<?= (int) $t['id'] ?>"><?= e((string) $t['username']) ?></option><?php endforeach; ?></select>
                    <button class="btn btn-sm btn-outline-secondary">Transfer</button></form>
            </div><?php endif; ?></td>
        </tr>
    <?php endforeach; ?></tbody></table></div>
</div>
<?php endforeach; ?>
