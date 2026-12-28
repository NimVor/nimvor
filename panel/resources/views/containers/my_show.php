<?php
/**
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $app
 * @var string $title
 * @var array{services: list<array<string, mixed>>, log: string} $live
 * @var string|null $error
 * @var list<array<string, mixed>> $addresses
 * @var int|null $webPort
 * @var bool $canSsl
 * @var list<array<string, mixed>> $stats
 * @var list<array{t: int, cpu: float, mem_mb: float}> $history
 * @var list<array<string, mixed>> $events
 * @var string $range
 * @var int $since
 * @var int $lines
 * @var string $search
 * @var array{current: string, newer: list<string>} $updates
 * @var array{cpu_percent: int, memory_mb: int}|null $least
 */
$id = (string) $app['id'];
$suspended = (int) $app['suspended'] === 1;
$busy = in_array($app['status'], ['deploying', 'removing'], true);
?>
<?php $this->start(); ?>My Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?><?= e((string) $app['name']) ?><?php $this->end('title'); ?>

<p class="small"><a href="<?= e($this->url('mycontainers')) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> My Containers</a></p>
<?php [$label, $class] = match (true) {
    $suspended => ['Suspended', 'warning'],
    $app['status'] !== 'ready' => [ucfirst((string) $app['status']), $app['status'] === 'failed' ? 'danger' : 'info'],
    array_filter($stats, static fn (array $s): bool => ($s['health'] ?? '') === 'unhealthy') !== [] => ['Unhealthy', 'danger'],
    (int) $app['running'] === 1 => ['Running', 'success'],
    default => ['Stopped', 'secondary'],
}; ?>
<div class="nim-panel p-3 mb-3">
    <div class="d-flex flex-wrap align-items-center gap-3">
        <span class="nim-app-icon" aria-hidden="true"><?= e(mb_strtoupper(mb_substr((string) $app['name'], 0, 1))) ?></span>
        <div class="flex-grow-1 min-w-0">
            <div class="d-flex flex-wrap align-items-center gap-2"><span class="fw-semibold"><?= e((string) $app['name']) ?></span><span class="badge text-bg-<?= e($class) ?>"><?= e($label) ?></span></div>
            <div class="small nim-muted"><?= e($title) ?><?= $app['version'] !== '' ? ' ' . e((string) $app['version']) : '' ?></div>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($addresses !== []): ?><a class="btn btn-sm btn-outline-primary" href="<?= e(((int) $addresses[0]['https'] === 1 ? 'https://' : 'http://') . $addresses[0]['domain']) ?>/" target="_blank" rel="noopener noreferrer"><i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> Open</a><?php endif; ?>
            <?php if (!$suspended && !$busy && (int) $app['deployed'] === 1): foreach ((int) $app['running'] === 1 ? ['restart' => 'Restart', 'stop' => 'Stop'] : ['start' => 'Start'] as $verb => $text): ?>
                <form method="post" action="<?= e($this->url('mycontainers.control', ['id' => $id, 'verb' => $verb])) ?>" data-nim-busy><?= $this->csrfField() ?><button class="btn btn-outline-secondary btn-sm"><?= e($text) ?></button></form>
            <?php endforeach; endif; ?>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-nim-goto-tab="backups"><i class="bi bi-archive" aria-hidden="true"></i> Backups</button>
            <div class="dropdown"><button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">More</button>
                <ul class="dropdown-menu dropdown-menu-end"><?php foreach (['logs' => 'Logs', 'domains' => 'Domains', 'resources' => 'Resources', 'environment' => 'Environment', 'storage' => 'Storage', 'activity' => 'Activity'] as $goto => $label): ?><li><button type="button" class="dropdown-item" data-nim-goto-tab="<?= e($goto) ?>"><?= e($label) ?></button></li><?php endforeach; ?></ul></div>
        </div>
    </div>
</div>
<div data-nim-hash-tabs>
<div class="nim-subtabs mb-3" role="tablist">
    <button type="button" role="tab" data-bs-toggle="tab" data-bs-target="#overview" aria-controls="overview" aria-selected="true" class="active">Overview</button>
    <button type="button" role="tab" data-bs-toggle="tab" data-bs-target="#configuration" aria-controls="configuration" aria-selected="false">Configuration</button>
    <button type="button" role="tab" data-bs-toggle="tab" data-bs-target="#resources" aria-controls="resources" aria-selected="false">Resources</button>
    <button type="button" role="tab" data-bs-toggle="tab" data-bs-target="#domains" aria-controls="domains" aria-selected="false">Domains</button>
    <button type="button" role="tab" data-bs-toggle="tab" data-bs-target="#environment" aria-controls="environment" aria-selected="false">Environment</button>
    <button type="button" role="tab" data-bs-toggle="tab" data-bs-target="#logs" aria-controls="logs" aria-selected="false">Logs</button>
    <button type="button" role="tab" data-bs-toggle="tab" data-bs-target="#updates" aria-controls="updates" aria-selected="false">Updates</button>
    <button type="button" role="tab" data-bs-toggle="tab" data-bs-target="#activity" aria-controls="activity" aria-selected="false">Activity</button>
    <button type="button" role="tab" data-bs-toggle="tab" data-bs-target="#storage" aria-controls="storage" aria-selected="false">Storage</button>
    <button type="button" role="tab" data-bs-toggle="tab" data-bs-target="#backups" aria-controls="backups" aria-selected="false">Backups</button>
</div>
<div class="tab-content">
<div class="tab-pane fade show active" id="overview" role="tabpanel">
<div class="nim-panel p-3 mb-3">
    <p class="mb-2"><?= e($title) ?><?= $app['version'] !== '' ? ' <span class="nim-muted">' . e((string) $app['version']) . '</span>' : '' ?> · <?= (int) $app['containers'] ?> container<?= (int) $app['containers'] === 1 ? '' : 's' ?> · <?= (int) $app['memory_mb'] ?> MB · <?= (int) $app['cpu_percent'] ?>% CPU</p>
    <?php if ($suspended): ?><div class="alert alert-warning small mb-2" role="status">Your provider has suspended this application.</div><?php endif; ?>
    <?php if ($app['status'] === 'deploying'): ?><div class="alert alert-info small mb-2" role="status">Deploying. <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-nim-job-open="<?= e((string) $app['job_id']) ?>">Show progress</button></div><?php endif; ?>
    <?php if ($app['status'] === 'removing'): ?><div class="alert alert-info small mb-2" role="status">Being deleted. <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-nim-job-open="<?= e((string) $app['job_id']) ?>">Show progress</button></div><?php endif; ?>
    <?php if ($app['error'] !== ''): ?><div class="alert alert-danger small mb-2" role="alert"><?= e((string) $app['error']) ?><?= $app['status'] === 'failed' ? ' Delete it to free your plan, then try again.' : '' ?></div><?php endif; ?>
    <?php if ($error !== null): ?><div class="alert alert-danger small mb-2" role="alert"><?= e($error) ?></div><?php endif; ?>
</div>

<?php if ($live['services'] !== [] && $stats === []): ?>
<div class="nim-panel table-responsive mb-3"><table class="table table-sm align-middle mb-0">
    <thead><tr><th scope="col">Service</th><th scope="col">State</th></tr></thead>
    <tbody><?php foreach ($live['services'] as $s): ?><tr><td><?= e((string) ($s['name'] ?? '')) ?></td><td><?= e((string) ($s['state'] ?? '')) ?></td></tr><?php endforeach; ?></tbody>
</table></div>
<?php endif; ?>

<?php if ($stats !== []): ?>
<div class="nim-panel p-3 mb-3 table-responsive">
    <h2 class="h6">Containers</h2>
    <table class="table table-sm small align-middle mb-0"><thead><tr><th>Service</th><th>State</th><th>Up since</th><th>Restarts</th><th>CPU</th><th>Memory</th><th>Network in / out</th><th>Disk read / written</th></tr></thead><tbody>
    <?php $mb = static fn (mixed $b): string => round((int) $b / 1048576, 1) . ' MB'; foreach ($stats as $s): $on = $s['state'] === 'running'; ?>
        <tr><td><?= e((string) $s['service']) ?></td><td><?= e((string) $s['state']) ?><?= ($s['health'] ?? '') !== '' ? ' · ' . e((string) $s['health']) : '' ?></td>
            <td><?= $on ? e(gmdate('Y-m-d H:i', (int) strtotime((string) $s['started_at'])) . ' UTC') : '—' ?></td><td><?= (int) $s['restarts'] ?></td>
            <td><?= $on ? e(round((float) $s['cpu_percent'], 1) . '%') : '—' ?></td><td><?= $on ? e($mb($s['mem_bytes']) . ' of ' . $mb($s['mem_limit_bytes'])) : '—' ?></td>
            <td><?= $on ? e($mb($s['net_rx_bytes']) . ' / ' . $mb($s['net_tx_bytes'])) : '—' ?></td><td><?= $on ? e($mb($s['block_read_bytes']) . ' / ' . $mb($s['block_write_bytes'])) : '—' ?></td></tr>
    <?php endforeach; ?></tbody></table>
</div>
<?php endif; ?>

<div class="nim-panel p-3 mb-3">
    <div class="d-flex justify-content-between align-items-center mb-2"><h2 class="h6 mb-0">Use over time</h2><span class="small">
        <?php foreach (['24h' => '24 hours', '7d' => '7 days'] as $k => $label): ?><a class="ms-2<?= $range === $k ? ' fw-semibold' : '' ?>" href="?range=<?= e($k) ?>"><?= e($label) ?></a><?php endforeach; ?></span></div>
    <?php if ($history === []): ?><p class="small nim-muted mb-0">No measurement yet. The server takes one every few minutes.</p>
    <?php else: ?>
        <?= $this->partial('containers/_chart', ['label' => 'CPU', 'unit' => '%', 'since' => $since, 'points' => array_map(static fn (array $h): array => ['t' => $h['t'], 'v' => $h['cpu']], $history)]) ?>
        <?= $this->partial('containers/_chart', ['label' => 'Memory', 'unit' => ' MB', 'since' => $since, 'points' => array_map(static fn (array $h): array => ['t' => $h['t'], 'v' => $h['mem_mb']], $history)]) ?>
    <?php endif; ?>
</div>

<?php if (!$suspended && !$busy): ?>
<div class="nim-panel p-3">
    <h2 class="h6">Delete</h2>
    <p class="small">Removes the application, all its data and its backups. This cannot be undone. Websites published for it stay: delete them under Websites.</p>
    <form method="post" action="<?= e($this->url('mycontainers.remove', ['id' => $id])) ?>" data-nim-busy data-nim-confirm="Delete <?= e((string) $app['name']) ?> and all its data?" class="row g-2 align-items-end"><?= $this->csrfField() ?>
        <div class="col-auto"><label class="form-label small" for="confirm-name">Type <span class="font-monospace"><?= e((string) $app['name']) ?></span> to confirm</label><input class="form-control form-control-sm" id="confirm-name" name="confirm_name" required autocomplete="off"></div>
        <div class="col-auto"><button class="btn btn-danger btn-sm">Delete application</button></div>
    </form>
</div>
<?php endif; ?>
</div>
<div class="tab-pane fade" id="configuration" role="tabpanel">
<div class="nim-panel p-3 mb-3">
    <h2 class="h6">Configuration</h2>
    <dl class="row small mb-0">
        <dt class="col-sm-3">Application</dt><dd class="col-sm-9"><?= e($title) ?></dd>
        <dt class="col-sm-3">Version</dt><dd class="col-sm-9"><?= e($app['version'] !== '' ? (string) $app['version'] : '—') ?></dd>
        <dt class="col-sm-3">Containers</dt><dd class="col-sm-9"><?= (int) $app['containers'] ?></dd>
        <dt class="col-sm-3">Restarting</dt><dd class="col-sm-9">A container that stops is started again, also after the server restarts.</dd>
        <dt class="col-sm-3">Network</dt><dd class="col-sm-9">Reachable only through a domain you publish it on.</dd>
    </dl>
</div>
</div>
<div class="tab-pane fade" id="resources" role="tabpanel">
<?php if ($suspended || $busy || (int) $app['deployed'] !== 1): ?><p class="small nim-muted">Limits can be changed once the application is deployed and idle.</p><?php endif; ?>
<?php if (!$suspended && !$busy && (int) $app['deployed'] === 1): $n = max(1, (int) $app['containers']); $cpu = intdiv((int) $app['cpu_percent'], $n); $mem = intdiv((int) $app['memory_mb'], $n); ?>
<div class="nim-panel p-3 mb-3">
    <h2 class="h6">Resources</h2>
    <p class="small nim-muted">For each of its <?= $n ?> container<?= $n === 1 ? '' : 's' ?>, within your plan. The application restarts; if it does not stay up, the previous limits are put back.</p>
    <form method="post" action="<?= e($this->url('mycontainers.resize', ['id' => $id])) ?>" data-nim-busy class="row g-2 align-items-end"><?= $this->csrfField() ?>
        <div class="col-6 col-md-3"><label class="form-label small" for="r-cpu">CPU (%)</label><input class="form-control form-control-sm" type="number" id="r-cpu" name="cpu_percent" min="<?= (int) ($least['cpu_percent'] ?? $cpu) ?>" max="6400" value="<?= $cpu ?>" required></div>
        <div class="col-6 col-md-3"><label class="form-label small" for="r-mem">Memory (MB)</label><input class="form-control form-control-sm" type="number" id="r-mem" name="memory_mb" min="<?= (int) ($least['memory_mb'] ?? $mem) ?>" max="262144" value="<?= $mem ?>" required></div>
        <div class="col-12"><button class="btn btn-sm btn-outline-primary">Apply limits</button></div>
    </form>
</div>
<?php endif; ?>

</div>
<div class="tab-pane fade" id="domains" role="tabpanel">
<?php if ($webPort === null || (int) $app['deployed'] !== 1): ?><p class="small nim-muted">This application has no web page to put on a domain yet.</p><?php endif; ?>
<?php if ($webPort !== null && (int) $app['deployed'] === 1): ?>
<div class="nim-panel p-3 mb-3">
    <h2 class="h6">Web address</h2>
    <?php if ($addresses === []): ?><p class="small">Not reachable from the internet yet.</p><?php else: ?>
    <ul class="list-unstyled small mb-2"><?php foreach ($addresses as $a): ?>
        <li class="d-flex gap-2 align-items-center mb-1"><a href="<?= e(((int) $a['https'] === 1 ? 'https://' : 'http://') . $a['domain']) ?>/" target="_blank" rel="noopener noreferrer"><?= e((string) $a['domain']) ?></a><span class="nim-muted"><?= (int) $a['https'] === 1 ? 'HTTPS' : 'HTTP only' ?></span>
            <form method="post" action="<?= e($this->url('mycontainers.unpublish', ['id' => $id, 'link' => (string) $a['id']])) ?>" data-nim-busy data-nim-confirm="Stop <?= e((string) $a['domain']) ?> belonging to this application?"><?= $this->csrfField() ?><button class="btn btn-link btn-sm p-0">Unpublish</button></form></li>
    <?php endforeach; ?></ul>
    <?php endif; ?>
    <?php if (!$suspended && !$busy && (int) $app['running'] === 1): ?>
    <?php ob_start(); ?>
<form method="post" action="<?= e($this->url('mycontainers.publish', ['id' => $id])) ?>" data-nim-busy class="row g-2 align-items-end"><?= $this->csrfField() ?>
        <div class="col-auto"><label class="form-label small" for="domain">Domain or subdomain of yours</label><input class="form-control form-control-sm" id="domain" name="domain" required maxlength="253" placeholder="app.example.com" autocomplete="off"></div>
        <?php if ($canSsl): ?><div class="col-auto"><div class="form-check"><input class="form-check-input" type="checkbox" id="ssl" name="ssl" value="1"><label class="form-check-label small" for="ssl">HTTPS certificate (the domain must already point here)</label></div></div><?php endif; ?>
        <div class="col-auto"><button class="btn btn-primary btn-sm">Publish</button></div>
    </form>
<?= $this->partial('containers/_modal', ['id' => 'm-add-domain', 'title' => 'Publish on a domain', 'button' => 'Add domain', 'icon' => 'plus-lg', 'style' => 'btn-outline-primary', 'body' => (string) ob_get_clean()]) ?>
    <?php if ($app['template'] === 'nextcloud'): ?><p class="small nim-muted mt-2 mb-0">Nextcloud only opens on the addresses entered under “Addresses you will use” when it was deployed.</p><?php endif; ?>
    <?php endif; ?>
</div>
<?php endif; ?>

</div>
<div class="tab-pane fade" id="environment" role="tabpanel">
<?php if (\NimVor\Services\ContainerTemplateCatalog::editableFields((string) $app['template']) === []): ?><p class="small nim-muted">This application has no settings to change after it is deployed. Passwords are changed inside it.</p><?php endif; ?>
<?php $editable = \NimVor\Services\ContainerTemplateCatalog::editableFields((string) $app['template']); ?>
<?php if ($editable !== [] && !$suspended && !$busy): ?>
<div class="nim-panel p-3 mb-3">
    <h2 class="h6">Settings</h2>
    <p class="small nim-muted">Leave a setting empty to keep it. The application restarts; if it does not stay up, the previous settings are put back.</p>
    <?php ob_start(); ?>
<form method="post" action="<?= e($this->url('mycontainers.settings', ['id' => $id])) ?>" data-nim-busy class="row g-2 align-items-end"><?= $this->csrfField() ?>
        <?php foreach ($editable as $f): $k = (string) $f['key']; ?>
        <div class="col-md-6"><label class="form-label small" for="s-<?= e($k) ?>"><?= e((string) $f['label']) ?></label>
            <?php if ($f['type'] === 'select'): ?><select class="form-select form-select-sm" id="s-<?= e($k) ?>" name="f_<?= e($k) ?>"><option value="">Keep as it is</option><?php foreach ((array) $f['options'] as $ov => $ol): ?><option value="<?= e((string) $ov) ?>"><?= e((string) $ol) ?></option><?php endforeach; ?></select>
            <?php else: ?><input class="form-control form-control-sm font-monospace" id="s-<?= e($k) ?>" name="f_<?= e($k) ?>" autocomplete="off" spellcheck="false">
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
        <div class="col-12"><button class="btn btn-sm btn-outline-primary">Apply settings</button></div>
    </form>
<?= $this->partial('containers/_modal', ['id' => 'm-settings', 'title' => 'Change settings', 'button' => 'Change settings', 'icon' => 'sliders', 'style' => 'btn-outline-primary', 'body' => (string) ob_get_clean()]) ?>
</div>
<?php endif; ?>

</div>
<div class="tab-pane fade" id="logs" role="tabpanel">
<?php if ($live['log'] === '' && $search === ''): ?><p class="small nim-muted">No output yet.</p><?php endif; ?>
<?php if ($live['log'] !== '' || $search !== ''): ?>
<div class="nim-panel p-3 mb-3">
    <div class="d-flex justify-content-between align-items-center mb-2"><h2 class="h6 mb-0">Recent output</h2><a class="small" href="<?= e($this->url('mycontainers.logs', ['id' => $id])) ?>">Download</a></div>
    <form method="get" action="#logs" class="row g-2 mb-2"><input type="hidden" name="range" value="<?= e($range) ?>">
        <div class="col-auto"><input class="form-control form-control-sm" type="search" name="q" value="<?= e($search) ?>" maxlength="100" placeholder="Only lines containing…" aria-label="Filter output"></div>
        <div class="col-auto"><select class="form-select form-select-sm" name="lines" aria-label="How many lines"><?php foreach ([200, 1000, 2000] as $n): ?><option value="<?= $n ?>"<?= $n === $lines ? ' selected' : '' ?>>last <?= $n ?> lines</option><?php endforeach; ?></select></div>
        <div class="col-auto"><button class="btn btn-sm btn-outline-secondary">Show</button></div></form>
    <pre class="nim-pre nim-joblog mb-0" tabindex="0" aria-label="Recent output"><?= e($live['log'] !== '' ? $live['log'] : 'No line contains that.') ?></pre>
</div>
<?php endif; ?>

</div>
<div class="tab-pane fade" id="updates" role="tabpanel">
<?php if ($updates['newer'] === []): ?><p class="small nim-muted">No newer approved version is available.</p><?php endif; ?>
<?php if ($updates['newer'] !== [] && !$suspended && !$busy): ?>
<div class="nim-panel p-3 mb-3">
    <h2 class="h6">Update available</h2>
    <p class="small">You run version <?= e($updates['current']) ?>. The application is stopped briefly for a safety backup; if the new version does not stay up, the files and the data are put back as they are now.</p>
    <form method="post" action="<?= e($this->url('mycontainers.update', ['id' => $id])) ?>" data-nim-busy data-nim-confirm="Update <?= e((string) $app['name']) ?>?" class="row g-2"><?= $this->csrfField() ?>
        <div class="col-auto"><select class="form-select form-select-sm" name="version" aria-label="Version"><?php foreach ($updates['newer'] as $v): ?><option value="<?= e($v) ?>"><?= e($v) ?></option><?php endforeach; ?></select></div>
        <div class="col-auto"><button class="btn btn-sm btn-primary">Update</button></div>
    </form>
</div>
<?php endif; ?>

</div>
<div class="tab-pane fade" id="storage" role="tabpanel" data-nim-fragment="<?= e($this->url('mycontainers.storage.panel', ['id' => $id])) ?>"><p class="small nim-muted">Measuring the volumes…</p></div>
<div class="tab-pane fade" id="backups" role="tabpanel" data-nim-fragment="<?= e($this->url('mycontainers.backups.panel', ['id' => $id])) ?>"><p class="small nim-muted">Reading the backups…</p></div>
<div class="tab-pane fade" id="activity" role="tabpanel">
<?php if ($events === []): ?><p class="small nim-muted">Nothing has happened lately.</p><?php endif; ?>
<?php if ($events !== []): ?>
<div class="nim-panel p-3 mb-3"><h2 class="h6">Deployment history</h2>
    <ul class="list-unstyled small mb-0"><?php foreach ($events as $ev): ?><li><?= e(gmdate('Y-m-d H:i', (int) strtotime((string) $ev['created_at']))) ?> UTC · <?= e((string) $ev['kind']) ?> · <?= e((string) ($ev['status'] ?? '') !== '' ? (string) $ev['status'] : 'running') ?></li><?php endforeach; ?></ul>
</div>
<?php endif; ?>

</div>
</div>
</div>
