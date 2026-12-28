<?php
/**
 * Containers → Images.
 *
 * @var \NimVor\View\View $this
 * @var list<array<string, mixed>> $runtimes runtimes that answer
 * @var string|null $runtime the one shown
 * @var list<array<string, mixed>> $images image.list → images
 * @var list<array<string, mixed>>|null $results registry search results (null = no search)
 * @var string $term
 * @var \NimVor\Agent\AgentException|null $agentError
 * @var string|null $error
 */
$canManage = $this->routeAllowed('containers.images.pull');
?>
<?php $this->start(); ?>Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>Images<?php $this->end('title'); ?>
<?php $this->start(); ?><?= $this->partial('containers/_actions') ?><?php $this->end('actions'); ?>
<?= $this->partial('containers/_tabs', ['tab' => 'containers.images']) ?>

<?php if ($agentError !== null): ?><?= $this->partial('partials/agent_error', ['error' => $agentError]) ?><?php return; endif; ?>
<?php if ($runtime === null): ?>
    <div class="alert alert-warning small">No container runtime is installed and answering. <a href="<?= e($this->url('containers.runtime')) ?>">Install or start Docker or Podman</a> first.</div>
<?php return; endif; ?>
<?php if (!empty($error)): ?><div class="alert alert-danger small" role="alert"><?= e((string) $error) ?></div><?php endif; ?>

<div class="row g-3 mb-3">
    <div class="col-lg-6"><div class="nim-panel h-100 p-3">
        <div class="fw-semibold mb-2"><i class="bi bi-cloud-download me-1" aria-hidden="true"></i>Download an image</div>
        <?php if ($canManage): ?>
        <form method="post" action="<?= e($this->url('containers.images.pull')) ?>" data-nim-busy class="d-flex flex-wrap gap-2"><?= $this->csrfField() ?>
            <select class="form-select form-select-sm w-auto" name="runtime" aria-label="Runtime"><?php foreach ($runtimes as $r): ?><option value="<?= e((string) $r['engine']) ?>"<?= $runtime === $r['engine'] ? ' selected' : '' ?>><?= e((string) $r['name']) ?></option><?php endforeach; ?></select>
            <input class="form-control form-control-sm font-monospace flex-grow-1" name="image" id="pull-image" placeholder="nginx:1.27" required aria-label="Image and tag" autocomplete="off">
            <button class="btn btn-sm btn-primary">Download</button>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#nim-image-picker">Browse…</button>
        </form>
        <p class="small nim-muted mt-2 mb-0">Downloading changes nothing that is running: a container keeps its image until it is created again. Images that need a login are not supported yet.</p>
        <?php else: ?><p class="small nim-muted mb-0">You can look at the images but not change them.</p><?php endif; ?>
    </div></div>
    <div class="col-lg-6"><div class="nim-panel h-100 p-3">
        <div class="fw-semibold mb-2"><i class="bi bi-search me-1" aria-hidden="true"></i>Search the registry</div>
        <form method="get" action="<?= e($this->url('containers.images')) ?>" class="d-flex gap-2"><input type="hidden" name="runtime" value="<?= e((string) $runtime) ?>">
            <input class="form-control form-control-sm" name="q" value="<?= e($term) ?>" placeholder="wordpress" aria-label="Search" required><button class="btn btn-sm btn-outline-secondary">Search</button></form>
        <?php if ($results !== null): ?>
            <?php if ($results === []): ?><p class="small nim-muted mt-2 mb-0">Nothing found for “<?= e($term) ?>”.</p>
            <?php else: ?><div class="table-responsive mt-2"><table class="table table-sm small align-middle mb-0"><tbody>
                <?php foreach ($results as $s): $s = (array) $s; ?>
                <tr><td class="font-monospace"><?= e((string) $s['name']) ?><?= !empty($s['official']) ? ' <span class="badge text-bg-primary">official</span>' : '' ?><div class="nim-muted"><?= e((string) ($s['description'] ?? '')) ?></div></td><td class="text-nowrap"><?= (int) ($s['stars'] ?? 0) ?> ★</td>
                <td><?php if ($canManage): ?><form method="post" action="<?= e($this->url('containers.images.pull')) ?>" data-nim-busy><?= $this->csrfField() ?><input type="hidden" name="runtime" value="<?= e((string) $runtime) ?>"><input type="hidden" name="image" value="<?= e((string) $s['name']) ?>"><button class="btn btn-sm btn-outline-primary">Download</button></form><?php endif; ?></td></tr>
                <?php endforeach; ?></tbody></table></div>
                <p class="small nim-muted mt-1 mb-0">Anyone can publish an image. Prefer official ones and check who made the others.</p>
            <?php endif; ?>
        <?php endif; ?>
    </div></div>
</div>

<div class="nim-panel p-0">
    <div class="d-flex justify-content-between align-items-center p-3 pb-2">
        <div class="fw-semibold"><i class="bi bi-layers me-1" aria-hidden="true"></i>On this server (<?= e(ucfirst((string) $runtime)) ?>)</div>
        <?php if ($canManage && $images !== []): ?>
        <form method="post" action="<?= e($this->url('containers.images.prune')) ?>" data-nim-busy data-nim-confirm="Remove images that have no name and no container? Named images are kept."><?= $this->csrfField() ?><input type="hidden" name="runtime" value="<?= e((string) $runtime) ?>"><button class="btn btn-sm btn-outline-secondary">Clean up unnamed images</button></form>
        <?php endif; ?>
    </div>
    <?php if ($images === []): ?>
        <p class="small nim-muted px-3 pb-3 mb-0">No images yet. Download one above, or create a container and its image is downloaded for you.</p>
    <?php else: ?>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0"><?php $keep = ['runtime' => (string) $runtime]; $th = fn (string $key, string $label): string => isset($table) ? $this->partial('containers/_th', ['t' => $table, 'route' => 'containers.images', 'keep' => $keep, 'key' => $key, 'label' => $label]) : '<th>' . e($label) . '</th>'; ?><thead><tr><?= $th('name', 'Image') ?><th>ID</th><?= $th('size', 'Size') ?><?= $th('created', 'Created') ?><th>Used by</th><th></th></tr></thead><tbody>
    <?php foreach ($images as $im): $im = (array) $im; $tags = (array) ($im['tags'] ?? []); $used = (array) ($im['used_by'] ?? []); $ref = (string) ($tags[0] ?? $im['id']); ?>
        <tr>
            <td class="font-monospace small"><?php foreach ($tags as $t): ?><div><?= e((string) $t) ?></div><?php endforeach; ?><?= $tags === [] ? '<span class="nim-muted">no name</span>' : '' ?></td>
            <td class="font-monospace small"><?= e((string) $im['id']) ?></td>
            <td class="small text-nowrap"><?= e((string) ($im['size_mb'] ?? 0)) ?> MB</td>
            <td class="small text-nowrap"><?= e(substr(str_replace('T', ' ', (string) ($im['created'] ?? '')), 0, 16)) ?></td>
            <td class="small"><?= $used === [] ? '<span class="nim-muted">no NimVor container</span>' : e(implode(', ', array_map('strval', $used))) ?></td>
            <td class="text-end"><?php if ($canManage && $used === []): ?>
                <form method="post" action="<?= e($this->url('containers.images.remove')) ?>" data-nim-busy data-nim-confirm="Remove the image <?= e($ref) ?>?"><?= $this->csrfField() ?><input type="hidden" name="runtime" value="<?= e((string) $runtime) ?>"><input type="hidden" name="image" value="<?= e($ref) ?>"><button class="btn btn-sm btn-outline-danger">Remove</button></form>
            <?php endif; ?></td>
        </tr>
    <?php endforeach; ?></tbody></table></div>
    <?php endif; ?>
</div>
<?php if (isset($table)): ?><?= $this->partial('containers/_pager', ['t' => $table, 'route' => 'containers.images', 'keep' => ['runtime' => (string) $runtime], 'noun' => 'images']) ?><?php endif; ?>
<?php if ($canManage): ?><?= $this->partial('containers/_image_picker', ['target' => 'pull-image', 'runtimeField' => '', 'runtime' => $runtime]) ?><?php endif; ?>
