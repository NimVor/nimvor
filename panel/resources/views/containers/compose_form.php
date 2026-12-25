<?php
/**
 * Containers → new application.
 *
 * @var \NimVor\View\View $this
 * @var string $name
 * @var string $yaml
 * @var string $env
 * @var bool $public
 * @var array<string, mixed>|null $check
 * @var string|null $error
 */
?>
<?php $this->start(); ?>Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>New application<?php $this->end('title'); ?>

<?php if (!empty($error)): ?><div class="alert alert-danger small" role="alert"><?= e((string) $error) ?></div><?php endif; ?>
<?php if ($check !== null): ?><?= $this->partial('containers/_compose_check', ['check' => $check]) ?><?php endif; ?>

<form method="post" action="<?= e($this->url('containers.compose.store')) ?>" data-nim-busy class="nim-panel p-3"><?= $this->csrfField() ?>
    <div class="row g-3">
        <div class="col-md-4"><label class="form-label small" for="a-name">Application name</label>
            <input class="form-control form-control-sm" id="a-name" name="name" value="<?= e($name) ?>" required maxlength="40" pattern="[a-z0-9][a-z0-9_\-]*" autocomplete="off">
            <div class="form-text">Lower-case letters, digits, dashes and underscores.</div></div>
        <div class="col-12"><label class="form-label small" for="a-yaml">compose.yaml</label>
            <textarea class="form-control form-control-sm font-monospace" id="a-yaml" name="yaml" rows="16" spellcheck="false" required><?= e($yaml) ?></textarea>
            <div class="form-text">Do not put passwords here: use <code>${NAME}</code> in the file and set NAME below. NimVor refuses privileged mode, added capabilities, devices, the host's network, host folders, builds, <code>include</code> and <code>extends</code>. Ports must be written as <code>127.0.0.1:8080:80</code>.</div></div>
        <div class="col-12"><label class="form-label small" for="a-env">Environment <span class="nim-muted">(.env: NAME=value, one per line)</span></label>
            <textarea class="form-control form-control-sm font-monospace" id="a-env" name="env" rows="4" spellcheck="false" autocomplete="off" placeholder="POSTGRES_PASSWORD=choose-a-long-password"><?= e($env) ?></textarea>
            <div class="form-text">Stored on the server, readable by root only. NimVor never shows the values again; only the names.</div></div>
        <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" id="a-public" name="public" value="1"<?= $public ? ' checked' : '' ?>><label class="form-check-label small" for="a-public">Allow ports published on every address</label></div>
            <div class="form-check ms-3"><input class="form-check-input" type="checkbox" id="a-public-ok" name="public_confirm" value="1"><label class="form-check-label small text-danger" for="a-public-ok">I understand anyone who can reach this server can then connect, and Docker may bypass the firewall for published ports.</label></div></div>
    </div>
    <div class="mt-3 d-flex gap-2">
        <button class="btn btn-outline-secondary btn-sm" formaction="<?= e($this->url('containers.compose.check')) ?>">Check the file</button>
        <button class="btn btn-primary btn-sm">Check and deploy</button>
        <a class="btn btn-link btn-sm" href="<?= e($this->url('containers.compose')) ?>">Cancel</a>
    </div>
</form>
