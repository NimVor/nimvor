<?php
/** @var \NimVor\View\View $this */
/** @var string $url */
/** @var string|null $error */
$error ??= null;
?>
<?php $this->start(); ?>Backup webhook<?php $this->end('title'); ?>
<?php $this->start(); ?>Example plugin<?php $this->end('subtitle'); ?>
<?php if ($error !== null): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<div class="card"><div class="card-body">
    <form method="post" action="/plugins/example-backup-notifier/settings">
        <?= $this->csrfField() ?>
        <label class="form-label" for="webhook_url">Webhook address</label>
        <input class="form-control mb-2" id="webhook_url" name="webhook_url" type="url" maxlength="500" value="<?= e($url) ?>" placeholder="https://hooks.example.com/…">
        <div class="form-text mb-3">When a backup fails, a JSON message {"text": "…"} is posted here. Leave empty to turn it off.</div>
        <button class="btn btn-primary">Save</button>
        <a class="btn btn-outline-secondary" href="/plugins/example-backup-notifier">Back</a>
    </form>
</div></div>
