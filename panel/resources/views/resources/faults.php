<?php
/**
 * Faults per website and resource for a period. A fault is a limit that was actually hit; a warning is 90 % of a limit.
 *
 * @var \NimVor\View\View $this
 * @var list<array<string, mixed>> $rows
 * @var string $range
 * @var string $mode all, faults or near
 * @var string $q
 */
$ranges = ['1h' => '1 hour', '4h' => '4 hours', '24h' => '24 hours', '7d' => '7 days', '30d' => '30 days'];
$modes = ['all' => 'All websites', 'faults' => 'Only with faults', 'near' => 'Only approaching a limit'];
$cols = ['cpu' => 'CPU', 'memory' => 'Memory', 'oom' => 'Killed (memory)', 'processes' => 'Processes', 'io' => 'Disk wait', 'workers' => 'PHP workers'];
?>
<?php $this->start(); ?>Resource usage<?php $this->end('title'); ?>
<?php $this->start(); ?>Faults and warnings per website<?php $this->end('subtitle'); ?>
<?= $this->partial('resources/_tabs', ['active' => 'faults']) ?>

<p class="small nim-muted">A <strong>fault (F)</strong> is a limit that was actually hit: CPU throttled, the memory limit reached, a process killed for lack of memory, or all of a website's PHP workers busy. A <strong>warning (W)</strong> is 90% of a limit with nothing cut off, requests waiting for a PHP worker, or processes of the account waiting for the disk for at least 20% of a pass (<em>Disk wait</em>: disk contention, which includes waiting because of the account's disk limits; the kernel keeps no separate counter for those). CPU, memory and process events are the hosting account's (its websites share them); PHP worker events are the website's own and need PHP-FPM status switched on. Numbers are how many times it happened in the period.</p>

<form class="row g-2 align-items-end mb-3" method="get" action="<?= e($this->url('resources.faults')) ?>">
    <div class="col-auto"><label class="form-label small mb-0" for="f-range">Timeframe</label>
        <select class="form-select form-select-sm" id="f-range" name="range"><?php foreach ($ranges as $k => $l): ?><option value="<?= e($k) ?>"<?= $range === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
    <div class="col-auto"><label class="form-label small mb-0" for="f-mode">Show</label>
        <select class="form-select form-select-sm" id="f-mode" name="mode"><?php foreach ($modes as $k => $l): ?><option value="<?= e($k) ?>"<?= $mode === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
    <div class="col-auto"><label class="form-label small mb-0" for="f-q">Website</label>
        <input class="form-control form-control-sm" id="f-q" name="q" value="<?= e($q) ?>" placeholder="part of a domain"></div>
    <div class="col-auto"><button class="btn btn-sm btn-primary">Show</button></div>
</form>

<?php if ($rows === []): ?>
    <div class="card"><div class="card-body text-body-secondary"><?= $mode === 'all' ? 'No websites match.' : 'Nothing matches in this period: no website ' . ($mode === 'faults' ? 'hit a limit.' : 'came close to a limit without hitting one.') ?></div></div>
<?php else: ?>
<div class="card"><div class="table-responsive">
    <table class="table table-sm align-middle mb-0 nim-table">
        <thead><tr><th>Website</th><?php foreach ($cols as $l): ?><th class="text-center"><?= e($l) ?></th><?php endforeach; ?><th class="text-end">Faults</th><th class="text-end">Warnings</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
            <tr>
                <td><a href="<?= e($this->url('sites.resources', ['id' => $r['id']], ['range' => $range])) ?>"><?= e($r['domain']) ?></a><?php if (!empty($r['owner'])): ?><div class="small nim-muted"><?= e((string) $r['owner']) ?></div><?php endif; ?></td>
                <?php foreach ($cols as $k => $l): $c = $r['cells'][$k]; ?>
                    <td class="text-center"><?php if ($c['fault'] === 0 && $c['warning'] === 0): ?><span class="text-body-secondary">0</span><?php else: ?>
                        <?php if ($c['fault'] > 0): ?><span class="badge text-bg-danger" title="<?= (int) $c['fault'] ?> fault<?= $c['fault'] === 1 ? '' : 's' ?>"><?= (int) $c['fault'] ?> F</span><?php endif; ?>
                        <?php if ($c['warning'] > 0): ?><span class="badge text-bg-warning" title="<?= (int) $c['warning'] ?> warning<?= $c['warning'] === 1 ? '' : 's' ?>"><?= (int) $c['warning'] ?> W</span><?php endif; ?>
                    <?php endif; ?></td>
                <?php endforeach; ?>
                <td class="text-end"><?= $r['faults'] > 0 ? '<strong class="text-danger">' . (int) $r['faults'] . '</strong>' : '0' ?></td>
                <td class="text-end"><?= (int) $r['warnings'] ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div></div>
<?php endif; ?>
