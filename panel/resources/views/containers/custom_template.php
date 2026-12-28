<?php
/**
 * Containers → catalog: add, copy or change an application.
 *
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $values
 * @var bool $new
 * @var array<string, string> $errors
 * @var list<array<string, mixed>> $fields what the person deploying is asked
 */
use NimVor\Services\ContainerTemplateCatalog as Catalog;

$v = static fn (string $k): string => (string) ($values[$k] ?? '');
$bad = static fn (string $k): string => isset($errors[$k]) ? ' is-invalid' : '';
$why = static function (string $k) use ($errors): void {
    if (isset($errors[$k])) {
        echo '<div class="invalid-feedback d-block">' . e($errors[$k]) . '</div>';
    }
};
?>
<?php $this->start(); ?>Catalog<?php $this->end('subtitle'); ?>
<?php $this->start(); ?><?= $new ? 'Add application' : e($v('title')) ?><?php $this->end('title'); ?>

<p class="small"><a href="<?= e($this->url('containers.catalog')) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> Catalog settings</a></p>
<form method="post" action="<?= e($this->url('containers.custom.save')) ?>" class="nim-panel p-3" data-nim-busy novalidate><?= $this->csrfField() ?><input type="hidden" name="new" value="<?= $new ? '1' : '0' ?>">
    <div class="row g-3">
        <div class="col-md-4"><label class="form-label small" for="t-slug">Short name</label><input class="form-control form-control-sm font-monospace<?= $bad('slug') ?>" id="t-slug" name="slug" value="<?= e($v('slug')) ?>" maxlength="30"<?= $new ? '' : ' readonly' ?>><?php $why('slug'); ?></div>
        <div class="col-md-4"><label class="form-label small" for="t-title">Name shown</label><input class="form-control form-control-sm<?= $bad('title') ?>" id="t-title" name="title" value="<?= e($v('title')) ?>" maxlength="60"><?php $why('title'); ?></div>
        <div class="col-md-4"><label class="form-label small" for="t-category">Category</label><select class="form-select form-select-sm<?= $bad('category') ?>" id="t-category" name="category"><?php foreach (Catalog::CATEGORIES as $k => $label): ?><option value="<?= e($k) ?>"<?= $v('category') === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select><?php $why('category'); ?></div>
        <div class="col-12"><label class="form-label small" for="t-description">Description</label><input class="form-control form-control-sm<?= $bad('description') ?>" id="t-description" name="description" value="<?= e($v('description')) ?>" maxlength="300"><?php $why('description'); ?></div>
        <div class="col-12"><label class="form-label small" for="t-compose">compose.yaml</label>
            <textarea class="form-control form-control-sm font-monospace<?= $bad('compose') ?>" id="t-compose" name="compose" rows="18" spellcheck="false"><?= e($v('compose')) ?></textarea><?php $why('compose'); ?>
            <div class="form-text">Write <code>${NAME}</code> for a value the person is asked for: a name ending in <code>PASSWORD</code> or <code>SECRET</code> is generated, one ending in <code>PORT</code> gets a free local port (publish it as <code>127.0.0.1:${WEB_PORT}:80</code>; the first one is what a domain points at), and anything else is a text field, with <code>${NAME:-default}</code> for its default. The file is checked by Docker Compose and NimVor before it is saved.</div>
        </div>
        <?php if ($fields !== []): ?><div class="col-12 small"><span class="nim-muted">Asked when deploying:</span> <?php foreach ($fields as $f): ?><span class="badge text-bg-secondary me-1"><?= e((string) $f['key']) ?> (<?= e((string) $f['type']) ?>)</span><?php endforeach; ?></div><?php endif; ?>
    </div>
    <div class="mt-3 d-flex gap-2"><button class="btn btn-primary btn-sm"><?= $new ? 'Add application' : 'Save' ?></button><a class="btn btn-link btn-sm" href="<?= e($this->url('containers.catalog')) ?>">Cancel</a></div>
</form>
