<?php
/**
 * Containers → settings of one catalog application.
 *
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $t
 * @var array<string, mixed> $p
 * @var array<string, string> $errors
 * @var ?string $newer
 */
use NimVor\Services\ContainerTemplateCatalog as Catalog;

$slug = (string) $t['slug'];
$never = Catalog::NOT_FOR_ACCOUNTS[$slug] ?? null;
$note = Catalog::ACCOUNT_NOTES[$slug] ?? null;
$v = static fn (string $k, string $d = ''): string => (string) ($p[$k] ?? $d);
$field = static function (string $k, string $label, string $help, string $value, string $type = 'text') use ($errors): void { ?>
    <div class="col-md-6"><label class="form-label small" for="c-<?= e($k) ?>"><?= e($label) ?></label>
        <input class="form-control form-control-sm<?= isset($errors[$k]) ? ' is-invalid' : '' ?>" id="c-<?= e($k) ?>" name="<?= e($k) ?>" type="<?= e($type) ?>" value="<?= e($value) ?>">
        <?php if (isset($errors[$k])): ?><div class="invalid-feedback d-block"><?= e($errors[$k]) ?></div><?php endif; ?>
        <?php if ($help !== ''): ?><div class="form-text"><?= e($help) ?></div><?php endif; ?></div>
<?php };
?>
<?php $this->start(); ?>Catalog settings<?php $this->end('subtitle'); ?>
<?php $this->start(); ?><?= e((string) $t['title']) ?><?php $this->end('title'); ?>

<p class="small"><a href="<?= e($this->url('containers.catalog')) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> Catalog settings</a></p>
<?php if ($never !== null): ?><div class="alert alert-secondary small">Never offered to hosting accounts. <?= e($never) ?></div><?php endif; ?>
<?php if ($newer !== null): ?><div class="alert alert-info small">The project has released <?= e($newer) ?>. Check that an image with that version exists and try it before you add it to the approved versions. Nothing changes until you do.</div><?php endif; ?>
<?php if ($note !== null): ?><div class="alert alert-warning small"><?= e($note) ?></div><?php endif; ?>

<?php
$compose = (string) $t['compose'];
preg_match_all('/^\s+image:\s*(?:&\w+\s+)?(\S+)/m', $compose, $images);
preg_match_all('/^  ([A-Za-z0-9_.-]+): \{\}\s*$/m', $compose, $volumes);
preg_match_all('/^\s+-\s*"?(127\.0\.0\.1:\S+?)"?\s*$/m', $compose, $ports);
$checks = preg_match_all('/^\s+healthcheck:/m', $compose);
$tabs = ['general' => 'General', 'versions' => 'Versions', 'resources' => 'Resources', 'containers' => 'Containers & storage', 'environment' => 'Environment'];
$bad = ['general' => ['customer_enabled', 'title', 'description'], 'versions' => ['versions'], 'resources' => ['cpu_percent', 'memory_mb']];
$first = 'general';
foreach ($bad as $key => $fields) {
    if (array_intersect($fields, array_keys($errors)) !== []) {
        $first = $key;
        break;
    }
}
$pane = static fn (string $key): string => 'tab-pane fade' . ($key === $first ? ' show active' : '');
?>
<form method="post" action="<?= e($this->url('containers.catalog.save', ['slug' => $slug])) ?>" class="nim-panel p-3" data-nim-busy novalidate><?= $this->csrfField() ?>
    <div data-nim-hash-tabs>
    <div class="nim-subtabs mb-3" role="tablist" aria-label="Template">
        <?php foreach ($tabs as $key => $label): ?><button type="button" class="<?= $key === $first ? 'active' : '' ?>" role="tab" data-bs-toggle="tab" data-bs-target="#cat-<?= e($key) ?>" aria-selected="<?= $key === $first ? 'true' : 'false' ?>"><?= e($label) ?><?php if (array_intersect($bad[$key] ?? [], array_keys($errors)) !== []): ?> <span class="badge text-bg-danger">!</span><?php endif; ?></button><?php endforeach; ?>
    </div>
    <div class="tab-content">
        <div class="<?= $pane('general') ?>" id="cat-general"><div class="row g-3">
            <?php if ($never === null): ?>
            <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" id="c-offer" name="customer_enabled" value="1"<?= $v('customer_enabled') === '1' ? ' checked' : '' ?>><label class="form-check-label" for="c-offer">Offer to hosting accounts</label></div>
                <?php if (isset($errors['customer_enabled'])): ?><div class="invalid-feedback d-block"><?= e($errors['customer_enabled']) ?></div><?php endif; ?></div>
            <?php endif; ?>
            <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" id="c-dep" name="deprecated" value="1"<?= $v('deprecated') === '1' ? ' checked' : '' ?>><label class="form-check-label" for="c-dep">Deprecated: no new deployments by accounts; existing ones keep running</label></div></div>
            <?php $field('title', 'Name shown', 'Empty keeps: ' . $t['title'], $v('title')); ?>
            <?php $field('description', 'Description shown', 'Empty keeps the built-in description.', $v('description')); ?>
        </div></div>
        <div class="<?= $pane('versions') ?>" id="cat-versions"><div class="row g-3">
            <?php if ($never === null): ?><div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" id="c-upd" name="allow_updates" value="1"<?= $v('allow_updates') === '1' ? ' checked' : '' ?>><label class="form-check-label" for="c-upd">Accounts may update it to an approved version themselves</label></div></div><?php endif; ?>
            <?php if (!isset(Catalog::MAIN_IMAGE[$slug])): ?><div class="col-12"><p class="small nim-muted mb-0">An added application runs the image versions written in its compose file. Change the file to change them.</p></div><?php endif; ?>
            <div class="col-md-6<?= isset(Catalog::MAIN_IMAGE[$slug]) ? '' : ' d-none' ?>"><label class="form-label small" for="c-versions">Approved versions of <span class="font-monospace"><?= e(Catalog::MAIN_IMAGE[$slug] ?? '') ?></span></label>
                <textarea class="form-control form-control-sm font-monospace<?= isset($errors['versions']) ? ' is-invalid' : '' ?>" id="c-versions" name="versions" rows="4"><?= e($v('versions')) ?></textarea>
                <?php if (isset($errors['versions'])): ?><div class="invalid-feedback d-block"><?= e($errors['versions']) ?></div><?php endif; ?>
                <div class="form-text">One image tag per line, newest first. Empty uses <?= e(Catalog::defaultVersion($slug)) ?>, the version the template ships with. Check a new version yourself before approving it.</div></div>
        </div></div>
        <div class="<?= $pane('resources') ?>" id="cat-resources"><div class="row g-3">
            <?php $field('cpu_percent', 'CPU for each container (%, 100 = one core)', '', $v('cpu_percent', '50'), 'number'); ?>
            <?php $field('memory_mb', 'Memory for each container (MB)', (string) $t['needs'], $v('memory_mb', '512'), 'number'); ?>
        </div></div>
        <div class="<?= $pane('containers') ?>" id="cat-containers">
            <p class="small nim-muted">Built into NimVor and checked with each release, so it is shown here and not edited. Storage, networks and health checks come from this definition.</p>
            <dl class="row small mb-2">
                <dt class="col-sm-3 fw-normal nim-muted">Images</dt><dd class="col-sm-9 font-monospace"><?= e(implode(', ', $images[1])) ?></dd>
                <dt class="col-sm-3 fw-normal nim-muted">Stored data (volumes)</dt><dd class="col-sm-9 font-monospace"><?= e($volumes[1] === [] ? 'none' : implode(', ', $volumes[1])) ?></dd>
                <dt class="col-sm-3 fw-normal nim-muted">Ports on this computer</dt><dd class="col-sm-9 font-monospace"><?= e($ports[1] === [] ? 'none' : implode(', ', $ports[1])) ?></dd>
                <dt class="col-sm-3 fw-normal nim-muted">Health checks</dt><dd class="col-sm-9"><?= $checks > 0 ? (int) $checks . ' container' . ($checks === 1 ? '' : 's') : 'none' ?></dd>
            </dl>
            <pre class="small border rounded p-2 mb-0"><?= e($compose) ?></pre>
        </div>
        <div class="<?= $pane('environment') ?>" id="cat-environment">
            <p class="small nim-muted">What is asked or generated at deployment. Passwords are generated and never shown in the catalog.</p>
            <div class="table-responsive"><table class="table table-sm small align-middle mb-0"><thead><tr><th>Setting</th><th>Asked as</th><th>Kind</th><th>Changeable later by the account</th></tr></thead><tbody>
            <?php foreach ((array) $t['fields'] as $f): ?><tr><td class="font-monospace"><?= e((string) $f['key']) ?></td><td><?= e((string) $f['label']) ?></td><td><?= e((string) $f['type']) ?></td><td><?= in_array($f['key'], Catalog::EDITABLE[$slug] ?? [], true) ? 'Yes' : 'No' ?></td></tr><?php endforeach; ?>
            </tbody></table></div>
        </div>
    </div>
    </div>
    <div class="mt-3"><button class="btn btn-primary btn-sm">Save</button> <a class="btn btn-sm btn-outline-secondary" href="<?= e($this->url('containers.templates.show', ['slug' => $slug])) ?>">Preview the set-up form</a></div>
</form>
