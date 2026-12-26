<?php
/**
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $app
 * @var string $title
 * @var array{services: list<array<string, mixed>>, log: string} $live
 * @var string|null $error
 * @var list<array<string, mixed>> $addresses
 * @var int|null $webPort
 * @var bool $canSsl
 */
$id = (string) $app['id'];
$suspended = (int) $app['suspended'] === 1;
$busy = in_array($app['status'], ['deploying', 'removing'], true);
?>
<?php $this->start(); ?>My Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?><?= e((string) $app['name']) ?><?php $this->end('title'); ?>

<p class="small"><a href="<?= e($this->url('mycontainers')) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> My Containers</a></p>
<div class="nim-panel p-3 mb-3">
    <p class="mb-2"><?= e($title) ?><?= $app['version'] !== '' ? ' <span class="nim-muted">' . e((string) $app['version']) . '</span>' : '' ?> · <?= (int) $app['containers'] ?> container<?= (int) $app['containers'] === 1 ? '' : 's' ?> · <?= (int) $app['memory_mb'] ?> MB · <?= (int) $app['cpu_percent'] ?>% CPU</p>
    <?php if ($suspended): ?><div class="alert alert-warning small mb-2" role="status">Your provider has suspended this application.</div><?php endif; ?>
    <?php if ($app['status'] === 'deploying'): ?><div class="alert alert-info small mb-2" role="status">Deploying. <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-nim-job-open="<?= e((string) $app['job_id']) ?>">Show progress</button></div><?php endif; ?>
    <?php if ($app['status'] === 'removing'): ?><div class="alert alert-info small mb-2" role="status">Being deleted. <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-nim-job-open="<?= e((string) $app['job_id']) ?>">Show progress</button></div><?php endif; ?>
    <?php if ($app['error'] !== ''): ?><div class="alert alert-danger small mb-2" role="alert"><?= e((string) $app['error']) ?><?= $app['status'] === 'failed' ? ' Delete it to free your plan, then try again.' : '' ?></div><?php endif; ?>
    <?php if ($error !== null): ?><div class="alert alert-danger small mb-2" role="alert"><?= e($error) ?></div><?php endif; ?>
    <?php if (!$suspended && !$busy && (int) $app['deployed'] === 1): ?>
    <div class="d-flex gap-2">
        <?php foreach ((int) $app['running'] === 1 ? ['restart' => 'Restart', 'stop' => 'Stop'] : ['start' => 'Start'] as $verb => $label): ?>
        <form method="post" action="<?= e($this->url('mycontainers.control', ['id' => $id, 'verb' => $verb])) ?>" data-nim-busy><?= $this->csrfField() ?><button class="btn btn-outline-primary btn-sm"><?= e($label) ?></button></form>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>

<?php if ($webPort !== null && (int) $app['deployed'] === 1): ?>
<div class="nim-panel p-3 mb-3">
    <h2 class="h6">Web address</h2>
    <?php if ($addresses === []): ?><p class="small">Not reachable from the internet yet.</p><?php else: ?>
    <ul class="list-unstyled small mb-2"><?php foreach ($addresses as $a): ?>
        <li class="d-flex gap-2 align-items-center mb-1"><a href="<?= e(((int) $a['https'] === 1 ? 'https://' : 'http://') . $a['domain']) ?>/" target="_blank" rel="noopener noreferrer"><?= e((string) $a['domain']) ?></a><span class="nim-muted"><?= (int) $a['https'] === 1 ? 'HTTPS' : 'HTTP only' ?></span>
            <form method="post" action="<?= e($this->url('mycontainers.unpublish', ['id' => $id, 'link' => (string) $a['id']])) ?>" data-nim-busy data-nim-confirm="Stop <?= e((string) $a['domain']) ?> belonging to this application?"><?= $this->csrfField() ?><button class="btn btn-link btn-sm p-0">Unpublish</button></form></li>
    <?php endforeach; ?></ul>
    <?php endif; ?>
    <?php if (!$suspended && !$busy && (int) $app['running'] === 1): ?>
    <form method="post" action="<?= e($this->url('mycontainers.publish', ['id' => $id])) ?>" data-nim-busy class="row g-2 align-items-end"><?= $this->csrfField() ?>
        <div class="col-auto"><label class="form-label small" for="domain">Domain or subdomain of yours</label><input class="form-control form-control-sm" id="domain" name="domain" required maxlength="253" placeholder="app.example.com" autocomplete="off"></div>
        <?php if ($canSsl): ?><div class="col-auto"><div class="form-check"><input class="form-check-input" type="checkbox" id="ssl" name="ssl" value="1"><label class="form-check-label small" for="ssl">HTTPS certificate (the domain must already point here)</label></div></div><?php endif; ?>
        <div class="col-auto"><button class="btn btn-primary btn-sm">Publish</button></div>
    </form>
    <?php if ($app['template'] === 'nextcloud'): ?><p class="small nim-muted mt-2 mb-0">Nextcloud only opens on the addresses entered under “Addresses you will use” when it was deployed.</p><?php endif; ?>
    <?php endif; ?>
</div>
<?php endif; ?>

<p class="small"><a href="<?= e($this->url('mycontainers.storage', ['id' => $id])) ?>">Storage used</a></p>

<?php if ($live['services'] !== []): ?>
<div class="nim-panel table-responsive mb-3"><table class="table table-sm align-middle mb-0">
    <thead><tr><th scope="col">Service</th><th scope="col">State</th></tr></thead>
    <tbody><?php foreach ($live['services'] as $s): ?><tr><td><?= e((string) ($s['name'] ?? '')) ?></td><td><?= e((string) ($s['state'] ?? '')) ?></td></tr><?php endforeach; ?></tbody>
</table></div>
<?php endif; ?>

<?php if ($live['log'] !== ''): ?>
<div class="nim-panel p-3 mb-3">
    <div class="d-flex justify-content-between align-items-center mb-2"><h2 class="h6 mb-0">Recent output</h2><a class="small" href="<?= e($this->url('mycontainers.logs', ['id' => $id])) ?>">Download</a></div>
    <pre class="nim-pre nim-joblog mb-0" tabindex="0" aria-label="Recent output"><?= e($live['log']) ?></pre>
</div>
<?php endif; ?>

<?php if (!$suspended && !$busy): ?>
<div class="nim-panel p-3">
    <h2 class="h6">Delete</h2>
    <p class="small">Removes the application and all its data. This cannot be undone. Websites published for it stay: delete them under Websites.</p>
    <form method="post" action="<?= e($this->url('mycontainers.remove', ['id' => $id])) ?>" data-nim-busy data-nim-confirm="Delete <?= e((string) $app['name']) ?> and all its data?" class="row g-2 align-items-end"><?= $this->csrfField() ?>
        <div class="col-auto"><label class="form-label small" for="confirm-name">Type <span class="font-monospace"><?= e((string) $app['name']) ?></span> to confirm</label><input class="form-control form-control-sm" id="confirm-name" name="confirm_name" required autocomplete="off"></div>
        <div class="col-auto"><button class="btn btn-danger btn-sm">Delete application</button></div>
    </form>
</div>
<?php endif; ?>
