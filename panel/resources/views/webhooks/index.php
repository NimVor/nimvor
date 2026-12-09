<?php
/**
 * Administration → Webhooks.
 *
 * @var \NimVor\View\View $this
 * @var list<array<string, mixed>> $endpoints
 * @var list<array<string, mixed>> $deliveries
 * @var array<string, string> $events
 * @var ?array{id: int, secret: string} $secret
 */
$secret ??= null;
?>
<?php $this->start(); ?>Webhooks<?php $this->end('title'); ?>
<?php $this->start(); ?>Send account events to a billing system or other automation<?php $this->end('subtitle'); ?>

<?php if ($secret !== null): ?>
    <div class="alert alert-warning">
        <div class="fw-semibold mb-1"><i class="bi bi-key me-1" aria-hidden="true"></i>Secret for the new address (shown only once)</div>
        <code class="user-select-all"><?= e($secret['secret']) ?></code>
        <div class="small mt-1">The receiver checks each delivery with it: <code>X-NimVor-Signature: sha256=HMAC-SHA256(secret, timestamp + "." + body)</code>, where the timestamp is the <code>X-NimVor-Timestamp</code> header.</div>
    </div>
<?php endif; ?>

<div class="card mb-3">
    <div class="card-header"><i class="bi bi-plus-circle me-1" aria-hidden="true"></i>Add an address</div>
    <form method="post" action="<?= e($this->url('webhooks.store')) ?>" class="card-body" data-nim-busy>
        <?= $this->csrfField() ?>
        <label class="form-label" for="wh-url">Address (https only, public)</label>
        <input class="form-control mb-3" id="wh-url" name="url" type="url" placeholder="https://billing.example.com/hooks/nimvor" required maxlength="500">
        <div class="fw-medium small mb-1">Events <span class="text-body-secondary fw-normal">(none ticked = all)</span></div>
        <div class="row g-1 mb-3">
            <?php foreach ($events as $key => $label): ?>
                <div class="col-md-6"><div class="form-check"><input class="form-check-input" type="checkbox" name="events[]" value="<?= e($key) ?>" id="wh-ev-<?= e($key) ?>"><label class="form-check-label small" for="wh-ev-<?= e($key) ?>"><code><?= e($key) ?></code> — <?= e($label) ?></label></div></div>
            <?php endforeach; ?>
        </div>
        <button class="btn btn-primary" type="submit">Add address</button>
    </form>
</div>

<?php if ($endpoints === []): ?>
    <div class="card mb-3"><div class="nim-empty-state"><i class="bi bi-broadcast" aria-hidden="true"></i><div class="fw-medium">No webhook addresses yet</div><div class="small">Add one above to be told when accounts are created, suspended or terminated.</div></div></div>
<?php else: ?>
    <div class="card mb-3"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
        <thead><tr><th>Address</th><th>Events</th><th>Last answer</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($endpoints as $e): $id = (int) $e['id']; ?>
            <tr<?= (int) $e['active'] === 1 ? '' : ' class="opacity-50"' ?>>
                <td class="small"><code><?= e((string) $e['url']) ?></code><?php if ((int) $e['active'] !== 1): ?> <span class="badge text-bg-secondary">off</span><?php endif; ?></td>
                <td class="small"><?= $e['event_list'] === ['*'] ? 'all events' : e(implode(', ', $e['event_list'])) ?></td>
                <td class="small"><?= $e['last_at'] === null ? '—' : 'HTTP ' . e((string) $e['last_status']) . ' · ' . e(substr((string) $e['last_at'], 0, 16)) ?></td>
                <td class="text-end text-nowrap">
                    <form class="d-inline" method="post" action="<?= e($this->url('webhooks.test', ['id' => $id])) ?>"><?= $this->csrfField() ?><button class="btn btn-sm btn-outline-secondary">Send test</button></form>
                    <form class="d-inline" method="post" action="<?= e($this->url('webhooks.toggle', ['id' => $id])) ?>"><?= $this->csrfField() ?><input type="hidden" name="on" value="<?= (int) $e['active'] === 1 ? '0' : '1' ?>"><button class="btn btn-sm btn-outline-secondary"><?= (int) $e['active'] === 1 ? 'Turn off' : 'Turn on' ?></button></form>
                    <form class="d-inline" method="post" action="<?= e($this->url('webhooks.delete', ['id' => $id])) ?>" data-nim-confirm="Remove this address? Deliveries still waiting for it are dropped."><?= $this->csrfField() ?><button class="btn btn-sm btn-outline-danger" title="Remove"><i class="bi bi-trash"></i></button></form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div></div>
<?php endif; ?>

<?php if ($deliveries !== []): ?>
    <div class="card">
        <div class="card-header"><i class="bi bi-clock-history me-1" aria-hidden="true"></i>Recent deliveries</div>
        <div class="table-responsive"><table class="table table-sm align-middle mb-0">
            <thead><tr><th>When</th><th>Event</th><th>Address</th><th>Status</th><th>Tries</th></tr></thead>
            <tbody>
            <?php foreach ($deliveries as $d): ?>
                <tr>
                    <td class="small text-nowrap"><?= e(substr((string) $d['created_at'], 0, 16)) ?></td>
                    <td class="small"><code><?= e((string) $d['event']) ?></code></td>
                    <td class="small text-truncate"><?= e((string) $d['url']) ?></td>
                    <td><?= $this->statusBadge($d['status'] === 'delivered' ? 'active' : ($d['status'] === 'pending' ? 'activating' : 'failed'), (string) $d['status']) ?><?php if ($d['error'] !== ''): ?><div class="small text-danger"><?= e((string) $d['error']) ?></div><?php endif; ?></td>
                    <td class="small"><?= (int) $d['attempts'] ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    </div>
<?php endif; ?>
