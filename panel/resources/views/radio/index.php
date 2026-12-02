<?php
/**
 * @var \NimVor\View\View $this
 * @var list<array<string, mixed>> $streams
 * @var array<string, int|string> $summary
 * @var bool $agentOk
 * @var bool $admin
 */
$unavailable = '<span class="text-body-secondary">Unavailable</span>';
?>
<?php $this->start(); ?>Radio services<?php $this->end('title'); ?>
<?php $this->start(); ?>Your internet radio streams, listeners and embeddable player<?php $this->end('subtitle'); ?>
<?php if (!$agentOk): ?><?= $this->partial('partials/agent_error', ['error' => null]) ?><?php return; endif; ?>

<?php if ($streams === []): ?>
    <div class="nim-panel"><div class="nim-empty-state"><i class="bi bi-broadcast" aria-hidden="true"></i>
        <div>You have no radio service yet.<?= $admin ? ' Create one under <a href="' . e($this->url('streaming')) . '">Streaming</a>.' : ' Ask your hosting provider to set one up for your account.' ?></div></div></div>
<?php else: ?>
<div class="row g-3 mb-3">
    <?php foreach ([
        ['broadcast', 'Radio services', number_format((int) $summary['total'])],
        ['record-circle', 'On air now', number_format((int) $summary['broadcasting'])],
        ['people', 'Listeners now', (int) $summary['listeners_known'] > 0 ? number_format((int) $summary['listeners']) : 'Unavailable'],
        ['cloud-arrow-down', 'Traffic this month', (int) $summary['traffic'] > 0 ? format_bytes((int) $summary['traffic']) : 'Unavailable'],
    ] as [$icon, $label, $value]): ?>
    <div class="col-6 col-xl-3"><div class="nim-stat-card"><i class="bi bi-<?= e($icon) ?>" aria-hidden="true"></i><div><div class="nim-stat-label"><?= e($label) ?></div><div class="nim-stat-value"><?= e((string) $value) ?></div></div></div></div>
    <?php endforeach; ?>
</div>
<div class="row g-3">
    <?php foreach ($streams as $s): $sid = (string) $s['id']; ?>
    <div class="col-lg-6"><div class="card h-100"><div class="card-body">
        <div class="d-flex justify-content-between align-items-start mb-2">
            <div>
                <h2 class="h5 mb-1"><a class="text-reset" href="<?= e($this->url('radio.show', ['id' => $sid])) ?>"><?= e((string) $s['name']) ?></a></h2>
                <span class="badge <?= $s['kind'] === 'icecast' ? 'text-bg-info' : 'text-bg-warning' ?>"><?= $s['kind'] === 'icecast' ? 'Icecast' : 'SHOUTcast' ?></span>
                <span class="small text-body-secondary ms-1"><?= e(strtoupper((string) $s['format'])) ?><?= (int) $s['bitrate_kbps'] > 0 ? ' · ' . (int) $s['bitrate_kbps'] . ' kbps' : '' ?></span>
            </div>
            <?= empty($s['active']) ? $this->statusBadge('inactive', 'Stopped') : (!empty($s['online']) ? $this->statusBadge('active', 'On air') : $this->statusBadge('warning', 'Waiting for the source')) ?>
        </div>
        <dl class="row small mb-3">
            <dt class="col-5">Listeners</dt><dd class="col-7"><?= $s['listeners'] !== null ? number_format((int) $s['listeners']) . ' of ' . number_format((int) $s['max_listeners']) : $unavailable ?></dd>
            <dt class="col-5">Traffic this month</dt><dd class="col-7"><?= $s['month_bytes'] !== null ? e(format_bytes((int) $s['month_bytes'])) : $unavailable ?></dd>
        </dl>
        <a class="btn btn-sm btn-primary" href="<?= e($this->url('radio.show', ['id' => $sid])) ?>">Manage</a>
    </div></div></div>
    <?php endforeach; ?>
</div>
<?php endif; ?>
