<?php
/**
 * @var \NimVor\View\View $this
 * @var list<array<string, mixed>> $servers
 * @var array<string, mixed> $totals
 * @var list<array<string, mixed>> $alerts
 */

use NimVor\Services\FleetService;

$bar = static function (?float $v, float $warn = 80, float $crit = 92): string {
    if ($v === null) {
        return '<span class="text-body-secondary">—</span>';
    }
    $cls = $v >= $crit ? 'bg-danger' : ($v >= $warn ? 'bg-warning' : 'bg-success');
    return '<div class="d-flex align-items-center gap-2"><div class="progress nim-progress-thin flex-grow-1" role="progressbar" aria-label="Use" aria-valuenow="' . (int) round($v) . '" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar ' . $cls . '" data-width="' . (int) round(min(100, $v)) . '"></div></div><span class="small text-nowrap">' . number_format($v, 0) . '%</span></div>';
};
$labels = ['online' => 'online', 'offline' => 'unreachable', 'timeout' => 'timed out', 'auth_failed' => 'authentication failed', 'certificate_mismatch' => 'certificate mismatch', 'refused' => 'refused', 'version_mismatch' => 'version mismatch'];
?>
<?php $this->start(); ?>Fleet overview<?php $this->end('title'); ?>
<?php $this->start(); ?>Every server NimVor manages, at a glance<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>
<form method="post" action="<?= e($this->url('servers.overview.check')) ?>" class="d-inline" data-nim-busy><?= $this->csrfField() ?><button class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-repeat me-1"></i>Check all now</button></form>
<a class="btn btn-sm btn-primary" href="<?= e($this->url('servers')) ?>"><i class="bi bi-diagram-3 me-1"></i>Manage servers</a>
<?php $this->end('actions'); ?>

<div class="row g-3 mb-3">
    <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body">
        <div class="small text-body-secondary">Servers</div>
        <div class="fs-3 fw-semibold"><?= (int) $totals['online'] ?> <span class="fs-6 text-body-secondary">of <?= (int) $totals['servers'] ?> online</span></div>
        <?php if ((int) $totals['attention'] > 0): ?><div class="small text-danger"><?= (int) $totals['attention'] ?> need attention</div><?php else: ?><div class="small text-success">All well</div><?php endif; ?>
    </div></div></div>
    <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body">
        <div class="small text-body-secondary">Websites</div>
        <div class="fs-3 fw-semibold"><?= (int) $totals['websites'] ?></div>
        <div class="small text-body-secondary">on all servers</div>
    </div></div></div>
    <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body">
        <div class="small text-body-secondary">Open alerts</div>
        <div class="fs-3 fw-semibold"><?= (int) $totals['critical'] + (int) $totals['warning'] ?></div>
        <div class="small"><span class="<?= (int) $totals['critical'] > 0 ? 'text-danger' : 'text-body-secondary' ?>"><?= (int) $totals['critical'] ?> critical</span> · <span class="text-body-secondary"><?= (int) $totals['warning'] ?> other</span></div>
    </div></div></div>
    <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body">
        <div class="small text-body-secondary">Average CPU · memory</div>
        <div class="fs-3 fw-semibold"><?= $totals['cpu'] === null ? '—' : number_format((float) $totals['cpu'], 0) . '%' ?> · <?= $totals['mem'] === null ? '—' : number_format((float) $totals['mem'], 0) . '%' ?></div>
        <div class="small text-body-secondary">of the servers reporting now</div>
    </div></div></div>
</div>

<div class="card mb-3">
    <div class="table-responsive"><table class="table align-middle mb-0">
        <thead><tr><th>Server</th><th>Status</th><th>CPU (24 h)</th><th>Memory</th><th>Disk</th><th class="text-end">Load</th><th class="text-end">Services</th><th class="text-end">Websites</th><th class="text-end">Alerts</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($servers as $s): ?>
            <tr class="<?= $s['problems'] !== [] ? 'table-warning' : '' ?>">
                <td><strong><?= e($s['name']) ?></strong>
                    <div class="small text-body-secondary"><?= $s['kind'] === 'local' ? 'this machine' : e($s['url']) ?><?= $s['agent_version'] !== '' ? ' · agent ' . e($s['agent_version']) : '' ?></div></td>
                <td><?= $s['kind'] === 'local' ? $this->statusBadge('active', 'local') : $this->statusBadge($s['status'] === 'online' ? 'active' : ($s['status'] === 'version_mismatch' ? 'warning' : 'error'), $labels[(string) $s['status']] ?? (string) $s['status']) ?>
                    <?php foreach ($s['problems'] as $p): ?><div class="small text-danger"><?= e($p) ?></div><?php endforeach; ?>
                    <?php if ($s['age'] !== null): ?><div class="small text-body-secondary">sample <?= $s['age'] < 90 ? 'just now' : e((string) intdiv((int) $s['age'], 60)) . ' min ago' ?></div><?php endif; ?></td>
                <td class="nim-fleet-cell">
                    <?= $bar($s['cpu']) ?>
                    <?php $pts = FleetService::sparkline($s['history']); if ($pts !== ''): ?><svg class="nim-fleet-spark" viewBox="0 0 120 28" width="120" height="28" role="img" aria-label="CPU use over the last 24 hours"><polyline fill="none" stroke="currentColor" stroke-width="1.5" points="<?= e($pts) ?>"/></svg><?php endif; ?></td>
                <td class="nim-fleet-cell"><?= $bar($s['mem']) ?></td>
                <td class="nim-fleet-cell"><?= $bar($s['disk'], 80, 92) ?></td>
                <td class="text-end"><?= $s['load1'] === null ? '—' : e(number_format((float) $s['load1'], 2)) ?></td>
                <td class="text-end"><?= $s['svc_total'] === null ? '—' : e((string) $s['svc_up']) . '/' . e((string) $s['svc_total']) ?></td>
                <td class="text-end"><?= (int) $s['websites'] ?></td>
                <td class="text-end"><?php if ((int) $s['critical'] > 0): ?><span class="badge text-bg-danger"><?= (int) $s['critical'] ?></span> <?php endif; ?><?php if ((int) $s['warning'] > 0): ?><span class="badge text-bg-warning"><?= (int) $s['warning'] ?></span><?php endif; ?><?= (int) $s['critical'] + (int) $s['warning'] === 0 ? '<span class="text-body-secondary">0</span>' : '' ?></td>
                <td class="text-end text-nowrap">
                    <form method="post" action="<?= e($this->url('servers.switch')) ?>" class="d-inline"><?= $this->csrfField() ?><input type="hidden" name="server_id" value="<?= (int) $s['id'] ?>"><button class="btn btn-sm btn-outline-primary" title="Work on this server">Open</button></form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</div>

<?php if ($alerts !== []): ?>
<div class="card">
    <div class="card-header"><i class="bi bi-bell me-1"></i>Open alerts on all servers</div>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0">
        <thead><tr><th>Server</th><th>Severity</th><th>What</th><th>Since</th></tr></thead>
        <tbody>
        <?php foreach ($alerts as $a): ?>
            <tr><td><?= e($a['server']) ?></td>
                <td><?= $this->statusBadge($a['severity'] === 'critical' ? 'error' : 'warning', (string) $a['severity']) ?></td>
                <td><?= e($a['message']) ?></td>
                <td class="small text-body-secondary"><?= e(time_ago((string) $a['first_seen'])) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</div>
<?php endif; ?>
<p class="small text-body-secondary mt-3 mb-0">The figures come from the scheduler's metrics pass for each server (about every minute) and from the status check of each remote server; the page asks no server anything. “Open” switches the panel to that server, like the selector at the top.</p>
