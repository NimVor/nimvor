<?php
/**
 * Containers → create: a wizard of up to five steps (basics, network and ports, storage and environment, resources and
 * advanced, review). Each step shows its own fields; the others travel along as hidden fields, so nothing is stored
 * until the last button is pressed. Environment values travel the same way and are never stored by the panel.
 *
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $old what has been typed so far
 * @var int $step 1..5
 * @var list<array<string, mixed>> $runtimes runtimes that are installed and answering
 * @var array<int, list<string>> $fields the fields of each step
 * @var string|null $error
 * @var array<string, mixed>|null $plan container.plan
 * @var array<string, mixed>|null $summary
 * @var string|null $notice
 */
$o = static fn (string $k, string $d = ''): string => (string) ($old[$k] ?? $d);
$advanced = $o('mode') === 'advanced';
$labels = [1 => 'Basics', 2 => 'Network and ports', 3 => 'Storage and environment', 4 => 'Resources and advanced', 5 => 'Review'];
$shown = $advanced ? [1, 2, 3, 4, 5] : [1, 2, 3, 5];
// The fields of the other steps, kept as they are.
$hidden = static function (int $current) use ($fields, $old): string {
    $h = '';
    foreach ($fields as $n => $names) {
        if ($n === $current) {
            continue;
        }
        foreach ($names as $f) {
            $h .= '<input type="hidden" name="' . e($f) . '" value="' . e((string) ($old[$f] ?? '')) . '">';
        }
    }
    return $h;
};
?>
<?php $this->start(); ?>Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>Create a container<?php $this->end('title'); ?>

<?php if ($runtimes === []): ?>
    <div class="alert alert-warning small">No container runtime is installed and answering. <a href="<?= e($this->url('containers.runtime')) ?>">Install or start Docker or Podman</a> first.</div>
<?php return; endif; ?>

<ol class="nim-steps small d-flex flex-wrap gap-3 list-unstyled mb-3" aria-label="Steps">
<?php foreach ($shown as $i => $n): ?><li class="<?= $n === $step ? 'fw-semibold' : 'nim-muted' ?>"<?= $n === $step ? ' aria-current="step"' : '' ?>><?= $i + 1 ?>. <?= e($labels[$n]) ?></li><?php endforeach; ?>
</ol>
<?php if (!empty($notice)): ?><div class="alert alert-info small"><?= e((string) $notice) ?></div><?php endif; ?>
<?php if (!empty($error)): ?><div class="alert alert-danger small" role="alert"><?= e((string) $error) ?></div><?php endif; ?>

<form method="post" action="<?= e($this->url('containers.store')) ?>" data-nim-busy class="nim-panel p-3"><?= $this->csrfField() ?>
    <input type="hidden" name="step" value="<?= (int) $step ?>">
    <?= $hidden($step) ?>

<?php if ($step === 1): ?>
    <div class="row g-3">
        <div class="col-md-3"><label class="form-label small" for="c-runtime">Runtime</label>
            <select class="form-select form-select-sm" id="c-runtime" name="runtime"><?php foreach ($runtimes as $r): ?><option value="<?= e((string) $r['engine']) ?>"<?= $o('runtime') === $r['engine'] ? ' selected' : '' ?>><?= e((string) $r['name']) ?> <?= e((string) ($r['version'] ?? '')) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-4"><label class="form-label small" for="c-name">Name</label>
            <input class="form-control form-control-sm" id="c-name" name="name" value="<?= e($o('name')) ?>" required maxlength="63" pattern="[A-Za-z0-9][A-Za-z0-9_.\-]*" autocomplete="off">
            <div class="form-text">Letters, digits, dots, dashes and underscores.</div></div>
        <div class="col-md-5"><label class="form-label small" for="c-image">Image and tag</label>
            <div class="input-group input-group-sm"><input class="form-control font-monospace" id="c-image" name="image" value="<?= e($o('image')) ?>" required placeholder="nginx:1.27" autocomplete="off"><button type="button" class="btn btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#nim-image-picker">Select image</button></div>
            <div class="form-text">Downloaded if this server does not have it. Use a version tag, not <code>latest</code>, so updates are your decision.</div></div>
        <div class="col-md-3"><label class="form-label small" for="c-restart">Restart policy</label>
            <select class="form-select form-select-sm" id="c-restart" name="restart"><?php foreach (['unless-stopped' => 'Unless stopped', 'always' => 'Always', 'on-failure' => 'On failure', 'no' => 'Never'] as $v => $l): ?><option value="<?= e($v) ?>"<?= $o('restart', 'unless-stopped') === $v ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select><div class="form-text">Podman saves “Unless stopped” as “Always”: after a reboot it also starts a container you had stopped.</div></div>
        <div class="col-md-3"><label class="form-label small" for="c-start">After creating</label>
            <select class="form-select form-select-sm" id="c-start" name="start"><option value="1">Start it</option><option value="0"<?= $o('start') === '0' ? ' selected' : '' ?>>Leave it stopped</option></select></div>
        <div class="col-md-6"><div class="form-label small">Mode</div>
            <div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="mode" id="m-basic" value="basic"<?= $advanced ? '' : ' checked' ?>><label class="form-check-label small" for="m-basic">Basic</label></div>
            <div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="mode" id="m-adv" value="advanced"<?= $advanced ? ' checked' : '' ?>><label class="form-check-label small" for="m-adv">Advanced (limits, command, health check)</label></div></div>
    </div>

<?php elseif ($step === 2): ?>
    <div class="row g-3">
        <div class="col-md-6"><label class="form-label small" for="c-ports">Ports <span class="nim-muted">(host:container, one per line)</span></label>
            <textarea class="form-control form-control-sm font-monospace" id="c-ports" name="ports" rows="3" placeholder="8080:80"><?= e($o('ports')) ?></textarea>
            <div class="form-text">Published on <strong>127.0.0.1</strong>, so only this computer can reach them. Put a website in front to publish one. Leave empty if nothing outside the container needs to connect.</div></div>
        <div class="col-md-6">
            <div class="form-check"><input class="form-check-input" type="checkbox" id="c-public" name="public" value="1"<?= $o('public') === '1' ? ' checked' : '' ?>><label class="form-check-label small" for="c-public">Make these ports reachable from other computers</label></div>
            <div class="form-check ms-3"><input class="form-check-input" type="checkbox" id="c-public-ok" name="public_confirm" value="1"<?= $o('public_confirm') === '1' ? ' checked' : '' ?>><label class="form-check-label small text-danger" for="c-public-ok">I understand anyone who can reach this server can then connect to the container, and Docker may bypass the firewall for published ports.</label></div>
            <label class="form-label small mt-3" for="c-network">Network</label>
            <input class="form-control form-control-sm" id="c-network" name="network" value="<?= e($o('network')) ?>" placeholder="default (or a network NimVor created)">
            <div class="form-text">Containers on the same <a href="<?= e($this->url('containers.networks')) ?>">network</a> reach each other by name.</div></div>
    </div>

<?php elseif ($step === 3): ?>
    <div class="row g-3">
        <div class="col-md-6"><label class="form-label small" for="c-mounts">Storage <span class="nim-muted">(name:/path, one per line)</span></label>
            <textarea class="form-control form-control-sm font-monospace" id="c-mounts" name="mounts" rows="4" placeholder="pgdata:/var/lib/postgresql/data"><?= e($o('mounts')) ?></textarea>
            <div class="form-text">A name is a <a href="<?= e($this->url('containers.volumes')) ?>">volume</a> that is created for you. <code>data:folder:/path</code> uses a folder NimVor keeps under <code>/var/lib/nimvor-containers</code>. Removing the container never removes this storage. Without storage, a container's files are lost when it is replaced.</div></div>
        <div class="col-md-6"><label class="form-label small" for="c-env">Environment <span class="nim-muted">(NAME=value, one per line)</span></label>
            <textarea class="form-control form-control-sm font-monospace" id="c-env" name="env_text" rows="4" autocomplete="off" spellcheck="false" placeholder="POSTGRES_PASSWORD=choose-a-long-password"><?= e($o('env_text')) ?></textarea>
            <div class="form-text">Handed to the container once, through a root-only file that is deleted right after. NimVor does not store the values and never shows them again; only the names are kept.</div></div>
    </div>

<?php elseif ($step === 4): ?>
    <div class="row g-3">
        <div class="col-md-3"><label class="form-label small" for="c-cpus">CPU limit</label><input class="form-control form-control-sm" id="c-cpus" name="cpus" value="<?= e($o('cpus')) ?>" placeholder="e.g. 1.5"></div>
        <div class="col-md-3"><label class="form-label small" for="c-memory">Memory limit</label><input class="form-control form-control-sm" id="c-memory" name="memory" value="<?= e($o('memory')) ?>" placeholder="e.g. 512m"></div>
        <div class="col-md-3"><label class="form-label small" for="c-user">User (numeric)</label><input class="form-control form-control-sm" id="c-user" name="user" value="<?= e($o('user')) ?>" placeholder="e.g. 1000"></div>
        <div class="col-md-3"><label class="form-label small" for="c-workdir">Working folder</label><input class="form-control form-control-sm font-monospace" id="c-workdir" name="workdir" value="<?= e($o('workdir')) ?>" placeholder="/app"></div>
        <div class="col-md-5"><label class="form-label small" for="c-entry">Entrypoint</label><input class="form-control form-control-sm font-monospace" id="c-entry" name="entrypoint" value="<?= e($o('entrypoint')) ?>"></div>
        <div class="col-md-7"><label class="form-label small" for="c-cmd">Command</label><input class="form-control form-control-sm font-monospace" id="c-cmd" name="command" value="<?= e($o('command')) ?>" placeholder="nginx -g &quot;daemon off;&quot;"></div>
        <div class="col-md-6"><label class="form-label small" for="c-hc">Health check command</label><input class="form-control form-control-sm font-monospace" id="c-hc" name="health_cmd" value="<?= e($o('health_cmd')) ?>" placeholder="curl -f http://localhost/ || exit 1"></div>
        <div class="col-md-3"><label class="form-label small" for="c-hi">Check every</label><input class="form-control form-control-sm" id="c-hi" name="health_interval" value="<?= e($o('health_interval', '30s')) ?>"></div>
        <div class="col-md-3"><label class="form-label small" for="c-hr">Retries</label><input class="form-control form-control-sm" id="c-hr" name="health_retries" value="<?= e($o('health_retries', '3')) ?>"></div>
        <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" id="c-esc" name="allow_escalation" value="1"<?= $o('allow_escalation') === '1' ? ' checked' : '' ?>><label class="form-check-label small" for="c-esc">Let programs in the container gain privileges (setuid, sudo). Off by default; turn it on only if the image needs it.</label></div></div>
    </div>

<?php else: $s = (array) $summary; $p = (array) $plan; ?>
    <?php foreach ((array) ($p['errors'] ?? []) as $m): ?><div class="alert alert-danger small py-2 mb-2" role="alert"><?= e((string) $m) ?></div><?php endforeach; ?>
    <?php foreach ((array) ($p['warnings'] ?? []) as $m): ?><div class="alert alert-warning small py-2 mb-2"><?= e((string) $m) ?></div><?php endforeach; ?>
    <?php foreach ((array) ($p['notes'] ?? []) as $m): ?><div class="alert alert-info small py-2 mb-2"><?= e((string) $m) ?></div><?php endforeach; ?>
    <dl class="row small mb-0">
        <dt class="col-sm-3 fw-normal nim-muted">Runtime</dt><dd class="col-sm-9"><?= e((string) $s['runtime']) ?></dd>
        <dt class="col-sm-3 fw-normal nim-muted">Name</dt><dd class="col-sm-9"><?= e((string) $s['name']) ?></dd>
        <dt class="col-sm-3 fw-normal nim-muted">Image</dt><dd class="col-sm-9 font-monospace"><?= e((string) $s['image']) ?><?= !empty($p['download']) ? ' <span class="badge text-bg-info">will be downloaded</span>' : '' ?></dd>
        <dt class="col-sm-3 fw-normal nim-muted">Ports</dt><dd class="col-sm-9 font-monospace"><?php foreach ((array) $s['ports'] as $line): ?><div><?= e((string) $line) ?></div><?php endforeach; ?><?= (array) $s['ports'] === [] ? '<span class="nim-muted">none</span>' : '' ?></dd>
        <dt class="col-sm-3 fw-normal nim-muted">Storage</dt><dd class="col-sm-9 font-monospace"><?php foreach ((array) $s['mounts'] as $line): ?><div><?= e((string) $line) ?></div><?php endforeach; ?><?= (array) $s['mounts'] === [] ? '<span class="nim-muted">none</span>' : '' ?></dd>
        <dt class="col-sm-3 fw-normal nim-muted">Environment</dt><dd class="col-sm-9 font-monospace"><?php foreach ((array) $s['env_names'] as $n): ?><div><?= e((string) $n) ?> = ••••••</div><?php endforeach; ?><?= (array) $s['env_names'] === [] ? '<span class="nim-muted">none</span>' : '' ?></dd>
        <dt class="col-sm-3 fw-normal nim-muted">Network</dt><dd class="col-sm-9"><?= e((string) $s['network']) ?></dd>
        <dt class="col-sm-3 fw-normal nim-muted">Restart</dt><dd class="col-sm-9"><?= e((string) $s['restart']) ?>, <?= !empty($s['start']) ? 'started after creating' : 'left stopped' ?></dd>
        <dt class="col-sm-3 fw-normal nim-muted">Limits</dt><dd class="col-sm-9"><?= $s['cpus'] !== '' ? e((string) $s['cpus']) . ' CPU' : 'no CPU limit' ?>, <?= $s['memory'] !== '' ? e((string) $s['memory']) . ' memory' : 'no memory limit' ?></dd>
        <?php foreach (['workdir' => 'Working folder', 'user' => 'User', 'entrypoint' => 'Entrypoint', 'command' => 'Command', 'health' => 'Health check'] as $k => $label): if ($s[$k] === '') { continue; } ?>
        <dt class="col-sm-3 fw-normal nim-muted"><?= e($label) ?></dt><dd class="col-sm-9 font-monospace"><?= e((string) $s[$k]) ?></dd>
        <?php endforeach; ?>
        <?php if (!empty($s['escalation'])): ?><dt class="col-sm-3 fw-normal nim-muted">Privileges</dt><dd class="col-sm-9 text-danger">programs may gain privileges</dd><?php endif; ?>
    </dl>
<?php endif; ?>

    <div class="mt-3 d-flex gap-2">
        <?php if ($step > 1): ?><button class="btn btn-outline-secondary btn-sm" name="go" value="back" formnovalidate>Back</button><?php endif; ?>
        <?php if ($step < 5): ?><button class="btn btn-primary btn-sm" name="go" value="next"><?= $step === ($advanced ? 4 : 3) ? 'Review' : 'Next' ?></button>
        <?php elseif (!empty($plan['ok'])): ?><button class="btn btn-primary btn-sm" name="go" value="create">Create container</button>
        <?php endif; ?>
        <a class="btn btn-link btn-sm" href="<?= e($this->url('containers')) ?>">Cancel</a>
    </div>
    <?php if ($step === 5): ?><p class="small nim-muted mt-2 mb-0">Nothing has been created yet. Containers cannot use the host's network, devices, extra privileges or other containers' storage, and cannot mount the runtime's own socket.</p><?php endif; ?>
</form>
<?= $this->partial('containers/_image_picker', ['target' => 'c-image', 'runtimeField' => 'c-runtime', 'runtime' => $o('runtime', 'docker')]) ?>
