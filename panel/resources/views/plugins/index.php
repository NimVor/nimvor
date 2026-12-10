<?php
/** @var \NimVor\View\View $this */
/** @var array<string, array<string, mixed>> $plugins */
/** @var array<string, bool> $fromStore */
/** @var array<string, bool> $needsAuth */
$fromStore ??= [];
$needsAuth ??= [];
?>
<?php $this->start(); ?>Plugins<?php $this->end('title'); ?>
<?php $this->start(); ?>Extend the panel<?php $this->end('subtitle'); ?>
<?php $this->start(); ?><a class="btn btn-sm btn-primary" href="<?= e($this->url('plugins.store')) ?>"><i class="bi bi-bag me-1"></i>Plugin store</a><?php $this->end('actions'); ?>
<div class="alert alert-info small"><i class="bi bi-shield-exclamation me-1"></i>Plugins are PHP code that runs inside the panel with full access to it. Install only plugins you trust: from the <a href="<?= e($this->url('plugins.store')) ?>">plugin store</a> (signed by a publisher this server trusts) or by copying them (as root) to <code><?= e($dir) ?>/&lt;name&gt;/</code>. Plugins cannot be uploaded here. Files must not be writable by group or others.</div>
<div class="card">
    <?php if ($plugins === []): ?>
        <div class="card-body text-body-secondary">No plugins found in <code><?= e($dir) ?></code>.</div>
    <?php else: ?>
        <ul class="list-group list-group-flush">
            <?php foreach ($plugins as $p): $m = $p['manifest']; ?>
                <li class="list-group-item d-flex gap-3 align-items-start">
                    <div class="me-auto">
                        <div class="fw-semibold"><?= e($m['title'] ?? $p['name']) ?> <span class="text-body-secondary small"><?= e($m['version'] ?? '') ?></span>
                            <?= $p['enabled'] ? ($p['error'] === null ? $this->statusBadge('active', 'enabled') : $this->statusBadge('error', 'failed to load')) : $this->statusBadge('inactive', 'disabled') ?>
                            <?= !empty($needsAuth[$p['name']]) ? '<span class="badge text-bg-info">needs authentication</span>' : '' ?></div>
                        <div class="small"><?= e($m['description'] ?? '') ?></div>
                        <div class="small text-body-secondary"><code><?= e($p['name']) ?></code><?= isset($m['author']) ? ' · ' . e($m['author']) : '' ?><?= isset($m['license']) ? ' · ' . e($m['license']) : '' ?></div>
                        <?php if (!empty($m['permissions'])): ?><div class="small text-body-secondary">Permissions: <?= e(implode(', ', array_keys((array) $m['permissions']))) ?></div><?php endif; ?>
                        <?php foreach ($p['problems'] as $pr): ?><div class="small text-danger"><i class="bi bi-x-circle me-1"></i><?= e($pr) ?></div><?php endforeach; ?>
                        <?php if ($p['error'] !== null): ?><div class="small text-danger"><i class="bi bi-bug me-1"></i><?= e($p['error']) ?></div><?php endif; ?>
                    </div>
                    <?php if (!empty($needsAuth[$p['name']]) && !$p['enabled']): ?>
                        <a class="btn btn-sm btn-success" href="<?= e($this->url('plugins.store')) ?>?open=<?= e(rawurlencode($p['name'])) ?>"><i class="bi bi-key me-1"></i>Authenticate</a>
                    <?php else: ?>
                    <form method="post" action="<?= e($this->url('plugins.toggle', ['name' => $p['name']])) ?>"<?= $p['enabled'] ? '' : ' data-nim-confirm="Enable ' . e($m['title'] ?? $p['name']) . '? It will run as part of the panel."' ?>>
                        <?= $this->csrfField() ?><input type="hidden" name="enabled" value="<?= $p['enabled'] ? '0' : '1' ?>">
                        <button class="btn btn-sm <?= $p['enabled'] ? 'btn-outline-secondary' : 'btn-primary' ?>"<?= !$p['enabled'] && $p['problems'] !== [] ? ' disabled' : '' ?>><?= $p['enabled'] ? 'Disable' : 'Enable' ?></button>
                    </form>
                    <?php endif; ?>
                    <?php if (!empty($fromStore[$p['name']]) && !$p['enabled']): ?>
                        <form method="post" action="<?= e($this->url('plugins.store.remove', ['name' => $p['name']])) ?>" data-nim-confirm="Remove <?= e($m['title'] ?? $p['name']) ?>? Its files are deleted from this server.">
                            <?= $this->csrfField() ?><button class="btn btn-sm btn-outline-danger">Remove</button>
                        </form>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</div>
<p class="small text-body-secondary mt-3">Writing a plugin: see <code>docs/plugins/README.md</code> and the example in <code>plugins/example-status</code>.</p>
