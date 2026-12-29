<?php
/**
 * Containers → one container.
 *
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $row the panel's record
 * @var array<string, mixed>|null $c the runtime's view (null when it could not be read)
 * @var string|null $log the last lines of output
 * @var \NimVor\Agent\AgentException|null $agentError
 */
$canManage = $this->routeAllowed('containers.store');
$c = (array) ($c ?? []);
$state = (string) ($c['state'] ?? '');
$running = !empty($c['running']);
$paused = !empty($c['paused']);
$id = (string) $row['id'];
$status = (string) $row['status'];
?>
<?php $this->start(); ?>Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?><?= e((string) $row['name']) ?><?php $this->end('title'); ?>

<p class="small"><a href="<?= e($this->url('containers')) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> All containers</a></p>

<?php if ($status === 'creating' && $c === []): ?>
    <div class="alert alert-info small">Creating this container. A new image can take a few minutes to download. <a href="">Refresh</a></div>
<?php elseif ($status === 'failed'): ?>
    <div class="alert alert-danger small"><strong>The container could not be created.</strong> <?= e((string) $row['error']) ?></div>
<?php elseif ($agentError !== null): ?><?= $this->partial('partials/agent_error', ['error' => $agentError]) ?>
<?php endif; ?>

<?php if (($leftover ?? null) !== null): ?>
<div class="alert alert-warning small" role="alert">
    <strong>A replacement of this container was interrupted.</strong> The earlier container is still here as <span class="font-monospace"><?= e((string) $leftover['name']) ?></span> (<?= e((string) ($leftover['state'] ?? '')) ?>, <?= e((string) ($leftover['image'] ?? '')) ?>). Storage is shared and is not touched either way.
    <?php if ($canManage): ?>
    <div class="d-flex flex-wrap gap-2 mt-2">
        <?php if ($c !== []): ?><form method="post" action="<?= e($this->url('containers.recover', ['id' => $id])) ?>" data-nim-busy data-nim-confirm="Keep the current container and remove the earlier one?"><?= $this->csrfField() ?><input type="hidden" name="keep" value="current"><button class="btn btn-sm btn-outline-secondary">Keep the current one</button></form><?php endif; ?>
        <form method="post" action="<?= e($this->url('containers.recover', ['id' => $id])) ?>" data-nim-busy data-nim-confirm="Go back to the earlier container? The current one is removed."><?= $this->csrfField() ?><input type="hidden" name="keep" value="old"><button class="btn btn-sm btn-outline-primary">Go back to the earlier one</button></form>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($c !== []): ?>
<div class="row g-3 mb-3">
    <div class="col-lg-7"><div class="nim-panel h-100 p-3">
        <div class="d-flex justify-content-between mb-2">
            <div class="fw-semibold"><i class="bi bi-box me-1" aria-hidden="true"></i>Details</div>
            <span class="badge text-bg-<?= $running ? ($paused ? 'warning' : 'success') : 'secondary' ?>"><?= e($state) ?></span>
        </div>
        <dl class="row small mb-0">
            <dt class="col-4 fw-normal nim-muted">Image</dt><dd class="col-8 font-monospace"><?= e((string) ($c['image'] ?? '')) ?></dd>
            <dt class="col-4 fw-normal nim-muted">Runtime</dt><dd class="col-8"><?= e(ucfirst((string) $row['runtime'])) ?>, ID <span class="font-monospace"><?= e((string) ($c['id'] ?? '')) ?></span></dd>
            <dt class="col-4 fw-normal nim-muted">Owner</dt><dd class="col-8"><?= e((string) ($row['owner_name'] ?? '')) ?></dd>
            <dt class="col-4 fw-normal nim-muted">Started</dt><dd class="col-8"><?= $running ? e((string) ($c['started_at'] ?? '')) : 'not running' . ((int) ($c['exit_code'] ?? 0) !== 0 ? ' (exit code ' . (int) $c['exit_code'] . ')' : '') ?></dd>
            <?php if (($c['health'] ?? '') !== ''): ?><dt class="col-4 fw-normal nim-muted">Health</dt><dd class="col-8"><?= e((string) $c['health']) ?></dd><?php endif; ?>
            <dt class="col-4 fw-normal nim-muted">Restart</dt><dd class="col-8"><?= e((string) ($c['restart'] ?? '')) ?>, restarted <?= (int) ($c['restart_count'] ?? 0) ?> times</dd>
            <dt class="col-4 fw-normal nim-muted">Limits</dt><dd class="col-8"><?= (float) ($c['cpus'] ?? 0) > 0 ? e((string) $c['cpus']) . ' CPU' : 'no CPU limit' ?>, <?= (int) ($c['memory_mb'] ?? 0) > 0 ? (int) $c['memory_mb'] . ' MB memory' : 'no memory limit' ?></dd>
            <dt class="col-4 fw-normal nim-muted">Network</dt><dd class="col-8"><?= e((string) ($c['network'] ?? '')) ?> <?= e(implode(', ', array_map('strval', (array) ($c['addresses'] ?? [])))) ?></dd>
            <dt class="col-4 fw-normal nim-muted">Ports</dt><dd class="col-8 font-monospace"><?php foreach ((array) ($c['ports'] ?? []) as $p): $p = (array) $p; $loop = in_array((string) ($p['host_ip'] ?? ''), ['127.0.0.1', '::1', '[::1]'], true); ?><div><?= e((string) $p['host_ip']) ?>:<?= (int) $p['host_port'] ?> → <?= (int) $p['container_port'] ?>/<?= e((string) ($p['proto'] ?? 'tcp')) ?><?= $loop ? '' : ' <span class="badge text-bg-warning">reachable from other computers</span>' ?></div><?php endforeach; ?><?= ((array) ($c['ports'] ?? [])) === [] ? '<span class="nim-muted">none</span>' : '' ?></dd>
            <dt class="col-4 fw-normal nim-muted">Storage</dt><dd class="col-8 font-monospace"><?php foreach ((array) ($c['mounts'] ?? []) as $m): $m = (array) $m; ?><div><?= e((string) $m['source']) ?> → <?= e((string) $m['target']) ?><?= !empty($m['read_only']) ? ' (read-only)' : '' ?></div><?php endforeach; ?><?= ((array) ($c['mounts'] ?? [])) === [] ? '<span class="nim-muted">none</span>' : '' ?></dd>
            <dt class="col-4 fw-normal nim-muted">Environment</dt><dd class="col-8 font-monospace small"><?= e(implode(', ', array_map('strval', (array) ($c['env_names'] ?? [])))) ?: '<span class="nim-muted">none</span>' ?> <span class="nim-muted">(names only; values are never shown)</span></dd>
        </dl>
    </div></div>
    <div class="col-lg-5"><div class="nim-panel h-100 p-3">
        <div class="fw-semibold mb-2"><i class="bi bi-sliders me-1" aria-hidden="true"></i>Actions</div>
        <?php if ($canManage): ?>
        <div class="d-flex flex-wrap gap-2 mb-3">
            <?php
            $buttons = $paused ? [['unpause', 'Resume', 'btn-outline-success', '']] : ($running
                ? [['pause', 'Pause', 'btn-outline-secondary', ''], ['restart', 'Restart', 'btn-outline-secondary', 'Restart this container?'], ['stop', 'Stop', 'btn-outline-danger', 'Stop this container?']]
                : [['start', 'Start', 'btn-outline-success', '']]);
            foreach ($buttons as [$verb, $label, $cls, $confirm]): ?>
            <form method="post" action="<?= e($this->url('containers.control', ['id' => $id, 'verb' => $verb])) ?>" data-nim-busy<?= $confirm !== '' ? ' data-nim-confirm="' . e($confirm) . '"' : '' ?>><?= $this->csrfField() ?><button class="btn btn-sm <?= e($cls) ?>"><?= e($label) ?></button></form>
            <?php endforeach; ?>
        </div>
        <form method="post" action="<?= e($this->url('containers.rename', ['id' => $id])) ?>" class="d-flex gap-2 mb-3" data-nim-busy><?= $this->csrfField() ?>
            <input class="form-control form-control-sm" name="new_name" value="<?= e((string) $row['name']) ?>" aria-label="New name" maxlength="63" required><button class="btn btn-sm btn-outline-secondary">Rename</button></form>
        <a class="btn btn-sm btn-outline-secondary" href="<?= e($this->url('containers.duplicate', ['id' => $id])) ?>"><i class="bi bi-files" aria-hidden="true"></i> Make a copy</a>
        <?php endif; ?>
    </div></div>
</div>
<?php endif; ?>

<?php if ($c !== [] && $running): ?>
<div class="nim-panel p-3 mb-3" data-nim-stats="<?= e($this->url('containers.stats', ['id' => $id])) ?>">
    <div class="d-flex justify-content-between mb-2"><div class="fw-semibold"><i class="bi bi-speedometer2 me-1" aria-hidden="true"></i>Resources</div><span class="small nim-muted" data-nim-stats-status role="status">reading…</span></div>
    <div class="row g-2 text-center">
        <?php foreach ([['cpu', 'CPU'], ['mem', 'Memory'], ['net', 'Network in / out'], ['block', 'Disk read / write'], ['pids', 'Processes']] as [$k, $label]): ?>
            <div class="col-6 col-md"><div class="fw-semibold" data-nim-stat="<?= e($k) ?>">–</div><div class="small nim-muted"><?= e($label) ?></div></div>
        <?php endforeach; ?>
    </div>
    <progress class="w-100 mt-2 nim-meter" max="100" value="0" data-nim-stat-meter aria-label="Memory in use"></progress>
</div>
<?php endif; ?>

<?php if ($c !== []): ?><?= $this->partial('containers/_sites', ['action' => 'containers.publish', 'routeParams' => ['id' => $id], 'links' => $siteLinks ?? [], 'targets' => $siteTargets ?? [], 'candidates' => $siteCandidates ?? [], 'canManage' => $canManage]) ?><?php endif; ?>

<?php if ($canManage && $c !== []):
    $portLines = [];
    foreach ((array) ($c['ports'] ?? []) as $p) { $p = (array) $p; $portLines[] = (int) $p['host_port'] . ':' . (int) $p['container_port'] . (($p['proto'] ?? 'tcp') === 'udp' ? '/udp' : ''); }
    $netNow = in_array((string) ($c['network'] ?? ''), ['', 'default', 'bridge'], true) ? '' : (string) $c['network'];
?>
<div class="nim-panel p-3 mb-3">
    <div class="fw-semibold mb-1"><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>Change and recreate</div>
    <p class="small nim-muted mb-2">Replaces the container by a new one with the same storage and environment and the changes below, for example a newer image. It is stopped for a moment. If the new one does not start and stay up, it is removed and the old one is put back. Storage is never touched.</p>
    <form method="post" action="<?= e($this->url('containers.recreate', ['id' => $id])) ?>" data-nim-busy data-nim-confirm="Replace <?= e((string) $row['name']) ?> by a new container? It is stopped for a moment." class="row g-2"><?= $this->csrfField() ?>
        <div class="col-md-6"><label class="form-label small" for="r-image">Image <span class="nim-muted">(now <?= e((string) ($c['image'] ?? '')) ?>)</span></label><input class="form-control form-control-sm font-monospace" id="r-image" name="image" placeholder="leave empty to keep it, or e.g. nginx:1.28" autocomplete="off"></div>
        <div class="col-md-6"><label class="form-label small" for="r-ports">Ports <span class="nim-muted">(host:container)</span></label><textarea class="form-control form-control-sm font-monospace" id="r-ports" name="ports" rows="2"><?= e(implode("\n", $portLines)) ?></textarea></div>
        <div class="col-md-3"><label class="form-label small" for="r-restart">Restart policy</label><select class="form-select form-select-sm" id="r-restart" name="restart"><?php foreach (['unless-stopped', 'always', 'on-failure', 'no'] as $v): ?><option<?= ($c['restart'] ?? '') === $v ? ' selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-3"><label class="form-label small" for="r-cpus">CPU limit</label><input class="form-control form-control-sm" id="r-cpus" name="cpus" value="<?= (float) ($c['cpus'] ?? 0) > 0 ? e((string) $c['cpus']) : '' ?>"></div>
        <div class="col-md-3"><label class="form-label small" for="r-memory">Memory limit</label><input class="form-control form-control-sm" id="r-memory" name="memory" value="<?= (int) ($c['memory_mb'] ?? 0) > 0 ? e((string) $c['memory_mb']) . 'm' : '' ?>"></div>
        <div class="col-md-3"><label class="form-label small" for="r-network">Network</label><input class="form-control form-control-sm" id="r-network" name="network" value="<?= e($netNow) ?>" placeholder="default"></div>
        <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" id="r-pull" name="pull" value="1"><label class="form-check-label small" for="r-pull">Download the image again first (to get a newer build of the same tag)</label></div></div>
        <div class="col-12"><button class="btn btn-sm btn-outline-primary">Recreate</button></div>
    </form>
</div>
<?php endif; ?>

<?php if ($canManage): ?>
<div class="nim-panel p-3 mb-3 border-danger-subtle" id="remove-container">
    <div class="fw-semibold mb-1 text-danger"><i class="bi bi-trash me-1" aria-hidden="true"></i>Remove</div>
    <p class="small nim-muted mb-2">Removes the container. Its volumes and data folders are <strong>kept</strong>, so the data can be used again; they are deleted separately.</p>
    <form method="post" action="<?= e($this->url('containers.remove', ['id' => $id])) ?>" data-nim-busy data-nim-confirm="Remove the container <?= e((string) $row['name']) ?>? Its storage is kept."><?= $this->csrfField() ?>
        <?php if ($running): ?><div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="rm-force" name="force" value="1"><label class="form-check-label small" for="rm-force">It is running: stop it and remove it</label></div><?php endif; ?>
        <button class="btn btn-sm btn-outline-danger">Remove container</button></form>
</div>
<?php endif; ?>

<?php if ($log !== null): ?><?= $this->partial('containers/_livelog', ['url' => $this->url('containers.logs', ['id' => $id]), 'download' => $this->url('containers.logs.download', ['id' => $id], ['tail' => 2000]), 'log' => $log]) ?><?php endif; ?>
