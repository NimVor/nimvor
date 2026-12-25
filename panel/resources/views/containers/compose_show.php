<?php
/**
 * Containers → one application.
 *
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $row
 * @var array<string, mixed>|null $info compose.status
 * @var string|null $log
 * @var \NimVor\Agent\AgentException|null $agentError
 * @var string $yaml
 * @var string $env NAME=***** lines
 * @var array<string, mixed>|null $check
 * @var string|null $error
 */
$canManage = $this->routeAllowed('containers.compose.store');
$id = (string) $row['id'];
$status = (string) $row['status'];
$services = (array) ($info['services'] ?? []);
?>
<?php $this->start(); ?>Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?><?= e((string) $row['name']) ?><?php $this->end('title'); ?>

<p class="small"><a href="<?= e($this->url('containers.compose')) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> All applications</a></p>
<?php if (!empty($error)): ?><div class="alert alert-danger small" role="alert"><?= e((string) $error) ?></div><?php endif; ?>
<?php if ($status === 'deploying'): ?><div class="alert alert-info small">Deploying. New images can take a few minutes to download. <a href="">Refresh</a></div>
<?php elseif ($status === 'failed'): ?><div class="alert alert-danger small"><strong>The first deployment failed.</strong> <?= e((string) $row['error']) ?> The files were kept: fix them below and deploy again.</div>
<?php elseif ((string) $row['error'] !== ''): ?><div class="alert alert-warning small"><strong>The last update was not applied.</strong> <?= e((string) $row['error']) ?></div><?php endif; ?>
<?php if ($agentError !== null): ?><?= $this->partial('partials/agent_error', ['error' => $agentError]) ?><?php endif; ?>

<?php if ($info !== null): ?>
<div class="nim-panel p-3 mb-3">
    <div class="d-flex justify-content-between mb-2"><div class="fw-semibold"><i class="bi bi-boxes me-1" aria-hidden="true"></i>Services</div>
        <?php if ($canManage): ?><div class="d-flex flex-wrap gap-2">
            <?php foreach (['start' => ['Start', 'btn-outline-success', ''], 'stop' => ['Stop', 'btn-outline-danger', 'Stop all services of this application?'], 'restart' => ['Restart', 'btn-outline-secondary', 'Restart all services?'], 'update' => ['Update images', 'btn-outline-primary', 'Download newer images and recreate what changed?']] as $verb => [$label, $cls, $confirm]): ?>
            <form method="post" action="<?= e($this->url('containers.compose.control', ['id' => $id, 'verb' => $verb])) ?>" data-nim-busy<?= $confirm !== '' ? ' data-nim-confirm="' . e($confirm) . '"' : '' ?>><?= $this->csrfField() ?><button class="btn btn-sm <?= e($cls) ?>"><?= e($label) ?></button></form>
            <?php endforeach; ?></div><?php endif; ?></div>
    <?php if ($services === []): ?><p class="small nim-muted mb-0">No container yet.</p>
    <?php else: ?><div class="table-responsive"><table class="table table-sm small align-middle mb-0"><thead><tr><th>Service</th><th>State</th><th>Image</th><th>Ports</th></tr></thead><tbody>
        <?php foreach ($services as $s): $s = (array) $s; $st = (string) ($s['state'] ?? ''); ?>
        <tr><td class="fw-semibold"><?= e((string) ($s['name'] ?? '')) ?></td><td><span class="badge text-bg-<?= $st === 'running' ? 'success' : 'secondary' ?>"><?= e($st) ?></span> <?= e((string) ($s['health'] ?? '')) ?></td>
            <td class="font-monospace"><?= e((string) ($s['image'] ?? '')) ?></td><td class="font-monospace"><?php foreach ((array) ($s['ports'] ?? []) as $p): ?><div><?= e((string) $p) ?></div><?php endforeach; ?></td></tr>
        <?php endforeach; ?></tbody></table></div><?php endif; ?>
</div>
<?php endif; ?>

<?php if ($info !== null): ?><?= $this->partial('containers/_sites', ['action' => 'containers.compose.publish', 'routeParams' => ['id' => $id], 'links' => $siteLinks ?? [], 'targets' => $siteTargets ?? [], 'candidates' => $siteCandidates ?? [], 'canManage' => $canManage]) ?><?php endif; ?>

<?php if ($canManage): ?>
<?php if ($check !== null): ?><?= $this->partial('containers/_compose_check', ['check' => $check]) ?><?php endif; ?>
<form method="post" action="<?= e($this->url('containers.compose.redeploy', ['id' => $id])) ?>" data-nim-busy data-nim-confirm="Deploy this version? Services that changed are recreated. If it does not stay up, the previous version is put back." class="nim-panel p-3 mb-3"><?= $this->csrfField() ?>
    <div class="fw-semibold mb-2"><i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Edit and deploy</div>
    <label class="form-label small" for="e-yaml">compose.yaml</label>
    <textarea class="form-control form-control-sm font-monospace mb-2" id="e-yaml" name="yaml" rows="14" spellcheck="false"><?= e($yaml) ?></textarea>
    <label class="form-label small" for="e-env">Environment</label>
    <textarea class="form-control form-control-sm font-monospace" id="e-env" name="env" rows="4" spellcheck="false" autocomplete="off"><?= e($env) ?></textarea>
    <div class="form-text mb-2">A line <code>NAME=*****</code> keeps the stored value; type a new value to change it; delete the line to remove the variable. Values are never shown.</div>
    <div class="d-flex gap-2"><button class="btn btn-outline-secondary btn-sm" formaction="<?= e($this->url('containers.compose.checkexisting', ['id' => $id])) ?>">Check the file</button><button class="btn btn-primary btn-sm">Deploy</button></div>
</form>

<div class="nim-panel p-3 mb-3 border-danger-subtle">
    <div class="fw-semibold mb-1 text-danger"><i class="bi bi-trash me-1" aria-hidden="true"></i>Remove</div>
    <p class="small nim-muted mb-2">Removes the containers, the networks and the files of this application. Its volumes (its data) are <strong>kept</strong> unless you choose to delete them too.</p>
    <form method="post" action="<?= e($this->url('containers.compose.remove', ['id' => $id])) ?>" data-nim-busy data-nim-confirm="Remove the application <?= e((string) $row['name']) ?>?"><?= $this->csrfField() ?>
        <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="rm-vol" name="volumes" value="1"><label class="form-check-label small text-danger" for="rm-vol">Also delete its volumes and all their data (type the name below)</label></div>
        <div class="d-flex gap-2"><input class="form-control form-control-sm w-auto" name="confirm_name" placeholder="type the name" aria-label="Type the application name to delete its data" autocomplete="off" size="14"><button class="btn btn-sm btn-outline-danger">Remove application</button></div></form>
</div>
<?php endif; ?>

<?php if ($log !== null): ?>
<div class="nim-panel p-3"><div class="d-flex justify-content-between mb-2"><div class="fw-semibold"><i class="bi bi-terminal me-1" aria-hidden="true"></i>Log (last 100 lines)</div><a class="small" href="">Refresh</a></div>
    <?php if (trim($log) === ''): ?><p class="small nim-muted mb-0">Nothing written yet.</p><?php else: ?><pre class="small mb-0 nim-log" tabindex="0"><?= e($log) ?></pre><?php endif; ?></div>
<?php endif; ?>
