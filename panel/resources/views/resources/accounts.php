<?php
/**
 * @var \NimVor\View\View $this
 * @var list<array<string, mixed>> $rows
 * @var string $range
 * @var string $sort
 * @var string $q
 * @var bool $faults
 */
$ranges = ['1h' => '1 hour', '4h' => '4 hours', '24h' => '24 hours', '7d' => '7 days', '30d' => '30 days'];
$sorts = ['cpu' => 'CPU', 'memory' => 'Memory', 'io' => 'Disk I/O', 'requests' => 'Requests', 'traffic' => 'Traffic', 'errors' => 'Errors', 'faults' => 'Faults', 'database' => 'Database queries'];
$dash = '—';
$bytes = static fn (?int $b): string => $b === null ? '—' : format_bytes($b, 1);
?>
<?php $this->start(); ?>Resource usage<?php $this->end('title'); ?>
<?php $this->start(); ?>Which accounts (customers) use the most, summed over their websites<?php $this->end('subtitle'); ?>

<p class="small nim-muted">An account is the customer who owns websites. Its figures add up what its websites used: CPU is the share of one core over the time measured, memory is the sum of the websites' PHP memory (the highest value is the sum of each website's highest, so it can be more than the account ever used at one moment). Faults are those of the account's limits slice and of its websites, counted once. A dash means nothing was measured, not zero.</p>

<?= $this->partial('resources/_tabs', ['active' => 'accounts']) ?>
<form class="row g-2 align-items-end mb-3" method="get" action="<?= e($this->url('resources.accounts')) ?>">
    <div class="col-auto"><label class="form-label small mb-0" for="a-range">Period</label>
        <select class="form-select form-select-sm" id="a-range" name="range"><?php foreach ($ranges as $k => $l): ?><option value="<?= e($k) ?>"<?= $range === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
    <div class="col-auto"><label class="form-label small mb-0" for="a-sort">Sort by</label>
        <select class="form-select form-select-sm" id="a-sort" name="sort"><?php foreach ($sorts as $k => $l): ?><option value="<?= e($k) ?>"<?= $sort === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
    <div class="col-auto"><label class="form-label small mb-0" for="a-q">Account</label>
        <input class="form-control form-control-sm" id="a-q" name="q" value="<?= e($q) ?>" placeholder="part of a name"></div>
    <div class="col-auto form-check ms-2 mb-1"><input class="form-check-input" type="checkbox" id="a-f" name="faults" value="1"<?= $faults ? ' checked' : '' ?>><label class="form-check-label small" for="a-f">Only with faults</label></div>
    <div class="col-auto"><button class="btn btn-sm btn-primary">Show</button></div>
</form>

<?php if ($rows === []): ?>
    <div class="card"><div class="card-body text-body-secondary">Nothing has been recorded for any account in this period yet. Samples are taken with every monitoring pass, for websites that have PHP workers or an access log.</div></div>
<?php else: ?>
<div class="card"><div class="table-responsive">
    <table class="table table-sm align-middle mb-0 nim-table">
        <thead><tr><th>Account</th><th class="text-end">Websites</th><th class="text-end">CPU</th><th class="text-end">Memory (peak)</th><th class="text-end">Disk I/O</th><th class="text-end">Requests</th><th class="text-end">DB queries</th><th class="text-end">Traffic sent</th><th class="text-end">4xx / 5xx</th><th>Limits</th><th class="text-end">Faults</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
            <tr>
                <td><a href="<?= e($this->url('resources.account', ['id' => $r['id']], ['range' => $range])) ?>"><?= e($r['name']) ?></a><?php if ($r['username'] !== $r['name']): ?><div class="small nim-muted"><?= e($r['username']) ?></div><?php endif; ?></td>
                <td class="text-end"><?= (int) $r['websites'] ?></td>
                <td class="text-end"><?= $r['cpu'] === null ? $dash : e((string) $r['cpu']) . '%' ?><?= $r['cpu_limit'] !== null ? '<div class="small nim-muted">of ' . (int) $r['cpu_limit'] . '%</div>' : '' ?></td>
                <td class="text-end"><?= $bytes($r['mem_max']) ?><?= $r['mem_limit'] !== null ? '<div class="small nim-muted">limit ' . e(format_bytes((int) $r['mem_limit'], 0)) . '</div>' : '' ?></td>
                <td class="text-end"><?= $bytes($r['io_bytes']) ?></td>
                <td class="text-end"><?= $r['requests'] === null ? $dash : e(number_format((int) $r['requests'])) ?></td>
                <td class="text-end"><?= $r['db_queries'] === null ? $dash : e(number_format((int) $r['db_queries'])) ?></td>
                <td class="text-end"><?= $bytes($r['bytes_sent']) ?></td>
                <td class="text-end"><?= $r['errors'] === null ? $dash : e(number_format((int) $r['errors'])) ?></td>
                <td class="small"><?php if (!$r['has_slice']): ?><span class="nim-muted">no limits</span><?php elseif ($r['slice_mem_pct'] !== null): ?>memory now <?= e((string) $r['slice_mem_pct']) ?>%<?php else: ?>limits set<?php endif; ?></td>
                <td class="text-end"><?= (int) $r['faults'] > 0 ? '<span class="badge text-bg-danger">' . (int) $r['faults'] . '</span>' : '0' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div></div>
<?php endif; ?>
