<?php
/**
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $t
 * @var array<string, string> $values
 * @var array<string, string> $errors
 * @var string|null $error
 * @var list<string> $versions
 */
?>
<?php $this->start(); ?>My Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?><?= e((string) $t['title']) ?><?php $this->end('title'); ?>

<p class="small"><a href="<?= e($this->url('mycontainers.new')) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> Applications</a></p>
<?php if (!empty($error)): ?><div class="alert alert-danger small" role="alert"><?= e((string) $error) ?></div><?php endif; ?>
<form method="post" action="<?= e($this->url('mycontainers.deploy', ['slug' => (string) $t['slug']])) ?>" data-nim-busy class="nim-panel p-3"><?= $this->csrfField() ?>
    <p class="small"><?= e((string) $t['description']) ?></p>
    <p class="small nim-muted">Uses <?= (int) $t['containers'] ?> container<?= (int) $t['containers'] === 1 ? '' : 's' ?>, <?= (int) $t['memory_mb'] ?> MB of memory and <?= (int) $t['cpu_percent'] ?>% CPU of your plan. It is not reachable from the internet until it is published on a domain, which you can do once it is deployed if your plan allows.</p>
    <div class="row g-3">
        <?php if ($versions !== []): ?><div class="col-md-6"><label class="form-label small" for="t-version">Version</label><select class="form-select form-select-sm" id="t-version" name="version"><?php foreach ($versions as $ver): ?><option><?= e($ver) ?></option><?php endforeach; ?></select></div><?php endif; ?>
        <?php foreach ((array) $t['fields'] as $f): if ($f['type'] === 'port') { continue; } $k = (string) $f['key']; $v = (string) ($values[$k] ?? ''); $err = $errors[$k] ?? null; ?>
        <div class="col-md-6"><label class="form-label small" for="f-<?= e($k) ?>"><?= e((string) $f['label']) ?></label>
            <?php if ($f['type'] === 'select'): ?>
                <select class="form-select form-select-sm<?= $err ? ' is-invalid' : '' ?>" id="f-<?= e($k) ?>" name="f_<?= e($k) ?>"><?php foreach ((array) $f['options'] as $ov => $ol): ?><option value="<?= e((string) $ov) ?>"<?= $v === (string) $ov ? ' selected' : '' ?>><?= e((string) $ol) ?></option><?php endforeach; ?></select>
            <?php else: ?>
                <input class="form-control form-control-sm font-monospace<?= $err ? ' is-invalid' : '' ?>" id="f-<?= e($k) ?>" name="f_<?= e($k) ?>" value="<?= e($v) ?>" required autocomplete="off" spellcheck="false">
            <?php endif; ?>
            <?php if ($err): ?><div class="invalid-feedback d-block"><?= e((string) $err) ?></div><?php endif; ?>
            <?php if (($f['help'] ?? '') !== '' || $f['type'] === 'password'): ?><div class="form-text"><?= e((string) ($f['help'] ?? '')) ?><?= $f['type'] === 'password' ? ' Generated for you: copy it now, it is not shown again.' : '' ?></div><?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
    <div class="mt-3 d-flex gap-2"><button class="btn btn-primary btn-sm">Deploy</button><a class="btn btn-link btn-sm" href="<?= e($this->url('mycontainers.new')) ?>">Cancel</a></div>
</form>
