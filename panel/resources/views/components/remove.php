<?php
/**
 * Server → Components → Remove: what removing a service does, what the
 * server holds, what stays on disk, and the confirmation it needs.
 *
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $plan
 */
$id = (string) $plan['id'];
$name = (string) $plan['name'];
$data = array_map('strval', (array) ($plan['data'] ?? []));
$blockers = array_map('strval', (array) ($plan['blockers'] ?? []));
$unknown = (string) ($plan['data_error'] ?? '');
$needsOk = !empty($plan['needs_acceptance']);
?>
<?php $this->start(); ?>Remove <?= e($name) ?><?php $this->end('title'); ?>
<?php $this->start(); ?>Takes the programs off this server. Its data and settings stay on disk.<?php $this->end('subtitle'); ?>
<div class="row"><div class="col-lg-8">
<div class="nim-panel p-3 mb-3">
    <div class="fw-semibold mb-2">What will happen</div>
    <ul class="small mb-0">
        <li>Stopped and not started at boot: <span class="font-monospace"><?= e(implode(', ', array_map('strval', (array) $plan['units'])) ?: 'its services') ?></span></li>
        <li>Packages removed: <span class="font-monospace"><?= e(implode(', ', array_map('strval', (array) $plan['packages']))) ?></span>. If other packages need them, nothing is removed and they are named.</li>
        <?php if ((array) $plan['kept'] !== []): ?>
            <li>Stays on disk: <span class="font-monospace"><?= e(implode(', ', array_map('strval', (array) $plan['kept']))) ?></span>. Installing <?= e($name) ?> again finds it; delete it yourself when you are sure it is not needed.</li>
        <?php endif; ?>
        <li>If the removal fails, what was running is started again.</li>
    </ul>
</div>

<?php if ($blockers !== []): ?>
    <div class="alert alert-danger small" role="alert"><strong>It cannot be removed now:</strong> <?= e(implode('; ', $blockers)) ?></div>
<?php else: ?>
<form method="post" action="<?= e($this->url('components.remove', ['id' => $id])) ?>" data-nim-busy>
    <?= $this->csrfField() ?>
    <?php if ($data !== []): ?>
        <div class="alert alert-warning small" role="alert">
            <strong><?= e($name) ?> holds:</strong> <?= e(implode(', ', $data)) ?>.
            After removal the data is still on disk, but nothing on this server can use it. Take a backup first.
        </div>
    <?php elseif ($unknown !== ''): ?>
        <div class="alert alert-warning small" role="alert">
            <strong>What <?= e($name) ?> holds could not be checked</strong> (<?= e($unknown) ?>), so it is treated as holding data. Take a backup first.
        </div>
    <?php endif; ?>
    <?php if ($needsOk): ?>
        <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" name="accept_data" value="1" id="accept-data" required>
            <label class="form-check-label small" for="accept-data">I have a backup, and I accept that the data stays on disk but cannot be used.</label>
        </div>
    <?php endif; ?>
    <label class="form-label small" for="confirm">Type <code><?= e($id) ?></code> to confirm</label>
    <input class="form-control mb-3" id="confirm" name="confirm" autocomplete="off" required pattern="<?= e($id) ?>" style="max-width:22rem">
    <button class="btn btn-danger"><span class="spinner-border spinner-border-sm d-none me-1" aria-hidden="true"></span>Remove <?= e($name) ?></button>
    <a class="btn btn-outline-secondary ms-2" href="<?= e($this->url('components')) ?>">Cancel</a>
</form>
<?php endif; ?>
</div></div>
