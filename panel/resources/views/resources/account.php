<?php
/**
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $info
 * @var string $range
 * @var list<array<string, mixed>> $sites
 * @var list<array<string, mixed>> $events
 * @var array<string, mixed>|null $total
 */
$id = (int) $info['id'];
$slice = $info['slice'];
$ranges = ['1h' => '1 hour', '4h' => '4 hours', '24h' => '24 hours', '7d' => '7 days', '30d' => '30 days'];
$series = $this->url('resources.account.series', ['id' => $id]);
$charts = [
    ['site_cpu', 'CPU', 'CPU time of all the account\'s websites\' PHP workers, as a share of one core, against the account\'s CPU limit where it has one.'],
    ['site_mem', 'Memory', 'Memory of the account\'s websites\' PHP workers added together, against the account\'s memory limit where it has one.'],
    ['site_io', 'Disk I/O', 'Bytes the account\'s PHP workers read and wrote.'],
    ['site_dbq', 'Database queries', 'Statements run by the database users of the account\'s websites per minute (needs the per-user database statistics).'],
    ['site_req', 'Requests', 'Requests per minute across the account\'s websites, from their access logs.'],
    ['site_traffic', 'Traffic', 'Response bytes sent to visitors per second.'],
    ['site_err', 'Errors', 'Responses with status 5xx and 4xx per minute.'],
];
$bytes = static fn (mixed $b): string => $b === null ? '—' : format_bytes((int) $b, 1);
$kinds = [
    'oom_kill' => 'Processes killed for lack of memory', 'memory_limit' => 'Memory limit reached', 'cpu_throttled' => 'CPU throttled',
    'memory_pressure' => 'Memory pressure', 'cpu_near_limit' => 'CPU close to its limit', 'memory_near_limit' => 'Memory close to its limit', 'processes_near_limit' => 'Processes close to their limit',
];
?>
<?php $this->start(); ?><?= e($info['name']) ?><?php $this->end('title'); ?>
<?php $this->start(); ?>Resource usage of the account, summed over its <?= (int) $info['websites'] ?> website<?= (int) $info['websites'] === 1 ? '' : 's' ?><?php $this->end('subtitle'); ?>

<?= $this->partial('resources/_tabs', ['active' => 'accounts']) ?>
<div class="d-flex flex-wrap gap-2 align-items-center mb-3">
    <div class="btn-group btn-group-sm" role="group" aria-label="Period">
        <?php foreach ($ranges as $k => $l): ?><a class="btn btn-outline-secondary<?= $range === $k ? ' active' : '' ?>" href="<?= e($this->url('resources.account', ['id' => $id], ['range' => $k])) ?>"><?= e($l) ?></a><?php endforeach; ?>
    </div>
    <a class="small" href="<?= e($this->url('resources.accounts', [], ['range' => $range])) ?>">&larr; All accounts</a>
</div>

<div class="row g-3 mb-3">
    <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body"><div class="small nim-muted">CPU (period)</div><div class="fs-4"><?= $total === null || $total['cpu'] === null ? '—' : e((string) $total['cpu']) . '%' ?></div></div></div></div>
    <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body"><div class="small nim-muted">Memory (highest, summed)</div><div class="fs-4"><?= $bytes($total['mem_max'] ?? null) ?></div></div></div></div>
    <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body"><div class="small nim-muted">Requests (period)</div><div class="fs-4"><?= $total === null || $total['requests'] === null ? '—' : e(number_format((int) $total['requests'])) ?></div></div></div></div>
    <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body"><div class="small nim-muted">Faults (period)</div><div class="fs-4"><?= (int) ($total['faults'] ?? 0) ?></div></div></div></div>
</div>

<div class="row g-3 mb-3" data-chart-scope>
    <?php foreach ($charts as [$metric, $title, $help]): ?>
    <div class="col-lg-6"><div class="card h-100"><div class="card-body">
        <div class="fw-semibold"><?= e($title) ?><?= $this->hint($help, $title) ?></div>
        <div data-nim-chart data-metric="<?= e($metric) ?>" data-series-url="<?= e($series) ?>" data-fixed-range="<?= e($range) ?>" data-height="150"></div>
    </div></div></div>
    <?php endforeach; ?>
</div>

<div class="card mb-3">
    <div class="card-header"><i class="bi bi-speedometer me-1"></i>The account's limits</div>
    <div class="card-body">
    <?php if ($slice === null): ?>
        <p class="mb-0 text-body-secondary">This account has no resource limits (no cgroup slice), so there is no kernel-enforced slice to report. The figures above are those of its websites' PHP workers.</p>
    <?php else: ?>
        <div class="row g-3">
            <div class="col-6 col-lg-3"><div class="small nim-muted">Memory now / limit</div><div><?= $bytes($slice['mem_bytes']) ?> / <?= $slice['mem_limit_mb'] === null ? 'none' : e(format_bytes((int) $slice['mem_limit_mb'] * 1048576, 0)) ?></div></div>
            <div class="col-6 col-lg-3"><div class="small nim-muted">CPU limit</div><div><?= $slice['cpu_limit_pct'] === null ? 'none' : (int) $slice['cpu_limit_pct'] . '%' ?></div></div>
            <div class="col-6 col-lg-3"><div class="small nim-muted">Processes now / limit</div><div><?= $slice['tasks'] === null ? '—' : (int) $slice['tasks'] ?> / <?= $slice['tasks_limit'] === null ? 'none' : (int) $slice['tasks_limit'] ?></div></div>
            <div class="col-6 col-lg-3"><div class="small nim-muted">Latest sample</div><div><?= e(gmdate('Y-m-d H:i', (int) $slice['taken_at'])) ?> UTC</div></div>
        </div>
    <?php endif; ?>
    </div>
</div>

<div class="card mb-3">
    <div class="card-header"><i class="bi bi-globe me-1"></i>Websites of this account</div>
    <?php if ($sites === []): ?><div class="card-body text-body-secondary">Nothing has been recorded for the account's websites in this period.</div><?php else: ?>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0 nim-table">
        <thead><tr><th>Website</th><th class="text-end">CPU</th><th class="text-end">Memory (peak)</th><th class="text-end">Disk I/O</th><th class="text-end">Requests</th><th class="text-end">DB queries</th><th class="text-end">Traffic sent</th><th class="text-end">Faults</th></tr></thead>
        <tbody>
        <?php foreach ($sites as $r): ?>
            <tr>
                <td><a href="<?= e($this->url('sites.resources', ['id' => $r['id']], ['range' => $range])) ?>"><?= e($r['domain']) ?></a></td>
                <td class="text-end"><?= $r['cpu'] === null ? '—' : e((string) $r['cpu']) . '%' ?></td>
                <td class="text-end"><?= $bytes($r['mem_max']) ?></td>
                <td class="text-end"><?= $bytes($r['io_bytes']) ?></td>
                <td class="text-end"><?= $r['requests'] === null ? '—' : e(number_format((int) $r['requests'])) ?></td>
                <td class="text-end"><?= $r['db_queries'] === null ? '—' : e(number_format((int) $r['db_queries'])) ?></td>
                <td class="text-end"><?= $bytes($r['bytes_sent']) ?></td>
                <td class="text-end"><?= (int) $r['faults'] > 0 ? '<span class="badge text-bg-danger">' . (int) $r['faults'] . '</span>' : '0' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</div>

<div class="card mb-3">
    <div class="card-header"><i class="bi bi-exclamation-triangle me-1"></i>Faults and warnings</div>
    <?php if ($events === []): ?><div class="card-body text-body-secondary">No faults or warnings in this period.</div><?php else: ?>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0 nim-table">
        <thead><tr><th>What</th><th>Website</th><th>Last</th><th class="text-end">Times</th></tr></thead>
        <tbody>
        <?php foreach ($events as $e): ?>
            <tr>
                <td><span class="badge text-bg-<?= $e['severity'] === 'fault' ? 'danger' : 'warning' ?>"><?= $e['severity'] === 'fault' ? 'Fault' : 'Warning' ?></span> <?= e($kinds[$e['kind']] ?? (string) $e['kind']) ?></td>
                <td><?= e((string) ($e['domain'] ?? 'whole account')) ?></td>
                <td><?= e(gmdate('Y-m-d H:i', (int) $e['last_at'])) ?> UTC</td>
                <td class="text-end"><?= (int) $e['occurrences'] ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</div>
