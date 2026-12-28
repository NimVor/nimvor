<?php
/**
 * Containers → history: the jobs NimVor started and the audit trail of the container features.
 *
 * @var \NimVor\View\View $this
 * @var list<array<string, mixed>> $jobs
 * @var list<array<string, mixed>> $events
 * @var int $total
 * @var int $page
 * @var int $pages
 * @var string $result
 */
$badge = ['succeeded' => 'success', 'failed' => 'danger', 'running' => 'info', 'queued' => 'secondary'];
$res = ['success' => 'success', 'failure' => 'danger', 'denied' => 'warning'];
$q = $result !== '' ? ['result' => $result] : [];
?>
<?php $this->start(); ?>Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>History<?php $this->end('title'); ?>
<?php $this->start(); ?><?= $this->partial('containers/_actions') ?><?php $this->end('actions'); ?>
<?= $this->partial('containers/_tabs', ['tab' => 'containers.history']) ?>

<p class="small"><a href="<?= e($this->url('containers')) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> All containers</a></p>

<div class="nim-panel p-0 mb-3">
    <div class="p-3 pb-2 fw-semibold"><i class="bi bi-hourglass-split me-1" aria-hidden="true"></i>Deployments and long tasks</div>
    <?php if ($jobs === []): ?><p class="small nim-muted px-3 pb-3 mb-0">Nothing has been started yet. Creating, recreating, downloading images, deploying applications and backing up volumes appear here with their log.</p>
    <?php else: ?><div class="table-responsive"><table class="table table-sm align-middle mb-0">
        <thead><tr><th>When (UTC)</th><th>Task</th><th>Target</th><th>By</th><th>Result</th><th></th></tr></thead><tbody>
        <?php foreach ($jobs as $j): $st = (string) ($j['status'] ?? ''); ?>
            <tr>
                <td class="small text-nowrap"><?= e(str_replace('T', ' ', substr((string) $j['created_at'], 0, 19))) ?></td>
                <td class="small"><?= e((string) $j['kind']) ?></td>
                <td class="small font-monospace"><?= e((string) $j['target_type']) ?>: <?= e((string) $j['target_id']) ?></td>
                <td class="small"><?= e((string) ($j['username'] ?? '')) ?></td>
                <td><span class="badge text-bg-<?= e($badge[$st] ?? 'secondary') ?>"><?= e($st !== '' ? $st : 'started') ?></span></td>
                <td class="text-end"><a href="#" class="small" data-nim-job-open="<?= e((string) $j['job_id']) ?>">Log</a></td>
            </tr>
        <?php endforeach; ?></tbody></table></div><?php endif; ?>
</div>

<div class="nim-panel p-0">
    <div class="d-flex justify-content-between align-items-center p-3 pb-2">
        <div class="fw-semibold"><i class="bi bi-list-check me-1" aria-hidden="true"></i>Actions recorded <span class="small nim-muted fw-normal">(<?= (int) $total ?>)</span></div>
        <form method="get" action="<?= e($this->url('containers.history')) ?>" class="d-flex gap-2"><select class="form-select form-select-sm" name="result" aria-label="Result">
            <option value="">Any result</option><?php foreach (['success', 'failure', 'denied'] as $r): ?><option value="<?= e($r) ?>"<?= $result === $r ? ' selected' : '' ?>><?= e(ucfirst($r)) ?></option><?php endforeach; ?></select>
            <button class="btn btn-sm btn-outline-secondary">Filter</button></form>
    </div>
    <?php if ($events === []): ?><p class="small nim-muted px-3 pb-3 mb-0">No actions recorded.</p>
    <?php else: ?><div class="table-responsive"><table class="table table-sm align-middle mb-0">
        <thead><tr><th>When (UTC)</th><th>User</th><th>Action</th><th>Target</th><th>Result</th></tr></thead><tbody>
        <?php foreach ($events as $ev): ?>
            <tr>
                <td class="small text-nowrap"><?= e(str_replace('T', ' ', substr((string) $ev['created_at'], 0, 19))) ?></td>
                <td class="small"><?= e((string) ($ev['username'] ?? '')) ?></td>
                <td class="small font-monospace"><?= e((string) $ev['action']) ?></td>
                <td class="small font-monospace"><?= e((string) ($ev['target_id'] ?? '')) ?></td>
                <td><span class="badge text-bg-<?= e($res[(string) $ev['result']] ?? 'secondary') ?>"><?= e((string) $ev['result']) ?></span></td>
            </tr>
        <?php endforeach; ?></tbody></table></div><?php endif; ?>
    <?php if ($pages > 1): ?>
        <nav class="p-3" aria-label="History pages"><ul class="pagination pagination-sm mb-0">
            <li class="page-item<?= $page <= 1 ? ' disabled' : '' ?>"><a class="page-link" href="<?= e($this->url('containers.history', [], $q + ['page' => $page - 1])) ?>">Previous</a></li>
            <li class="page-item disabled"><span class="page-link">Page <?= (int) $page ?> of <?= (int) $pages ?></span></li>
            <li class="page-item<?= $page >= $pages ? ' disabled' : '' ?>"><a class="page-link" href="<?= e($this->url('containers.history', [], $q + ['page' => $page + 1])) ?>">Next</a></li>
        </ul></nav>
    <?php endif; ?>
</div>
