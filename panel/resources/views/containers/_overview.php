<?php
/**
 * Containers → the dashboard strip: counts, use and disk per runtime. An HTML fragment, loaded and refreshed by the page.
 *
 * @var \NimVor\View\View $this
 * @var array<string, array<string, mixed>> $runtimes runtime => the agent's overview, or ["error" => why]
 * @var int $apps number of Compose applications
 */
$shown = 0;
?>
<?php foreach ($runtimes as $rt => $o): $o = (array) $o; $status = (array) ($o['runtime'] ?? []); ?>
    <?php if (isset($o['error'])): ?>
        <div class="alert alert-warning small mb-2"><strong><?= e(ucfirst((string) $rt)) ?> did not answer:</strong> <?= e((string) $o['error']) ?></div>
        <?php continue; endif; ?>
    <?php if (empty($status['installed'])): continue; endif; $shown++; ?>
    <div class="nim-panel p-3 mb-3" data-nim-overview-runtime="<?= e((string) $rt) ?>">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <div class="fw-semibold"><i class="bi bi-speedometer2 me-1" aria-hidden="true"></i><?= e(ucfirst((string) $rt)) ?>
                <span class="small nim-muted fw-normal"><?= e((string) ($status['version'] ?? '')) ?></span></div>
            <?php if (empty($status['reachable'])): ?><span class="badge text-bg-danger">not answering</span>
            <?php else: ?><span class="badge text-bg-success">running</span><?php endif; ?>
        </div>
        <?php if (empty($status['reachable'])): ?>
            <p class="small nim-muted mb-0">The runtime is installed but does not answer. See <a href="<?= e($this->url('containers.runtime')) ?>">Runtime</a>.</p>
        <?php else: ?>
        <div class="row g-2 text-center mb-2">
            <?php foreach ([['Containers', (int) ($o['total'] ?? 0), ''], ['Running', (int) ($o['running'] ?? 0), 'text-success'], ['Stopped', (int) ($o['stopped'] ?? 0), ''], ['Paused', (int) ($o['paused'] ?? 0), ((int) ($o['paused'] ?? 0)) > 0 ? 'text-warning' : ''], ['Unhealthy', (int) ($o['unhealthy'] ?? 0), ((int) ($o['unhealthy'] ?? 0)) > 0 ? 'text-danger' : '']] as [$label, $n, $cls]): ?>
                <div class="col-6 col-md"><div class="fs-4 fw-semibold <?= e($cls) ?>"><?= (int) $n ?></div><div class="small nim-muted"><?= e($label) ?></div></div>
            <?php endforeach; ?>
        </div>
        <dl class="row small mb-2">
            <dt class="col-sm-3 fw-normal nim-muted">CPU (all running)</dt><dd class="col-sm-9"><?= e(number_format((float) ($o['cpu_percent'] ?? 0), 1)) ?> %</dd>
            <dt class="col-sm-3 fw-normal nim-muted">Memory</dt><dd class="col-sm-9"><?= e(format_bytes((int) ($o['mem_bytes'] ?? 0))) ?></dd>
            <dt class="col-sm-3 fw-normal nim-muted">Network (since start)</dt><dd class="col-sm-9">↓ <?= e(format_bytes((int) ($o['net_rx_bytes'] ?? 0))) ?> &nbsp; ↑ <?= e(format_bytes((int) ($o['net_tx_bytes'] ?? 0))) ?></dd>
            <?php foreach ((array) ($o['disk'] ?? []) as $d): $d = (array) $d; ?>
                <dt class="col-sm-3 fw-normal nim-muted">Disk: <?= e((string) ($d['type'] ?? '')) ?></dt>
                <dd class="col-sm-9"><?= e(format_bytes((int) ($d['size_bytes'] ?? 0))) ?> in <?= (int) ($d['count'] ?? 0) ?><?= ((int) ($d['reclaimable_bytes'] ?? 0)) > 0 ? ', ' . e(format_bytes((int) $d['reclaimable_bytes'])) . ' can be freed' : '' ?></dd>
            <?php endforeach; ?>
        </dl>
        <?php $busy = (array) ($o['busiest'] ?? []); if ($busy !== []): ?>
            <div class="small nim-muted mb-1">Busiest right now</div>
            <div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Container</th><th class="text-end">CPU</th><th class="text-end">Memory</th></tr></thead><tbody>
            <?php foreach ($busy as $b): $b = (array) $b; ?>
                <tr><td class="font-monospace small"><?= e((string) ($b['name'] ?? '')) ?></td><td class="text-end small"><?= e(number_format((float) ($b['cpu_percent'] ?? 0), 1)) ?> %</td><td class="text-end small"><?= e(format_bytes((int) ($b['mem_bytes'] ?? 0))) ?></td></tr>
            <?php endforeach; ?></tbody></table></div>
        <?php endif; ?>
        <?php endif; ?>
    </div>
<?php endforeach; ?>
<?php if ($shown === 0 && !array_filter($runtimes, static fn ($o): bool => isset($o['error']))): ?>
    <p class="small nim-muted">No container runtime is installed. <a href="<?= e($this->url('containers.runtime')) ?>">Install Docker or Podman</a>.</p>
<?php endif; ?>
<?php if ($apps > 0): ?><p class="small nim-muted"><?= (int) $apps ?> Compose application<?= $apps === 1 ? '' : 's' ?> — <a href="<?= e($this->url('containers.compose')) ?>">see them</a>.</p><?php endif; ?>
