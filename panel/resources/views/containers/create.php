<?php
/**
 * Containers → create.
 *
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $old what was typed (never the environment)
 * @var list<array<string, mixed>> $runtimes runtimes that are installed and answering
 * @var string|null $error
 */
$o = static fn (string $k, string $d = ''): string => (string) ($old[$k] ?? $d);
?>
<?php $this->start(); ?>Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>Create a container<?php $this->end('title'); ?>

<?php if ($runtimes === []): ?>
    <div class="alert alert-warning small">No container runtime is installed and answering. <a href="<?= e($this->url('containers.runtime')) ?>">Install or start Docker or Podman</a> first.</div>
<?php return; endif; ?>
<?php if (!empty($error)): ?><div class="alert alert-danger small" role="alert"><?= e((string) $error) ?></div><?php endif; ?>

<form method="post" action="<?= e($this->url('containers.store')) ?>" data-nim-busy class="nim-panel p-3"><?= $this->csrfField() ?>
    <div class="row g-3">
        <div class="col-md-3"><label class="form-label small" for="c-runtime">Runtime</label>
            <select class="form-select form-select-sm" id="c-runtime" name="runtime"><?php foreach ($runtimes as $r): ?><option value="<?= e((string) $r['engine']) ?>"<?= $o('runtime') === $r['engine'] ? ' selected' : '' ?>><?= e((string) $r['name']) ?> <?= e((string) ($r['version'] ?? '')) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-4"><label class="form-label small" for="c-name">Name</label>
            <input class="form-control form-control-sm" id="c-name" name="name" value="<?= e($o('name')) ?>" required maxlength="63" pattern="[A-Za-z0-9][A-Za-z0-9_.\-]*" autocomplete="off">
            <div class="form-text">Letters, digits, dots, dashes and underscores.</div></div>
        <div class="col-md-5"><label class="form-label small" for="c-image">Image and tag</label>
            <input class="form-control form-control-sm font-monospace" id="c-image" name="image" value="<?= e($o('image')) ?>" required placeholder="nginx:1.27" autocomplete="off">
            <div class="form-text">The image is downloaded if this server does not have it. Use a version tag, not <code>latest</code>, so updates are your decision.</div></div>

        <div class="col-md-6"><label class="form-label small" for="c-ports">Ports <span class="nim-muted">(host:container, one per line)</span></label>
            <textarea class="form-control form-control-sm font-monospace" id="c-ports" name="ports" rows="3" placeholder="8080:80"><?= e($o('ports')) ?></textarea>
            <div class="form-text">Published on <strong>127.0.0.1</strong>, so only this computer can reach them. Put a website in front to publish one.</div>
            <div class="form-check mt-2"><input class="form-check-input" type="checkbox" id="c-public" name="public" value="1"<?= $o('public') === '1' ? ' checked' : '' ?>><label class="form-check-label small" for="c-public">Make these ports reachable from other computers</label></div>
            <div class="form-check ms-3"><input class="form-check-input" type="checkbox" id="c-public-ok" name="public_confirm" value="1"><label class="form-check-label small text-danger" for="c-public-ok">I understand anyone who can reach this server can then connect to the container, and Docker may bypass the firewall for published ports.</label></div></div>
        <div class="col-md-6"><label class="form-label small" for="c-env">Environment <span class="nim-muted">(NAME=value, one per line)</span></label>
            <textarea class="form-control form-control-sm font-monospace" id="c-env" name="env_text" rows="3" autocomplete="off" spellcheck="false" placeholder="POSTGRES_PASSWORD=choose-a-long-password"></textarea>
            <div class="form-text">Values are handed to the container once and are not stored or shown again. Only the names are kept.</div></div>
        <div class="col-md-6"><label class="form-label small" for="c-mounts">Storage <span class="nim-muted">(name:/path, one per line)</span></label>
            <textarea class="form-control form-control-sm font-monospace" id="c-mounts" name="mounts" rows="2" placeholder="pgdata:/var/lib/postgresql/data"><?= e($o('mounts')) ?></textarea>
            <div class="form-text">A name is a volume the runtime keeps. <code>data:folder:/path</code> uses a folder NimVor keeps under <code>/var/lib/nimvor-containers</code>. Removing the container never removes this storage.</div></div>
        <div class="col-md-3"><label class="form-label small" for="c-restart">Restart policy</label>
            <select class="form-select form-select-sm" id="c-restart" name="restart"><?php foreach (['unless-stopped' => 'Unless stopped', 'always' => 'Always', 'on-failure' => 'On failure', 'no' => 'Never'] as $v => $l): ?><option value="<?= e($v) ?>"<?= $o('restart', 'unless-stopped') === $v ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-3"><label class="form-label small" for="c-start">After creating</label>
            <select class="form-select form-select-sm" id="c-start" name="start"><option value="1">Start it</option><option value="0"<?= $o('start') === '0' ? ' selected' : '' ?>>Leave it stopped</option></select></div>
    </div>

    <details class="mt-3"<?= $error !== null && $error !== '' ? ' open' : '' ?>><summary class="small fw-semibold">Advanced</summary>
        <div class="row g-3 mt-1">
            <div class="col-md-3"><label class="form-label small" for="c-cpus">CPU limit</label><input class="form-control form-control-sm" id="c-cpus" name="cpus" value="<?= e($o('cpus')) ?>" placeholder="e.g. 1.5"></div>
            <div class="col-md-3"><label class="form-label small" for="c-memory">Memory limit</label><input class="form-control form-control-sm" id="c-memory" name="memory" value="<?= e($o('memory')) ?>" placeholder="e.g. 512m"></div>
            <div class="col-md-3"><label class="form-label small" for="c-network">Network</label><input class="form-control form-control-sm" id="c-network" name="network" value="<?= e($o('network')) ?>" placeholder="default bridge"></div>
            <div class="col-md-3"><label class="form-label small" for="c-user">User (numeric)</label><input class="form-control form-control-sm" id="c-user" name="user" value="<?= e($o('user')) ?>" placeholder="e.g. 1000"></div>
            <div class="col-md-4"><label class="form-label small" for="c-workdir">Working folder</label><input class="form-control form-control-sm font-monospace" id="c-workdir" name="workdir" value="<?= e($o('workdir')) ?>" placeholder="/app"></div>
            <div class="col-md-4"><label class="form-label small" for="c-entry">Entrypoint</label><input class="form-control form-control-sm font-monospace" id="c-entry" name="entrypoint" value="<?= e($o('entrypoint')) ?>"></div>
            <div class="col-md-4"><label class="form-label small" for="c-cmd">Command</label><input class="form-control form-control-sm font-monospace" id="c-cmd" name="command" value="<?= e($o('command')) ?>" placeholder="nginx -g &quot;daemon off;&quot;"></div>
            <div class="col-md-6"><label class="form-label small" for="c-hc">Health check command</label><input class="form-control form-control-sm font-monospace" id="c-hc" name="health_cmd" value="<?= e($o('health_cmd')) ?>" placeholder="curl -f http://localhost/ || exit 1"></div>
            <div class="col-md-3"><label class="form-label small" for="c-hi">Check every</label><input class="form-control form-control-sm" id="c-hi" name="health_interval" value="<?= e($o('health_interval', '30s')) ?>"></div>
            <div class="col-md-3"><label class="form-label small" for="c-hr">Retries</label><input class="form-control form-control-sm" id="c-hr" name="health_retries" value="<?= e($o('health_retries', '3')) ?>"></div>
            <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" id="c-esc" name="allow_escalation" value="1"<?= $o('allow_escalation') === '1' ? ' checked' : '' ?>><label class="form-check-label small" for="c-esc">Let programs in the container gain privileges (setuid, sudo). Off by default; turn it on only if the image needs it.</label></div></div>
        </div>
    </details>

    <div class="mt-3 d-flex gap-2"><button class="btn btn-primary btn-sm">Create container</button><a class="btn btn-outline-secondary btn-sm" href="<?= e($this->url('containers')) ?>">Cancel</a></div>
    <p class="small nim-muted mt-2 mb-0">Containers cannot use the host's network, devices, extra privileges or other containers' storage, and cannot mount the runtime's own socket.</p>
</form>
