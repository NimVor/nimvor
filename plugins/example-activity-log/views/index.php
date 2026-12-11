<?php
/** @var \NimVor\View\View $this */
/** @var list<array<string, mixed>> $rows */
/** @var list<string> $events */
/** @var string $filter */
/** @var array<string, int> $counts */
?>
<?php $this->start(); ?>Website activity<?php $this->end('title'); ?>
<?php $this->start(); ?>Example plugin<?php $this->end('subtitle'); ?>
<div class="d-flex flex-wrap gap-2 mb-3">
    <a class="btn btn-sm <?= $filter === '' ? 'btn-primary' : 'btn-outline-secondary' ?>" href="/plugins/example-activity-log">All</a>
    <?php foreach ($events as $ev): ?>
        <a class="btn btn-sm <?= $filter === $ev ? 'btn-primary' : 'btn-outline-secondary' ?>" href="/plugins/example-activity-log?event=<?= e(rawurlencode($ev)) ?>"><?= e($ev) ?> <span class="badge text-bg-light"><?= (int) ($counts[$ev] ?? 0) ?></span></a>
    <?php endforeach; ?>
</div>
<div class="card">
    <?php if ($rows === []): ?>
        <div class="card-body text-body-secondary">Nothing recorded yet. Create, change or delete a website and it appears here.</div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th>When</th><th>Event</th><th>Website</th><th>Details</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td title="<?= e($r['created_at']) ?>"><?= e(time_ago($r['created_at'])) ?></td>
                        <td><code><?= e($r['event']) ?></code></td>
                        <td><a href="/plugins/example-activity-log/site/<?= (int) $r['website_id'] ?>"><?= e($r['domain']) ?></a></td>
                        <td class="small text-body-secondary"><?= e($r['summary']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
