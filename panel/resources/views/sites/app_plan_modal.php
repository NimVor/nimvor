<?php
/**
 * The dry run of an installation, as a window.
 *
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $site
 * @var array<string, mixed> $plan
 * @var string $app
 * @var string $title
 */
?>
<div class="modal-header">
    <h2 class="modal-title h5" id="nim-app-modal-title">What installing <?= e($title) ?> would do <?php if (($plan['status'] ?? '') === 'testing'): ?><span class="badge text-bg-warning">Testing</span><?php endif; ?></h2>
    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<div class="modal-body">
    <p class="small text-body-secondary">This is a preview. Nothing has been changed on <strong><?= e($site['domain']) ?></strong>.</p>
    <?php if (!empty($plan['ok'])): ?>
        <div class="alert alert-success small"><i class="bi bi-check-circle me-1"></i>Everything this installation needs is in place.</div>
    <?php else: ?>
        <div class="alert alert-warning small"><strong>It cannot be installed yet:</strong>
            <ul class="mb-0 mt-1"><?php foreach ((array) ($plan['conflicts'] ?? []) as $c): ?><li><?= e((string) $c) ?></li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>
    <div class="row g-3">
        <div class="col-md-6">
            <div class="card h-100">
                <div class="card-header">Requirements</div>
                <ul class="list-group list-group-flush">
                    <?php foreach ((array) ($plan['checks'] ?? []) as $c): ?>
                        <li class="list-group-item d-flex gap-2">
                            <i class="bi bi-<?= !empty($c['ok']) ? 'check-circle-fill text-success' : 'x-circle-fill text-danger' ?>" aria-hidden="true"></i>
                            <span><?= e((string) $c['name']) ?><?php if (empty($c['ok']) && !empty($c['detail'])): ?><div class="small text-body-secondary"><?= e((string) $c['detail']) ?></div><?php endif; ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <div class="card-footer small text-body-secondary">Disk space: <?= (int) ($plan['disk_needed_mb'] ?? 0) ?> MB needed<?= !empty($plan['disk_free_mb']) ? ', ' . (int) $plan['disk_free_mb'] . ' MB free' : '' ?>.</div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="card h-100">
                <div class="card-header">Changes that would be made</div>
                <ol class="list-group list-group-numbered list-group-flush">
                    <?php foreach ((array) ($plan['steps'] ?? []) as $s): ?>
                        <li class="list-group-item"><span class="fw-medium"><?= e((string) $s['action']) ?></span> — <?= e((string) $s['detail']) ?></li>
                    <?php endforeach; ?>
                </ol>
            </div>
        </div>
    </div>
</div>
<div class="modal-footer">
    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
    <button type="button" class="btn btn-primary" data-app-install="<?= e($app) ?>"<?= empty($plan['ok']) ? ' disabled' : '' ?>><i class="bi bi-download me-1"></i>Install</button>
</div>
