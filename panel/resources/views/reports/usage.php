<?php
/**
 * Hosting → Usage report.
 *
 * @var \NimVor\View\View $this
 * @var array{columns: list<array{key: string, label: string}>, rows: list<array<string, mixed>>} $report
 * @var string $month
 */
?>
<?php $this->start(); ?>Usage report<?php $this->end('title'); ?>
<?php $this->start(); ?>What each hosting account uses against its plan (bandwidth is for <?= e($month) ?>)<?php $this->end('subtitle'); ?>
<?php $this->start(); ?><a class="btn btn-sm btn-outline-secondary" href="<?= e($this->url('reports.usage_csv')) ?>"><i class="bi bi-download me-1" aria-hidden="true"></i>Download CSV</a><?php $this->end('actions'); ?>

<?php if ($report['rows'] === []): ?>
    <div class="card"><div class="nim-empty-state"><i class="bi bi-bar-chart" aria-hidden="true"></i><div class="fw-medium">No hosting accounts yet</div><div class="small">Customers and resellers appear here once they exist.</div></div></div>
<?php else: ?>
    <div class="card"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
        <thead><tr><th>Account</th><th>Plan</th><th class="text-end">Websites</th><?php foreach ($report['columns'] as $c): ?><th class="text-end"><?= e($c['label']) ?></th><?php endforeach; ?></tr></thead>
        <tbody>
        <?php foreach ($report['rows'] as $r): ?>
            <tr>
                <td class="fw-medium"><?= e($r['username']) ?><?php if ($r['suspended']): ?> <span class="badge text-bg-warning">suspended</span><?php endif; ?><div class="small text-body-secondary"><?= e($r['email']) ?></div></td>
                <td><?= e($r['plan'] !== '' ? $r['plan'] : '—') ?></td>
                <td class="text-end"><?= (int) $r['websites'] ?></td>
                <?php foreach ($report['columns'] as $c): $u = $r['usage'][$c['key']] ?? null; ?>
                    <td class="text-end<?= $u !== null && $u['limit'] > 0 && $u['used'] >= $u['limit'] ? ' text-danger fw-semibold' : '' ?>"><?= $u === null ? '—' : (int) $u['used'] . ' / ' . ($u['limit'] > 0 ? (int) $u['limit'] : '∞') ?></td>
                <?php endforeach; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div></div>
<?php endif; ?>
