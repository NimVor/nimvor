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

<form method="post" action="<?= e($this->url('containers.catalog.save', ['slug' => $slug])) ?>" class="nim-panel p-3" data-nim-busy><?= $this->csrfField() ?>
    <div class="row g-3">
        <?php if ($never === null): ?>
        <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" id="c-offer" name="customer_enabled" value="1"<?= $v('customer_enabled') === '1' ? ' checked' : '' ?>><label class="form-check-label" for="c-offer">Offer to hosting accounts</label></div>
            <?php if (isset($errors['customer_enabled'])): ?><div class="invalid-feedback d-block"><?= e($errors['customer_enabled']) ?></div><?php endif; ?></div>
        <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" id="c-upd" name="allow_updates" value="1"<?= $v('allow_updates') === '1' ? ' checked' : '' ?>><label class="form-check-label" for="c-upd">Accounts may update it to an approved version themselves</label></div></div>
        <?php endif; ?>
        <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" id="c-dep" name="deprecated" value="1"<?= $v('deprecated') === '1' ? ' checked' : '' ?>><label class="form-check-label" for="c-dep">Deprecated: no new deployments by accounts; existing ones keep running</label></div></div>
        <?php $field('cpu_percent', 'CPU for each container (%, 100 = one core)', '', $v('cpu_percent', '50'), 'number'); ?>
        <?php $field('memory_mb', 'Memory for each container (MB)', (string) $t['needs'], $v('memory_mb', '512'), 'number'); ?>
        <?php $field('title', 'Name shown', 'Empty keeps: ' . $t['title'], $v('title')); ?>
        <?php $field('description', 'Description shown', 'Empty keeps the built-in description.', $v('description')); ?>
        <div class="col-md-6"><label class="form-label small" for="c-versions">Approved versions of <span class="font-monospace"><?= e(Catalog::MAIN_IMAGE[$slug] ?? '') ?></span></label>
            <textarea class="form-control form-control-sm font-monospace<?= isset($errors['versions']) ? ' is-invalid' : '' ?>" id="c-versions" name="versions" rows="3"><?= e($v('versions')) ?></textarea>
            <?php if (isset($errors['versions'])): ?><div class="invalid-feedback d-block"><?= e($errors['versions']) ?></div><?php endif; ?>
            <div class="form-text">One image tag per line, newest first. Empty uses the version the template ships with. Check a new version yourself before approving it.</div></div>
    </div>
    <div class="mt-3"><button class="btn btn-primary btn-sm">Save</button></div>
</form>
