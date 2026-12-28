<?php
/**
 * Containers → Networks.
 *
 * @var \NimVor\View\View $this
 * @var list<array<string, mixed>> $runtimes
 * @var string|null $runtime
 * @var list<array<string, mixed>> $networks
 * @var list<string> $containers names of NimVor's containers
 * @var \NimVor\Agent\AgentException|null $agentError
 * @var string|null $error
 */
$canManage = $this->routeAllowed('containers.networks.create');
?>
<?php $this->start(); ?>Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>Networks<?php $this->end('title'); ?>
<?php $this->start(); ?><?= $this->partial('containers/_actions') ?><?php $this->end('actions'); ?>
<?= $this->partial('containers/_tabs', ['tab' => 'containers.networks']) ?>

<?php if ($agentError !== null): ?><?= $this->partial('partials/agent_error', ['error' => $agentError]) ?><?php return; endif; ?>
<?php if ($runtime === null): ?>
    <div class="alert alert-warning small">No container runtime is installed and answering. <a href="<?= e($this->url('containers.runtime')) ?>">Install or start Docker or Podman</a> first.</div>
<?php return; endif; ?>
<?php if (!empty($error)): ?><div class="alert alert-danger small" role="alert"><?= e((string) $error) ?></div><?php endif; ?>

<p class="small nim-muted">Containers on the same network reach each other by name. A container on no extra network can only be reached through its published ports. Networks NimVor creates can be changed here; the runtime's own are shown and never changed.</p>

<?php if ($canManage): ?>
<form method="post" action="<?= e($this->url('containers.networks.create')) ?>" data-nim-busy class="d-flex flex-wrap gap-2 align-items-center mb-3"><?= $this->csrfField() ?>
    <select class="form-select form-select-sm w-auto" name="runtime" aria-label="Runtime"><?php foreach ($runtimes as $r): ?><option value="<?= e((string) $r['engine']) ?>"<?= $runtime === $r['engine'] ? ' selected' : '' ?>><?= e((string) $r['name']) ?></option><?php endforeach; ?></select>
    <input class="form-control form-control-sm w-auto" name="name" placeholder="network name" required maxlength="63" aria-label="Network name" autocomplete="off">
    <input class="form-control form-control-sm w-auto font-monospace" name="subnet" placeholder="subnet, e.g. 10.77.0.0/24 (optional)" aria-label="Subnet" autocomplete="off">
    <label class="form-check-label small"><input class="form-check-input" type="checkbox" name="internal" value="1"> internal (no way out to the internet)</label>
    <button class="btn btn-sm btn-primary">Create network</button>
</form>
<?php endif; ?>

<div class="nim-panel p-0"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
    <?php $keep = ['runtime' => (string) $runtime]; $th = fn (string $key, string $label): string => isset($table) ? $this->partial('containers/_th', ['t' => $table, 'route' => 'containers.networks', 'keep' => $keep, 'key' => $key, 'label' => $label]) : '<th>' . e($label) . '</th>'; ?><thead><tr><?= $th('name', 'Network') ?><th>Subnet</th><?= $th('used', 'Containers') ?><th></th></tr></thead><tbody>
    <?php foreach ($networks as $n): $n = (array) $n; $members = (array) ($n['containers'] ?? []); $name = (string) $n['name']; $mine = !empty($n['managed']); ?>
        <tr>
            <td class="font-monospace small"><?= e($name) ?>
                <?= $mine ? '<span class="badge text-bg-primary">NimVor</span>' : (!empty($n['builtin']) ? '<span class="badge text-bg-secondary">built in</span>' : '<span class="badge text-bg-light text-dark">other</span>') ?>
                <?= !empty($n['internal']) ? '<span class="badge text-bg-warning">internal</span>' : '' ?></td>
            <td class="small font-monospace"><?= e(implode(', ', array_map('strval', (array) ($n['subnets'] ?? [])))) ?></td>
            <td class="small"><?php foreach ($members as $m): $m = (array) $m; ?>
                <div><?= e((string) $m['name']) ?> <span class="nim-muted"><?= e((string) ($m['ip'] ?? '')) ?></span>
                <?php if ($canManage && $mine): ?><form method="post" action="<?= e($this->url('containers.networks.attach', ['verb' => 'disconnect'])) ?>" class="d-inline" data-nim-busy><?= $this->csrfField() ?><input type="hidden" name="runtime" value="<?= e((string) $runtime) ?>"><input type="hidden" name="name" value="<?= e($name) ?>"><input type="hidden" name="container" value="<?= e((string) $m['name']) ?>"><button class="btn btn-link btn-sm p-0 align-baseline">disconnect</button></form><?php endif; ?></div>
            <?php endforeach; ?><?= $members === [] ? '<span class="nim-muted">none</span>' : '' ?></td>
            <td class="text-end text-nowrap"><?php if ($canManage && $mine): ?>
                <?php if ($containers !== []): ?><form method="post" action="<?= e($this->url('containers.networks.attach', ['verb' => 'connect'])) ?>" class="d-inline-flex gap-1" data-nim-busy><?= $this->csrfField() ?><input type="hidden" name="runtime" value="<?= e((string) $runtime) ?>"><input type="hidden" name="name" value="<?= e($name) ?>">
                    <select class="form-select form-select-sm" name="container" aria-label="Container to connect"><?php foreach ($containers as $c): ?><option><?= e((string) $c) ?></option><?php endforeach; ?></select><button class="btn btn-sm btn-outline-secondary">Connect</button></form><?php endif; ?>
                <?php if ($members === []): ?><form method="post" action="<?= e($this->url('containers.networks.remove')) ?>" class="d-inline" data-nim-busy data-nim-confirm="Remove the network <?= e($name) ?>?"><?= $this->csrfField() ?><input type="hidden" name="runtime" value="<?= e((string) $runtime) ?>"><input type="hidden" name="name" value="<?= e($name) ?>"><button class="btn btn-sm btn-outline-danger">Remove</button></form><?php endif; ?>
            <?php endif; ?></td>
        </tr>
    <?php endforeach; ?></tbody></table></div></div>
<?php if (isset($table)): ?><?= $this->partial('containers/_pager', ['t' => $table, 'route' => 'containers.networks', 'keep' => ['runtime' => (string) $runtime], 'noun' => 'networks']) ?><?php endif; ?>
