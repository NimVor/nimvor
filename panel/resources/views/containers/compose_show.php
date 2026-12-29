<?php
/**
 * Containers → one application: its dashboard.
 *
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $row
 * @var array<string, mixed>|null $info compose.status
 * @var list<array<string, mixed>> $stats state, restarts and use per service
 * @var string|null $log
 * @var \NimVor\Agent\AgentException|null $agentError
 * @var string $yaml
 * @var string $env NAME=***** lines
 * @var array<string, mixed>|null $check
 * @var string|null $error
 * @var bool $tenant deployed from the catalog for a hosting account
 * @var bool $serverAdmin
 * @var list<array<string, mixed>> $events
 * @var list<array{t: int, cpu: float, mem_mb: float}> $history
 * @var int $since
 * @var array{current: string, newer: list<string>}|null $updates
 * @var list<array<string, mixed>> $owners accounts it can be given to
 */
$canManage = $this->routeAllowed('containers.compose.store');
$id = (string) $row['id'];
$name = (string) $row['name'];
$status = (string) $row['status'];
$suspended = (int) $row['suspended'] === 1;
$services = array_map(static fn ($s): array => (array) $s, (array) ($info['services'] ?? []));
$byService = [];
foreach ($stats as $s) {
    $byService[(string) ($s['service'] ?? '')] = $s;
}
$running = count(array_filter($services, static fn (array $s): bool => ($s['state'] ?? '') === 'running'));
$unhealthy = array_filter($services, static fn (array $s): bool => ($s['health'] ?? '') === 'unhealthy') !== [];
[$stateLabel, $stateClass] = match (true) {
    $suspended => ['Suspended', 'warning'],
    $status === 'deploying' => ['Deploying', 'info'],
    $status === 'failed' => ['Failed', 'danger'],
    $unhealthy => ['Unhealthy', 'danger'],
    $services !== [] && $running === count($services) => ['Running', 'success'],
    $running > 0 => ['Partly running', 'warning'],
    default => ['Stopped', 'secondary'],
};
$cpu = array_sum(array_map(static fn (array $s): float => (float) ($s['cpu_percent'] ?? 0), $stats));
$mem = array_sum(array_map(static fn (array $s): int => (int) ($s['mem_bytes'] ?? 0), $stats));
$net = array_sum(array_map(static fn (array $s): int => (int) ($s['net_rx_bytes'] ?? 0) + (int) ($s['net_tx_bytes'] ?? 0), $stats));
$started = array_filter(array_map(static fn (array $s): int => ($s['state'] ?? '') === 'running' ? (int) strtotime((string) ($s['started_at'] ?? '')) : 0, $stats));
$uptime = '';
if ($started !== []) {
    $secs = max(0, time() - min($started));
    $uptime = $secs >= 86400 ? intdiv($secs, 86400) . ' d ' . intdiv($secs % 86400, 3600) . ' h' : intdiv($secs, 3600) . ' h ' . intdiv($secs % 3600, 60) . ' min';
}
$domainList = array_map(static fn (array $l): string => (string) $l['domain'], $siteLinks ?? []);
$idle = $status !== 'deploying';
$tab = ($check !== null || !empty($error)) ? 'configuration' : 'overview';
$tabs = ['overview' => 'Overview', 'containers' => 'Containers', 'configuration' => 'Configuration', 'resources' => 'Resources', 'domains' => 'Domains & SSL', 'storage' => 'Storage', 'environment' => 'Environment', 'logs' => 'Logs', 'backups' => 'Backups', 'updates' => 'Updates', 'activity' => 'Activity'];
$pane = static fn (string $key): string => 'tab-pane fade' . ($key === $tab ? ' show active' : '');
$control = function (string $verb, string $label, string $icon, string $cls, string $confirm = '') use ($id): void { ?>
    <form method="post" action="<?= e($this->url('containers.compose.control', ['id' => $id, 'verb' => $verb])) ?>" data-nim-busy<?= $confirm !== '' ? ' data-nim-confirm="' . e($confirm) . '"' : '' ?>><?= $this->csrfField() ?><button class="btn btn-sm <?= e($cls) ?>"><i class="bi bi-<?= e($icon) ?>" aria-hidden="true"></i> <?= e($label) ?></button></form>
<?php };
?>
<?php $this->start(); ?>Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?><?= e($name) ?><?php $this->end('title'); ?>

<p class="small"><a href="<?= e($this->url('containers')) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> All applications</a></p>

<div class="nim-panel p-3 mb-3">
    <div class="d-flex flex-wrap align-items-center gap-3">
        <span class="nim-app-icon" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($name, 0, 1))) ?></span>
        <div class="flex-grow-1 min-w-0">
            <div class="d-flex flex-wrap align-items-center gap-2"><span class="fw-semibold"><?= e($name) ?></span><span class="badge text-bg-<?= e($stateClass) ?>"><?= e($stateLabel) ?></span></div>
            <div class="small nim-muted"><?= e((string) $row['template'] !== '' ? ucfirst((string) $row['template']) : 'Compose application') ?><?= (string) $row['version'] !== '' ? ' ' . e((string) $row['version']) : '' ?> · Docker · <?= e((string) ($row['owner_name'] ?? '')) ?><?= $uptime !== '' ? ' · up ' . e($uptime) : '' ?></div>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($domainList !== []): ?><a class="btn btn-sm btn-outline-primary" href="https://<?= e($domainList[0]) ?>/" target="_blank" rel="noopener noreferrer"><i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> Open</a><?php endif; ?>
            <?php if ($canManage && $idle && !$suspended):
                if ($running === 0) { $control('start', 'Start', 'play-fill', 'btn-outline-success'); } else {
                    $control('restart', 'Restart', 'arrow-repeat', 'btn-outline-secondary', 'Restart all services?');
                    $control('stop', 'Stop', 'stop-fill', 'btn-outline-danger', 'Stop all services of this application?');
                }
            endif; ?>
            <?php if ($tenant && $serverAdmin): ?><button type="button" class="btn btn-sm btn-outline-secondary" data-nim-goto-tab="backups"><i class="bi bi-archive" aria-hidden="true"></i> Backups</button><?php endif; ?>
            <div class="dropdown"><button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">More</button>
                <ul class="dropdown-menu dropdown-menu-end"><?php foreach (['logs' => 'Logs', 'domains' => 'Domains & SSL', 'resources' => 'Resources', 'environment' => 'Environment', 'configuration' => 'Configuration', 'activity' => 'Activity'] as $goto => $label): ?><li><button type="button" class="dropdown-item" data-nim-goto-tab="<?= e($goto) ?>"><?= e($label) ?></button></li><?php endforeach; ?></ul></div>
            <?php if ($canManage): ?><button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#remove-app"><i class="bi bi-trash" aria-hidden="true"></i> Remove</button><?php endif; ?>
            <?php if ($serverAdmin && $tenant && $this->routeAllowed('containers.accounts.suspend')): $verb = $suspended ? 'resume' : 'suspend'; ?>
                <form method="post" action="<?= e($this->url('containers.accounts.' . $verb, ['id' => $id])) ?>" data-nim-busy<?= $suspended ? '' : ' data-nim-confirm="Stop ' . e($name) . ' and keep its owner from starting it?"' ?>><?= $this->csrfField() ?><input type="hidden" name="back" value="app"><button class="btn btn-sm btn-outline-warning"><?= $suspended ? 'Resume' : 'Suspend' ?></button></form>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if (!empty($error)): ?><div class="alert alert-danger small" role="alert"><?= e((string) $error) ?></div><?php endif; ?>
<?php if ($status === 'deploying'): ?><div class="alert alert-info small">Deploying. New images can take a few minutes to download. <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-nim-job-open="<?= e((string) $row['job_id']) ?>">Show progress</button></div>
<?php elseif ($status === 'failed'): ?><div class="alert alert-danger small"><strong>The first deployment failed.</strong> <?= e((string) $row['error']) ?> The files were kept: fix them under Configuration and deploy again.</div>
<?php elseif ((string) $row['error'] !== ''): ?><div class="alert alert-warning small"><strong>The last update was not applied.</strong> <?= e((string) $row['error']) ?></div><?php endif; ?>
<?php if ($agentError !== null): ?><?= $this->partial('partials/agent_error', ['error' => $agentError]) ?><?php endif; ?>

<div data-nim-hash-tabs>
<div class="nim-subtabs" role="tablist" aria-label="Application">
    <?php foreach ($tabs as $key => $label): if ($key === 'backups' && !($tenant && $serverAdmin)) { continue; } ?>
        <button type="button" role="tab" data-bs-toggle="tab" data-bs-target="#<?= e($key) ?>" aria-controls="<?= e($key) ?>" aria-selected="<?= $key === $tab ? 'true' : 'false' ?>"<?= $key === $tab ? ' class="active"' : '' ?>><?= e($label) ?></button>
    <?php endforeach; ?>
</div>
<div class="tab-content">

<div class="<?= $pane('overview') ?>" id="overview" role="tabpanel">
    <div class="nim-stats mb-3">
        <div class="nim-stat"><span class="nim-stat-label">Containers running</span><span class="nim-stat-value"><?= $running ?>/<?= count($services) ?></span></div>
        <div class="nim-stat"><span class="nim-stat-label">CPU</span><span class="nim-stat-value"><?= $stats === [] ? '—' : e(number_format($cpu, 1)) . ' %' ?></span></div>
        <div class="nim-stat"><span class="nim-stat-label">Memory</span><span class="nim-stat-value"><?= $stats === [] ? '—' : e(format_bytes($mem)) ?></span></div>
        <div class="nim-stat"><span class="nim-stat-label">Network since start</span><span class="nim-stat-value"><?= $stats === [] ? '—' : e(format_bytes($net)) ?></span></div>
        <div class="nim-stat"><span class="nim-stat-label">Storage</span><span class="nim-stat-value"><?= (float) ($row['storage_mb'] ?? 0) > 0 ? e(format_bytes((int) round((float) $row['storage_mb'] * 1048576))) : '—' ?></span></div>
    </div>
    <div class="row g-3">
        <div class="col-lg-6"><div class="nim-panel p-3 h-100"><h2 class="h6">Address</h2>
            <?php if ($domainList === []): ?><p class="small nim-muted mb-2">Not published on a domain.</p><?php else: ?><ul class="list-unstyled small mb-2"><?php foreach ($siteLinks as $l): ?><li><?= e((string) $l['domain']) ?> <span class="badge text-bg-<?= (int) $l['https'] === 1 ? 'success' : 'secondary' ?>"><?= (int) $l['https'] === 1 ? 'HTTPS' : 'HTTP only' ?></span></li><?php endforeach; ?></ul><?php endif; ?>
            <button type="button" class="btn btn-link btn-sm p-0" data-nim-goto-tab="domains">Domains &amp; SSL</button></div></div>
        <div class="col-lg-6"><div class="nim-panel p-3 h-100"><h2 class="h6">Recent activity</h2>
            <?php if ($events === []): ?><p class="small nim-muted mb-0">Nothing has happened lately.</p><?php else: ?><ul class="list-unstyled small mb-2"><?php foreach (array_slice($events, 0, 5) as $ev): ?><li><?= e(gmdate('Y-m-d H:i', (int) strtotime((string) $ev['created_at']))) ?> UTC · <?= e((string) $ev['kind']) ?> · <?= e((string) ($ev['status'] ?? '') !== '' ? (string) $ev['status'] : 'running') ?></li><?php endforeach; ?></ul>
            <button type="button" class="btn btn-link btn-sm p-0" data-nim-goto-tab="activity">All activity</button><?php endif; ?></div></div>
    </div>
    <?php if ($tenant && $serverAdmin): ?>
    <div class="row g-3 mt-0">
        <div class="col-lg-6"><div class="nim-panel p-3 h-100"><h2 class="h6">Backups</h2>
            <p class="small mb-1 nim-muted">Automatic backups: <?= e((string) ($row['backup_schedule'] ?? '') !== '' ? (string) $row['backup_schedule'] : 'off') ?></p>
            <div data-nim-fragment="<?= e($this->url('containers.backups.panel', ['id' => $id]) . '?brief=1') ?>"><p class="small nim-muted mb-1">Reading the backups…</p></div>
            <button type="button" class="btn btn-link btn-sm p-0" data-nim-goto-tab="backups">All backups</button></div></div>
        <div class="col-lg-6"><div class="nim-panel p-3 h-100"><h2 class="h6">Updates</h2>
            <p class="small mb-2">Version <?= e((string) $row['version'] !== '' ? (string) $row['version'] : 'not recorded') ?><?= ($updates['newer'] ?? []) !== [] ? ' · <span class="badge text-bg-info">' . e((string) $updates['newer'][0]) . ' available</span>' : ' · no approved newer version' ?></p>
            <button type="button" class="btn btn-link btn-sm p-0" data-nim-goto-tab="updates">Updates</button></div></div>
    </div>
    <?php endif; ?>
    <?php if ($history !== []): ?>
    <div class="nim-panel p-3 mt-3"><h2 class="h6">Last 24 hours</h2>
        <?= $this->partial('containers/_chart', ['label' => 'CPU', 'unit' => '%', 'since' => $since, 'points' => array_map(static fn (array $h): array => ['t' => $h['t'], 'v' => $h['cpu']], $history)]) ?>
        <?= $this->partial('containers/_chart', ['label' => 'Memory', 'unit' => ' MB', 'since' => $since, 'points' => array_map(static fn (array $h): array => ['t' => $h['t'], 'v' => $h['mem_mb']], $history)]) ?>
    </div>
    <?php endif; ?>
</div>

<div class="<?= $pane('containers') ?>" id="containers" role="tabpanel">
    <?php if ($services === []): ?><p class="small nim-muted">No container yet.</p>
    <?php else: ?><div class="nim-panel table-responsive"><table class="table table-sm small align-middle mb-0"><thead><tr><th>Container</th><th>Image</th><th>State</th><th>CPU</th><th>Memory</th><th>Restarts</th><th>Ports</th><th></th></tr></thead><tbody>
        <?php foreach ($services as $i => $s): $st = (string) ($s['state'] ?? ''); $u = $byService[(string) ($s['name'] ?? '')] ?? null; ?>
        <tr><td class="fw-semibold"><?= e($name . '-' . ($s['name'] ?? '') . '-1') ?></td><td class="font-monospace"><?= e((string) ($s['image'] ?? '')) ?></td>
            <td><span class="badge text-bg-<?= $st === 'running' ? 'success' : 'secondary' ?>"><?= e($st) ?></span> <?= e((string) ($s['health'] ?? '')) ?></td>
            <td><?= $u !== null && $st === 'running' ? e(number_format((float) ($u['cpu_percent'] ?? 0), 1)) . ' %' : '—' ?></td><td><?= $u !== null && $st === 'running' ? e(format_bytes((int) ($u['mem_bytes'] ?? 0))) : '—' ?></td>
            <td><?= $u !== null ? (int) ($u['restarts'] ?? 0) : '—' ?></td>
            <td class="font-monospace"><?php foreach ((array) ($s['ports'] ?? []) as $p): ?><div><?= e((string) $p) ?></div><?php endforeach; ?></td>
            <td class="text-end"><button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="offcanvas" data-bs-target="#svc-<?= (int) $i ?>">Details</button></td></tr>
        <?php endforeach; ?></tbody></table></div>
    <?php foreach ($services as $i => $s): $u = $byService[(string) ($s['name'] ?? '')] ?? []; ?>
    <div class="offcanvas offcanvas-end" tabindex="-1" id="svc-<?= (int) $i ?>" aria-labelledby="svc-<?= (int) $i ?>-title">
        <div class="offcanvas-header"><h2 class="offcanvas-title h6" id="svc-<?= (int) $i ?>-title"><?= e($name . '-' . ($s['name'] ?? '') . '-1') ?></h2><button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button></div>
        <div class="offcanvas-body small">
            <dl class="nim-app-facts">
                <dt>Service</dt><dd><?= e((string) ($s['name'] ?? '')) ?></dd><dt>Image</dt><dd class="font-monospace"><?= e((string) ($s['image'] ?? '')) ?></dd>
                <dt>State</dt><dd><?= e((string) ($s['state'] ?? '')) ?></dd><dt>Health</dt><dd><?= e((string) ($s['health'] ?? '') !== '' ? (string) $s['health'] : 'no check') ?></dd>
                <dt>Started</dt><dd><?= ($u['started_at'] ?? '') !== '' && (int) strtotime((string) $u['started_at']) > 0 ? e(gmdate('Y-m-d H:i', (int) strtotime((string) $u['started_at']))) . ' UTC' : '—' ?></dd>
                <dt>Restarts</dt><dd><?= (int) ($u['restarts'] ?? 0) ?></dd><dt>Exit code</dt><dd><?= (int) ($s['exit_code'] ?? 0) ?></dd>
                <dt>CPU</dt><dd><?= e(number_format((float) ($u['cpu_percent'] ?? 0), 1)) ?> %</dd>
                <dt>Memory</dt><dd><?= e(format_bytes((int) ($u['mem_bytes'] ?? 0))) ?><?= (int) ($u['mem_limit_bytes'] ?? 0) > 0 ? ' of ' . e(format_bytes((int) $u['mem_limit_bytes'])) : '' ?></dd>
                <dt>Ports</dt><dd class="font-monospace"><?= e(implode(', ', (array) ($s['ports'] ?? [])) ?: '—') ?></dd>
            </dl>
            <p class="nim-muted">The log of each container is on the Logs tab: choose its service there.</p>
            <button type="button" class="btn btn-sm btn-outline-primary" data-nim-goto-tab="logs" data-bs-dismiss="offcanvas">Open logs</button>
        </div>
    </div>
    <?php endforeach; endif; ?>
</div>

<div class="<?= $pane('configuration') ?>" id="configuration" role="tabpanel">
    <?php if ($canManage && $check !== null): ?><?= $this->partial('containers/_compose_check', ['check' => $check]) ?><?php endif; ?>
    <?php if ($canManage): ?>
    <form method="post" action="<?= e($this->url('containers.compose.redeploy', ['id' => $id])) ?>" data-nim-busy data-nim-confirm="Deploy this version? Services that changed are recreated. If it does not stay up, the previous version is put back." class="nim-panel p-3 mb-3"><?= $this->csrfField() ?>
        <div class="fw-semibold mb-1">Edit and deploy</div>
        <p class="small nim-muted mb-2">Changed services are recreated; their volumes (the data) stay.</p>
        <label class="form-label small" for="e-yaml">compose.yaml</label>
        <textarea class="form-control form-control-sm font-monospace mb-2" id="e-yaml" name="yaml" rows="14" spellcheck="false"><?= e($yaml) ?></textarea>
        <label class="form-label small" for="e-env">Environment</label>
        <textarea class="form-control form-control-sm font-monospace" id="e-env" name="env" rows="4" spellcheck="false" autocomplete="off"><?= e($env) ?></textarea>
        <div class="form-text mb-2">A line <code>NAME=*****</code> keeps the stored value; type a new value to change it; delete the line to remove the variable. Values are never shown.</div>
        <div class="d-flex gap-2"><button class="btn btn-outline-secondary btn-sm" formaction="<?= e($this->url('containers.compose.checkexisting', ['id' => $id])) ?>">Check the file</button><button class="btn btn-primary btn-sm">Deploy</button></div>
    </form>
    <?php else: ?><p class="small nim-muted">You may look at this application, not change it.</p><?php endif; ?>
    <?php if ($serverAdmin && $tenant && $owners !== [] && $this->routeAllowed('containers.accounts.transfer')): ?>
    <form method="post" action="<?= e($this->url('containers.accounts.transfer', ['id' => $id])) ?>" data-nim-busy data-nim-confirm="Give <?= e($name) ?> to another account?" class="nim-panel p-3 mb-3"><?= $this->csrfField() ?><input type="hidden" name="back" value="app">
        <label class="form-label fw-semibold" for="new-owner">Give it to another account</label>
        <div class="d-flex gap-2"><select class="form-select form-select-sm w-auto" id="new-owner" name="owner"><option value="">Choose…</option><?php foreach ($owners as $o): if ((int) $o['id'] === (int) $row['owner_user_id']) { continue; } ?><option value="<?= (int) $o['id'] ?>"><?= e((string) $o['username']) ?></option><?php endforeach; ?></select><button class="btn btn-sm btn-outline-secondary">Transfer</button></div>
    </form>
    <?php endif; ?>
</div>

<div class="<?= $pane('resources') ?>" id="resources" role="tabpanel">
    <?php if ($tenant): $n = max(1, (int) $row['containers']); ?>
    <div class="nim-panel p-3 mb-3"><h2 class="h6">Allocated to this application</h2>
        <dl class="nim-app-facts mb-0"><dt>CPU</dt><dd><?= (int) $row['cpu_percent'] ?> %</dd><dt>Memory</dt><dd><?= (int) $row['memory_mb'] ?> MB<?php if ($stats !== [] && (int) $row['memory_mb'] > 0): $pct = min(100, (int) round($mem / 1048576 * 100 / (int) $row['memory_mb'])); ?> <span class="nim-muted">· <?= e(format_bytes($mem)) ?> in use (<?= $pct ?> %)</span><progress class="d-block w-100" max="100" value="<?= $pct ?>"><?= $pct ?> %</progress><?php endif; ?></dd><dt>Containers</dt><dd><?= (int) $row['containers'] ?></dd></dl>
    </div>
    <?php if ($serverAdmin && !$suspended && $idle && $this->routeAllowed('containers.accounts.resources')): ?>
    <form method="post" action="<?= e($this->url('containers.accounts.resources', ['id' => $id])) ?>" data-nim-busy class="nim-panel p-3 row g-2 align-items-end m-0"><?= $this->csrfField() ?><input type="hidden" name="back" value="app">
        <div class="col-12"><h2 class="h6 mb-0">Change the limits</h2><p class="small nim-muted mb-0">For each of its <?= $n ?> containers, within the account's plan. The application restarts.</p></div>
        <div class="col-6 col-md-3"><label class="form-label small" for="r-cpu">CPU (%)</label><input class="form-control form-control-sm" type="number" id="r-cpu" name="cpu_percent" min="1" max="6400" value="<?= intdiv((int) $row['cpu_percent'], $n) ?>" required></div>
        <div class="col-6 col-md-3"><label class="form-label small" for="r-mem">Memory (MB)</label><input class="form-control form-control-sm" type="number" id="r-mem" name="memory_mb" min="6" max="262144" value="<?= intdiv((int) $row['memory_mb'], $n) ?>" required></div>
        <div class="col-auto"><button class="btn btn-sm btn-outline-primary">Apply limits</button></div>
    </form>
    <?php endif; ?>
    <?php else: ?><p class="small nim-muted">No limit is set by NimVor on an application written by an administrator: set <code>cpus</code> and <code>mem_limit</code> in its compose file.</p><?php endif; ?>
</div>

<div class="<?= $pane('domains') ?>" id="domains" role="tabpanel">
    <?php if ($info !== null): ?><?= $this->partial('containers/_sites', ['action' => 'containers.compose.publish', 'routeParams' => ['id' => $id], 'links' => $siteLinks ?? [], 'targets' => $siteTargets ?? [], 'candidates' => $siteCandidates ?? [], 'canManage' => $canManage]) ?>
    <?php else: ?><p class="small nim-muted">Available once the application is deployed.</p><?php endif; ?>
    <p class="small nim-muted">Certificates, renewal and removing a domain are on the website's own page under Websites.</p>
</div>

<div class="<?= $pane('storage') ?>" id="storage" role="tabpanel" data-nim-fragment="<?= e($this->url('containers.compose.storage', ['id' => $id])) ?>"><p class="small nim-muted">Measuring the volumes…</p></div>

<div class="<?= $pane('environment') ?>" id="environment" role="tabpanel">
    <?php $names = array_values((array) ($info['env_names'] ?? [])); ?>
    <?php if ($names === []): ?><p class="small nim-muted">No environment variable.</p>
    <?php else: ?><div class="nim-panel table-responsive mb-2"><table class="table table-sm small align-middle mb-0"><thead><tr><th>Variable</th><th>Value</th></tr></thead><tbody><?php foreach ($names as $n): ?><tr><td class="font-monospace"><?= e((string) $n) ?></td><td class="nim-muted">••••••</td></tr><?php endforeach; ?></tbody></table></div>
    <p class="small nim-muted">Values are never read back.</p>
    <?php if ($canManage): ob_start(); ?>
    <form method="post" action="<?= e($this->url('containers.compose.redeploy', ['id' => $id])) ?>" data-nim-busy data-nim-confirm="Deploy with these variables? Services that changed are recreated."><?= $this->csrfField() ?><input type="hidden" name="yaml" value="<?= e($yaml) ?>">
        <label class="form-label small" for="v-env">One <code>NAME=value</code> per line</label>
        <textarea class="form-control form-control-sm font-monospace" id="v-env" name="env" rows="10" spellcheck="false" autocomplete="off"><?= e($env) ?></textarea>
        <div class="form-text mb-2"><code>NAME=*****</code> keeps the stored value; delete the line to remove the variable.</div>
        <button class="btn btn-primary btn-sm">Save and deploy</button>
    </form>
    <?= $this->partial('containers/_modal', ['id' => 'm-env', 'title' => 'Environment variables', 'button' => 'Add, change or remove variables', 'icon' => 'pencil', 'body' => (string) ob_get_clean()]) ?>
    <?php endif; ?><?php endif; ?>
</div>

<div class="<?= $pane('logs') ?>" id="logs" role="tabpanel">
    <?php if ($log !== null): ?><?= $this->partial('containers/_livelog', ['url' => $this->url('containers.compose.logs', ['id' => $id]), 'download' => $this->url('containers.compose.logs.download', ['id' => $id], ['tail' => 2000]), 'log' => $log, 'services' => array_values(array_filter(array_map(static fn (array $s): string => (string) ($s['name'] ?? ''), $services)))]) ?>
    <?php else: ?><p class="small nim-muted">No log yet.</p><?php endif; ?>
</div>

<?php if ($tenant && $serverAdmin): ?>
<div class="<?= $pane('backups') ?>" id="backups" role="tabpanel" data-nim-fragment="<?= e($this->url('containers.backups.panel', ['id' => $id])) ?>"><p class="small nim-muted">Reading the backups…</p></div>
<?php endif; ?>

<div class="<?= $pane('updates') ?>" id="updates" role="tabpanel">
    <div class="nim-panel p-3">
        <?php if ($updates !== null): ?>
            <p class="small mb-2">Version <?= e($updates['current']) ?>. <?= $updates['newer'] === [] ? 'No newer approved version is available for this account.' : 'Approved newer versions: ' . e(implode(', ', $updates['newer'])) . '. The account updates it from My Containers, which takes a safety backup first.' ?></p>
            <?php if ($serverAdmin && $this->routeAllowed('containers.catalog')): ?><a class="small" href="<?= e($this->url('containers.catalog.edit', ['slug' => (string) $row['template']])) ?>">Approve versions in the catalog</a><?php endif; ?>
        <?php else: ?>
            <p class="small nim-muted mb-2">Downloads newer images for the tags in the compose file and recreates the services that changed.</p>
            <?php if ($canManage && $idle && !$suspended) { $control('update', 'Update images', 'cloud-arrow-down', 'btn-outline-primary', 'Download newer images and recreate what changed?'); } ?>
        <?php endif; ?>
    </div>
</div>

<div class="<?= $pane('activity') ?>" id="activity" role="tabpanel">
    <?php if ($events === []): ?><p class="small nim-muted">Nothing has happened lately.</p>
    <?php else: ?><div class="nim-panel table-responsive"><table class="table table-sm small align-middle mb-0"><thead><tr><th>When</th><th>What</th><th>Result</th><th>By</th></tr></thead><tbody>
        <?php foreach ($events as $ev): ?><tr><td><?= e(gmdate('Y-m-d H:i', (int) strtotime((string) $ev['created_at']))) ?> UTC</td><td><?= e((string) $ev['kind']) ?></td><td><?= e((string) ($ev['status'] ?? '') !== '' ? (string) $ev['status'] : 'running') ?></td><td><?= e((string) ($ev['username'] ?? '')) ?></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
</div>
</div>
</div>

<?php if ($canManage): ?>
<?= $this->modalStart('remove-app', 'Remove ' . $name, false, 'modal-md') ?>
        <p class="small nim-muted mb-2">Removes the containers, the networks and the files of this application. Its volumes (its data) are <strong>kept</strong> unless you choose to delete them too.</p>
        <form method="post" action="<?= e($this->url('containers.compose.remove', ['id' => $id])) ?>" data-nim-busy><?= $this->csrfField() ?>
            <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="rm-vol" name="volumes" value="1"><label class="form-check-label small text-danger" for="rm-vol">Also delete its volumes and all their data (type the name below)</label></div>
            <div class="d-flex gap-2"><input class="form-control form-control-sm w-auto" name="confirm_name" placeholder="type the name" aria-label="Type the application name to delete its data" autocomplete="off" size="14"><button class="btn btn-sm btn-outline-danger">Remove application</button></div></form>
<?= $this->modalEnd() ?>
<?php endif; ?>
