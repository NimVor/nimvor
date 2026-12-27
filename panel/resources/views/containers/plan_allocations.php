<?php
/**
 * Containers → what each hosting plan allocates to containers.
 *
 * @var \NimVor\View\View $this
 * @var list<array<string, mixed>> $plans
 * @var list<array<string, mixed>> $templates those that may be offered
 * @var array<string, array<string, mixed>> $policies
 * @var bool $stopOverStorage
 */
?>
<?php $this->start(); ?>Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>Plan allocations<?php $this->end('title'); ?>

<p class="small nim-muted">For containers, <strong>0 means none</strong>: a plan gives containers only when it allows at least one and allocates memory. Running, CPU, storage and domain limits of 0 add no further cap. Backup space of 0 means no backups. Storage is measured when an application is deployed: it blocks new ones, it cannot stop an application from writing. A reseller's plan also bounds their customers together.</p>

<form method="post" action="<?= e($this->url('containers.enforcement')) ?>" class="nim-panel p-3 mb-3" data-nim-busy><?= $this->csrfField() ?>
    <div class="fw-semibold mb-1">When an account is over its storage</div>
    <p class="small nim-muted mb-2">Owners are told at 70, 85, 95 and 100%. Volumes are measured once a day. Nothing is ever deleted.</p>
    <div class="form-check"><input class="form-check-input" type="checkbox" name="stop_over_storage" value="1" id="stop-over"<?= $stopOverStorage ? ' checked' : '' ?>><label class="form-check-label small" for="stop-over">Also stop its applications and keep them stopped (they cannot then be used to delete data: the account removes an application, or you raise the plan)</label></div>
    <button class="btn btn-sm btn-outline-primary mt-2">Save</button>
</form>

<?php if ($plans === []): ?><div class="nim-panel p-4 text-center small nim-muted">No hosting plan exists yet.</div><?php endif; ?>
<?php foreach ($plans as $p): $id = (int) $p['id']; ?>
<form method="post" action="<?= e($this->url('containers.plans.save', ['id' => (string) $id])) ?>" class="nim-panel p-3 mb-3" data-nim-busy><?= $this->csrfField() ?>
    <div class="fw-semibold mb-2"><?= e((string) $p['name']) ?><?php if (($p['owner_name'] ?? '') !== null && $p['owner_name'] !== ''): ?> <span class="small nim-muted fw-normal">reseller <?= e((string) $p['owner_name']) ?></span><?php endif; ?></div>
    <div class="row g-2">
        <?php foreach (['max_containers' => 'Containers', 'max_running_containers' => 'Running at once', 'container_cpu_percent' => 'CPU (%)', 'container_memory_mb' => 'Memory (MB)', 'container_storage_mb' => 'Storage (MB)', 'max_container_domains' => 'Domains', 'container_backup_mb' => 'Backup space (MB)'] as $k => $label): ?>
            <div class="col-6 col-md-3"><label class="form-label small" for="p<?= $id ?>-<?= e($k) ?>"><?= e($label) ?></label><input class="form-control form-control-sm" type="number" min="0" id="p<?= $id ?>-<?= e($k) ?>" name="<?= e($k) ?>" value="<?= (int) $p[$k] ?>"></div>
        <?php endforeach; ?>
    </div>
    <div class="form-check mt-2"><input class="form-check-input" type="checkbox" name="container_updates" value="1" id="p<?= $id ?>-upd"<?= (int) $p['container_updates'] === 1 ? ' checked' : '' ?>><label class="form-check-label small" for="p<?= $id ?>-upd">Accounts may update their applications to approved versions</label></div>
    <fieldset class="mt-2"><legend class="small fw-semibold mb-1">Applications (none ticked = every offered one)</legend>
        <div class="d-flex flex-wrap gap-3">
        <?php foreach ($templates as $t): $slug = (string) $t['slug']; $offered = (int) ($policies[$slug]['customer_enabled'] ?? 0) === 1; ?>
            <div class="form-check"><input class="form-check-input" type="checkbox" name="apps[]" value="<?= e($slug) ?>" id="p<?= $id ?>-a-<?= e($slug) ?>"<?= in_array($slug, $p['apps'], true) ? ' checked' : '' ?>><label class="form-check-label small<?= $offered ? '' : ' nim-muted' ?>" for="p<?= $id ?>-a-<?= e($slug) ?>"><?= e((string) $t['title']) ?><?= $offered ? '' : ' (not offered)' ?></label></div>
        <?php endforeach; ?>
        </div></fieldset>
    <button class="btn btn-sm btn-outline-primary mt-2">Save</button>
</form>
<?php endforeach; ?>
