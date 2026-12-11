<?php
/** @var \NimVor\View\View $this */
/** @var list<array<string, mixed>> $events */
/** @var bool $webhook */
?>
<?php $this->start(); ?>Backup history<?php $this->end('title'); ?>
<?php $this->start(); ?>Example plugin<?php $this->end('subtitle'); ?>
<?php if ($this->can('plugin.example-backup-notifier.edit')): ?>
    <?php $this->start(); ?><a class="btn btn-sm btn-outline-secondary" href="/plugins/example-backup-notifier/settings"><i class="bi bi-gear me-1"></i>Webhook</a><?php $this->end('actions'); ?>
<?php endif; ?>
<div class="card">
    <?php if ($events === []): ?>
        <div class="card-body text-body-secondary">No backup has finished since this plugin was enabled.<?= $webhook ? '' : ' Set a webhook to be told when one fails.' ?></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th>When</th><th>Website</th><th>Result</th><th>Detail</th><th>Webhook</th></tr></thead>
                <tbody>
                <?php foreach ($events as $ev): ?>
                    <tr>
                        <td title="<?= e($ev['created_at']) ?>"><?= e(time_ago($ev['created_at'])) ?></td>
                        <td><?= e($ev['domain'] !== '' ? $ev['domain'] : 'server') ?></td>
                        <td><?= $ev['outcome'] === 'failed' ? '<span class="badge text-bg-danger">failed</span>' : '<span class="badge text-bg-success">completed</span>' ?></td>
                        <td class="small"><?= e($ev['detail']) ?></td>
                        <td><?= (int) $ev['notified'] === 1 ? 'sent' : '–' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($this->can('plugin.example-backup-notifier.edit')): ?>
            <div class="card-footer">
                <form method="post" action="/plugins/example-backup-notifier/clear" data-nim-confirm="Clear the history?">
                    <?= $this->csrfField() ?><button class="btn btn-sm btn-outline-danger">Clear history</button>
                </form>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>
