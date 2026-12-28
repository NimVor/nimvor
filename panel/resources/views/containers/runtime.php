<?php
/**
 * Containers → Runtime.
 *
 * @var \NimVor\View\View $this
 * @var list<array<string, mixed>> $runtimes container_runtime.detect → runtimes
 * @var \NimVor\Agent\AgentException|null $agentError
 */
$canManage = $this->routeAllowed('containers.runtime.install');
?>
<?php $this->start(); ?>Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>Container runtime<?php $this->end('title'); ?>
<?= $this->partial('containers/_settings_tabs', ['tab' => 'containers.runtime']) ?>

<?php if ($agentError !== null): ?><?= $this->partial('partials/agent_error', ['error' => $agentError]) ?><?php return; endif; ?>

<p class="small nim-muted">NimVor can manage <strong>Docker</strong> and <strong>Podman</strong>. It never installs or changes a runtime that is already on this server unless you ask: an existing one is only detected. A runtime is installed from this system's own package repositories. The one exception is Docker on Debian, AlmaLinux, Rocky Linux and RHEL, which comes from Docker's own repository, added only when you install Docker here.</p>

<div class="row g-3">
<?php foreach ($runtimes as $rt): $rt = (array) $rt;
    $engine = (string) ($rt['engine'] ?? '');
    $name = (string) ($rt['name'] ?? ucfirst($engine));
    $installed = !empty($rt['installed']);
    $reachable = !empty($rt['reachable']);
    $caps = (array) ($rt['capabilities'] ?? []);
    $unit = (string) ($rt['unit'] ?? '');
    $state = (string) ($rt['unit_state'] ?? 'unknown');
    $running = (int) ($rt['running'] ?? 0);
    $daemonless = $engine === 'podman';
?>
    <div class="col-lg-6"><div class="nim-panel h-100 p-3" id="runtime-<?= e($engine) ?>">
        <div class="d-flex justify-content-between align-items-start mb-2">
            <div class="fw-semibold"><i class="bi bi-box-seam me-1" aria-hidden="true"></i><?= e($name) ?></div>
            <?php if (!$installed): ?><span class="badge text-bg-secondary">Not installed</span>
            <?php elseif ($reachable): ?><span class="badge text-bg-success">Working</span>
            <?php else: ?><span class="badge text-bg-warning">Installed, not answering</span><?php endif; ?>
        </div>

        <?php if (!$installed): ?>
            <p class="small nim-muted mb-2"><?= e((string) ($rt['install_note'] ?? '')) ?></p>
            <?php if ($canManage && !empty($rt['installable'])): ?>
                <form method="post" action="<?= e($this->url('containers.runtime.install')) ?>" data-nim-busy data-nim-confirm="Install <?= e($name) ?>? <?= e((string) ($rt['install_note'] ?? '')) ?> It is added to the installation queue."><?= $this->csrfField() ?><input type="hidden" name="engine" value="<?= e($engine) ?>"><button class="btn btn-sm btn-primary">Install <?= e($name) ?></button></form>
            <?php endif; ?>
        <?php else: ?>
            <dl class="row small mb-2">
                <dt class="col-5 fw-normal nim-muted">Version</dt><dd class="col-7"><?= e((string) ($rt['version'] ?? '') ?: 'unknown') ?></dd>
                <dt class="col-5 fw-normal nim-muted"><?= $daemonless ? 'API socket' : 'Service' ?></dt><dd class="col-7"><span class="font-monospace"><?= e($unit) ?></span>: <?= e($state) ?><?= !empty($rt['enabled']) ? ', starts at boot' : ', does not start at boot' ?></dd>
                <?php if ($reachable): ?>
                <dt class="col-5 fw-normal nim-muted">Storage</dt><dd class="col-7"><?= e((string) ($rt['storage_driver'] ?? '') ?: 'unknown') ?></dd>
                <dt class="col-5 fw-normal nim-muted">Control groups</dt><dd class="col-7"><?= e((string) ($rt['cgroup_driver'] ?? '') ?: 'unknown') ?>, version <?= e((string) ($rt['cgroup_version'] ?? '') ?: 'unknown') ?></dd>
                <dt class="col-5 fw-normal nim-muted">Mode</dt><dd class="col-7"><?= !empty($caps['rootless']) ? 'rootless' : 'runs as root' ?></dd>
                <dt class="col-5 fw-normal nim-muted">Compose</dt><dd class="col-7"><?= !empty($caps['compose']) ? e('yes (' . (string) ($caps['compose_tool'] ?? '') . ' ' . (string) ($rt['compose_version'] ?? '') . ')') : 'not available' ?></dd>
                <?php if (!empty($caps['compose']) && ($caps['compose_checks'] ?? true) === false): ?><dt class="col-5 fw-normal nim-muted">Applications</dt><dd class="col-7"><span class="text-warning-emphasis">This Compose is too old for NimVor to check a file, so no application can be deployed. A newer Docker Compose plugin is needed.</span></dd><?php endif; ?>
                <dt class="col-5 fw-normal nim-muted">On this server</dt><dd class="col-7"><?= (int) ($rt['containers'] ?? 0) ?> containers (<?= $running ?> running), <?= (int) ($rt['images'] ?? 0) ?> images, <?= (int) ($rt['volumes'] ?? 0) ?> volumes, <?= (int) ($rt['networks'] ?? 0) ?> networks</dd>
                <?php endif; ?>
            </dl>
            <?php if (!empty($rt['error'])): ?><div class="alert alert-warning small py-2 mb-2"><?= e((string) $rt['error']) ?></div><?php endif; ?>
            <?php if ($canManage): ?>
            <div class="d-flex flex-wrap gap-2">
                <?php
                $buttons = [
                    ['start', 'Start', 'btn-outline-success', ''],
                    ['stop', 'Stop', 'btn-outline-danger', $running > 0 ? "Stopping $name stops its $running running container(s). Stop it?" : "Stop $name?"],
                    ['restart', 'Restart', 'btn-outline-secondary', $running > 0 ? "Restarting $name stops its $running running container(s) for a moment. Restart it?" : ''],
                    [!empty($rt['enabled']) ? 'disable' : 'enable', !empty($rt['enabled']) ? 'Do not start at boot' : 'Start at boot', 'btn-outline-secondary', ''],
                ];
                foreach ($buttons as [$verb, $label, $cls, $confirm]): ?>
                <form method="post" action="<?= e($this->url('containers.runtime.control', ['verb' => $verb])) ?>" data-nim-busy<?= $confirm !== '' ? ' data-nim-confirm="' . e($confirm) . '"' : '' ?>><?= $this->csrfField() ?><input type="hidden" name="engine" value="<?= e($engine) ?>"><?= $confirm !== '' ? '<input type="hidden" name="confirm" value="1">' : '' ?><button class="btn btn-sm <?= e($cls) ?>"><?= e($label) ?></button></form>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        <?php endif; ?>
    </div></div>
<?php endforeach; ?>
</div>

<div class="nim-panel p-3 mt-3">
    <form method="post" action="<?= e($this->url('containers.runtime.default')) ?>" class="d-flex flex-wrap align-items-center gap-2" data-nim-busy><?= $this->csrfField() ?>
        <label class="small fw-semibold mb-0" for="default-runtime">Default runtime for new containers</label>
        <select class="form-select form-select-sm w-auto" id="default-runtime" name="engine"><?php foreach ($engines as $k => $label): ?><option value="<?= e($k) ?>"<?= ($defaultRuntime ?? 'docker') === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select>
        <button class="btn btn-sm btn-outline-secondary">Save</button>
        <span class="small nim-muted">Applications and the catalog always use Docker.</span></form>
</div>

<div class="nim-panel p-3 mt-3">
    <div class="fw-semibold mb-1"><i class="bi bi-shield-check me-1" aria-hidden="true"></i>How NimVor treats containers</div>
    <ul class="small nim-muted mb-0">
        <li>Only the NimVor agent talks to the runtime, as root, through fixed commands. Website accounts get neither the Docker socket nor the docker group.</li>
        <li>Published ports will listen on this computer only unless you approve a public address.</li>
        <li>Removing a container never removes its data unless you say so, separately.</li>
        <li>Docker is not in AlmaLinux, Rocky Linux or RHEL's own repositories. NimVor does not add Docker's repository for you; it detects Docker CE if you install it, or you can use Podman.</li>
    </ul>
</div>
