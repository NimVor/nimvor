<?php
/**
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $t
 * @var array<string, string> $values
 * @var array<string, string> $errors
 * @var string|null $error
 * @var list<string> $versions
 * @var array{version: string, cpu_percent: int, memory_mb: int, domain: string, ssl: bool} $chosen
 * @var bool $canSsl
 * @var array{cpu_percent: int, memory_mb: int} $least
 * @var array<string, mixed>|null $for the account an administrator is deploying for
 */
$for ??= null;
$action = $for === null ? $this->url('mycontainers.deploy', ['slug' => (string) $t['slug']]) : $this->url('containers.accounts.deploy', ['id' => (string) $for['id'], 'slug' => (string) $t['slug']]);
$back = $for === null ? $this->url('mycontainers.new') : $this->url('users.plan', ['id' => (string) $for['id']]);
?>
<?php $this->start(); ?><?= $for === null ? 'My Containers' : 'Deploy for ' . e((string) $for['username']) ?><?php $this->end('subtitle'); ?>
<?php $this->start(); ?><?= e((string) $t['title']) ?><?php $this->end('title'); ?>

<p class="small"><a href="<?= e($back) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> <?= $for === null ? 'Applications' : 'The account' ?></a></p>
<?php if (!empty($error)): ?><div class="alert alert-danger small" role="alert"><?= e((string) $error) ?></div><?php endif; ?>
<form method="post" action="<?= e($action) ?>" data-nim-busy class="nim-panel p-3"><?= $this->csrfField() ?>
    <p class="small"><?= e((string) $t['description']) ?></p>
    <p class="small nim-muted">Runs <?= (int) $t['containers'] ?> container<?= (int) $t['containers'] === 1 ? '' : 's' ?>. It is reachable from the internet only on a domain.</p>
    <div class="row g-3">
        <?php if ($versions !== []): ?><div class="col-md-6"><label class="form-label small" for="t-version">Version</label><select class="form-select form-select-sm" id="t-version" name="version"><?php foreach ($versions as $ver): ?><option<?= $chosen['version'] === $ver ? ' selected' : '' ?>><?= e($ver) ?></option><?php endforeach; ?></select></div><?php endif; ?>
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
    <h2 class="h6 mt-3">Resources</h2>
    <p class="small nim-muted mb-2">For each container. The least this application needs is <?= (int) $least['cpu_percent'] ?>% CPU and <?= (int) $least['memory_mb'] ?> MB; your plan is the most.</p>
    <div class="row g-3">
        <div class="col-md-3"><label class="form-label small" for="t-cpu">CPU (%)</label><input class="form-control form-control-sm" type="number" id="t-cpu" name="cpu_percent" min="<?= (int) $least['cpu_percent'] ?>" max="6400" value="<?= (int) $chosen['cpu_percent'] ?>"></div>
        <div class="col-md-3"><label class="form-label small" for="t-mem">Memory (MB)</label><input class="form-control form-control-sm" type="number" id="t-mem" name="memory_mb" min="<?= (int) $least['memory_mb'] ?>" max="262144" value="<?= (int) $chosen['memory_mb'] ?>"></div>
    </div>
    <?php if (($t['web_port'] ?? '') !== ''): ?>
    <h2 class="h6 mt-3">Domain</h2>
    <div class="row g-3">
        <div class="col-md-6"><label class="form-label small" for="t-domain">Domain or subdomain of yours (optional)</label>
            <input class="form-control form-control-sm font-monospace<?= isset($errors['domain']) ? ' is-invalid' : '' ?>" id="t-domain" name="domain" value="<?= e((string) $chosen['domain']) ?>" placeholder="app.example.com" autocomplete="off" spellcheck="false">
            <?php if (isset($errors['domain'])): ?><div class="invalid-feedback d-block"><?= e((string) $errors['domain']) ?></div><?php endif; ?>
            <div class="form-text">Point its DNS at this server. It is published when the deployment has finished; you can also do this later.</div>
            <?php if ($canSsl): ?><div class="form-check mt-1"><input class="form-check-input" type="checkbox" name="ssl" value="1" id="t-ssl"<?= $chosen['ssl'] ? ' checked' : '' ?>><label class="form-check-label small" for="t-ssl">Get a free HTTPS certificate</label></div><?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
    <div class="mt-3 d-flex gap-2"><?php if ($for === null): ?><button class="btn btn-primary btn-sm" name="review" value="1">Review</button><?php else: ?><button class="btn btn-primary btn-sm">Deploy for <?= e((string) $for['username']) ?></button><?php endif; ?><a class="btn btn-link btn-sm" href="<?= e($back) ?>">Cancel</a></div>
</form>
