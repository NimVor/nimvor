<?php
/**
 * The websites that serve a container or application, and the form to publish it on a domain.
 *
 * @var \NimVor\View\View $this
 * @var string $action route name of the publish form
 * @var array<string, mixed> $routeParams
 * @var list<array<string, mixed>> $links
 * @var list<array{port: int, label: string, service: string}> $targets
 * @var list<array<string, mixed>> $candidates existing proxy websites that can be taken over
 * @var bool $canManage
 */
?>
<div class="nim-panel p-3 mb-3">
    <div class="fw-semibold mb-1"><i class="bi bi-globe2 me-1" aria-hidden="true"></i>Websites</div>
    <?php if ($links === []): ?><p class="small nim-muted mb-2">No website serves this yet. It can only be reached from this computer.</p>
    <?php else: ?><ul class="small mb-2"><?php foreach ($links as $l): ?>
        <li><a href="<?= e(($l['https'] ? 'https://' : 'http://') . $l['domain']) ?>" target="_blank" rel="noopener"><?= e((string) $l['domain']) ?></a>
            <span class="nim-muted">→ <?= e((string) $l['scheme']) ?>://127.0.0.1:<?= (int) $l['port'] ?></span>
            <?= $l['https'] ? '<span class="badge text-bg-success">HTTPS</span>' : '<span class="badge text-bg-secondary">HTTP</span>' ?>
            <?php if ($canManage): ?><form method="post" action="<?= e($this->url('containers.sites.unlink', ['id' => (string) $l['id']])) ?>" class="d-inline" data-nim-busy data-nim-confirm="Stop <?= e((string) $l['domain']) ?> from belonging to this? The website itself is kept."><?= $this->csrfField() ?><button class="btn btn-link btn-sm p-0 align-baseline">unlink</button></form><?php endif; ?></li>
    <?php endforeach; ?></ul><?php endif; ?>

    <?php if ($canManage && $targets !== []): ?>
    <?php ob_start(); ?>
<form method="post" action="<?= e($this->url($action, $routeParams)) ?>" data-nim-busy class="row g-2">
        <?= $this->csrfField() ?>
        <div class="col-12 small">
            <div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="mode" id="pub-new" value="new" checked><label class="form-check-label" for="pub-new">New website</label></div>
            <?php if ($candidates !== []): ?><div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="mode" id="pub-existing" value="existing"><label class="form-check-label" for="pub-existing">An existing reverse-proxy website</label></div><?php endif; ?>
        </div>
        <div class="col-md-4"><label class="form-label small" for="pub-domain">Domain</label><input class="form-control form-control-sm" id="pub-domain" name="domain" placeholder="app.example.com" autocomplete="off" maxlength="253"></div>
        <?php if ($candidates !== []): ?><div class="col-md-4"><label class="form-label small" for="pub-site">or website</label><select class="form-select form-select-sm" id="pub-site" name="site_id"><?php foreach ($candidates as $w): ?><option value="<?= (int) $w['id'] ?>"><?= e((string) $w['domain']) ?> (now <?= e((string) $w['proxy_pass']) ?>)</option><?php endforeach; ?></select></div><?php endif; ?>
        <div class="col-md-2"><label class="form-label small" for="pub-port">Port</label><select class="form-select form-select-sm" id="pub-port" name="port"><?php foreach ($targets as $t): ?><option value="<?= (int) $t['port'] ?>"><?= e((string) $t['label']) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><label class="form-label small" for="pub-scheme">It speaks</label><select class="form-select form-select-sm" id="pub-scheme" name="scheme"><option value="http">HTTP</option><option value="https">HTTPS (its own certificate)</option></select></div>
        <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" id="pub-ssl" name="ssl" value="1"><label class="form-check-label small" for="pub-ssl">Get a Let's Encrypt certificate now (the domain must already point to this server)</label></div>
            <div class="form-text">WebSocket connections are passed through. Changing an existing website's target is undone by NimVor if the web server refuses the new configuration.</div></div>
        <div class="col-12"><button class="btn btn-sm btn-outline-primary">Publish on this domain</button></div>
    </form>
<?= $this->partial('containers/_modal', ['id' => 'm-add-domain', 'title' => 'Publish on a domain', 'button' => 'Add domain', 'icon' => 'plus-lg', 'style' => 'btn-outline-primary', 'body' => (string) ob_get_clean()]) ?>
    <?php elseif ($canManage): ?><p class="small nim-muted mb-0">It publishes no port, so there is nothing for a website to reach. Create it with a port (for example 8080:80).</p><?php endif; ?>
</div>
