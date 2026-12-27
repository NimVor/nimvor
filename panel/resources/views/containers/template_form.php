<?php
/**
 * Containers → Catalog → one template.
 *
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $t
 * @var array<string, string> $values
 * @var string $name
 * @var array<string, string> $errors field => message
 * @var string|null $error
 */
$canManage = $this->routeAllowed('containers.templates.deploy');
?>
<?php $this->start(); ?>Catalog<?php $this->end('subtitle'); ?>
<?php $this->start(); ?><?= e((string) $t['title']) ?><?php $this->end('title'); ?>

<p class="small"><a href="<?= e($this->url('containers.templates')) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> Catalog</a></p>
<?php if (!empty($error)): ?><div class="alert alert-danger small" role="alert"><?= e((string) $error) ?></div><?php endif; ?>

<div class="row g-3">
    <div class="col-lg-4"><div class="nim-panel p-3 h-100">
        <div class="d-flex align-items-center gap-2 mb-2"><?php if (!empty($t['logo'])): ?><img src="<?= e('/assets/img/' . $t['logo']) ?>" alt="" width="40" height="40"><?php else: ?><i class="bi bi-<?= e((string) $t['icon']) ?> fs-2" aria-hidden="true"></i><?php endif; ?><div class="fw-semibold"><?= e((string) $t['title']) ?></div></div>
        <p class="small"><?= e((string) $t['description']) ?></p>
        <dl class="small mb-0">
            <dt class="fw-normal nim-muted">Runs on</dt><dd><span class="badge text-bg-secondary">Docker</span> with its compose plugin</dd>
            <dt class="fw-normal nim-muted">Images (pinned versions)</dt><dd class="font-monospace"><?= e((string) $t['image']) ?></dd>
            <dt class="fw-normal nim-muted">Needs</dt><dd><?= e((string) $t['needs']) ?></dd>
            <?php if ((array) $t['storage'] !== []): ?><dt class="fw-normal nim-muted">Keeps its data in volumes</dt><dd><?php foreach ((array) $t['storage'] as $s): ?><div><?= e((string) $s) ?></div><?php endforeach; ?></dd><?php endif; ?>
            <dt class="fw-normal nim-muted">Reachable</dt><dd class="mb-0">On this computer only (127.0.0.1). Put a website in front of it to publish it.</dd>
        </dl>
    </div></div>
    <div class="col-lg-8">
    <form method="post" action="<?= e($this->url('containers.templates.deploy', ['slug' => (string) $t['slug']])) ?>" data-nim-busy class="nim-panel p-3"><?= $this->csrfField() ?>
        <div class="row g-3">
            <div class="col-md-6"><label class="form-label small" for="t-name">Application name</label>
                <input class="form-control form-control-sm" id="t-name" name="name" value="<?= e($name) ?>" required maxlength="40" pattern="[a-z0-9][a-z0-9_\-]*" autocomplete="off">
                <div class="form-text">Lower-case letters, digits, dashes and underscores. Its containers and volumes start with it.</div></div>
            <?php if (($versions ?? []) !== []): ?><div class="col-md-6"><label class="form-label small" for="t-version">Version</label><select class="form-select form-select-sm" id="t-version" name="version"><?php foreach ($versions as $ver): ?><option><?= e($ver) ?></option><?php endforeach; ?></select></div><?php endif; ?>
            <?php foreach ((array) $t['fields'] as $f): $k = (string) $f['key']; $v = (string) ($values[$k] ?? ''); $err = $errors[$k] ?? null; ?>
            <div class="col-md-6"><label class="form-label small" for="f-<?= e($k) ?>"><?= e((string) $f['label']) ?></label>
                <?php if ($f['type'] === 'select'): ?>
                    <select class="form-select form-select-sm<?= $err ? ' is-invalid' : '' ?>" id="f-<?= e($k) ?>" name="f_<?= e($k) ?>"><?php foreach ((array) $f['options'] as $ov => $ol): ?><option value="<?= e((string) $ov) ?>"<?= $v === (string) $ov ? ' selected' : '' ?>><?= e((string) $ol) ?></option><?php endforeach; ?></select>
                <?php else: ?>
                    <input class="form-control form-control-sm font-monospace<?= $err ? ' is-invalid' : '' ?>" id="f-<?= e($k) ?>" name="f_<?= e($k) ?>" value="<?= e($v) ?>" required autocomplete="off" spellcheck="false"<?= $f['type'] === 'port' ? ' inputmode="numeric"' : '' ?>>
                <?php endif; ?>
                <?php if ($err): ?><div class="invalid-feedback d-block"><?= e((string) $err) ?></div><?php endif; ?>
                <?php if (($f['help'] ?? '') !== '' || $f['type'] === 'password'): ?><div class="form-text"><?= e((string) ($f['help'] ?? '')) ?><?= $f['type'] === 'password' ? ' Generated for you: copy it now, NimVor does not show it again.' : '' ?></div><?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php if ($canManage): ?><div class="mt-3 d-flex gap-2"><button class="btn btn-primary btn-sm">Deploy</button><a class="btn btn-link btn-sm" href="<?= e($this->url('containers.templates')) ?>">Cancel</a></div><?php endif; ?>
    </form></div>
</div>
