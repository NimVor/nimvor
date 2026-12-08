<?php
/** @var \NimVor\View\View $this */
/** @var array<string, mixed> $site */
$canManage = $this->can(\NimVor\Security\Permissions::SSL_MANAGE);
$id = (int) $site['id'];
$st = null;
if ($site['https'] && $cert !== null) {
    $st = !empty($cert['error']) ? 'error' : (!empty($cert['expired']) ? 'expired' : ((int) $cert['days_remaining'] <= $warnDays ? 'expiring' : 'valid'));
}
?>
<?= $this->partial('sites/header', ['site' => $site, 'tab' => 'ssl']) ?>

<?php if ($renewal !== null && empty($renewal['certbot_installed'])): ?>
    <div class="alert alert-warning small"><i class="bi bi-exclamation-triangle me-1"></i>certbot is not installed on this server. Install the <code>certbot</code> package to use Let's Encrypt.</div>
<?php endif; ?>

<?php if (!$site['https'] && in_array((string) ($site['auto_ssl'] ?? ''), ['pending', 'gave_up', 'failed'], true)): ?>
    <div class="alert <?= $site['auto_ssl'] === 'pending' ? 'alert-info' : 'alert-warning' ?> d-flex gap-2 small" role="status">
        <i class="bi bi-<?= $site['auto_ssl'] === 'pending' ? 'hourglass-split' : 'exclamation-triangle' ?>" aria-hidden="true"></i>
        <div><strong>Automatic SSL<?= $site['auto_ssl'] === 'pending' ? '' : ' stopped' ?>:</strong> <?= e((string) $site['auto_ssl_note']) ?>
            <?php if ($site['auto_ssl'] === 'pending'): ?> The certificate is issued automatically once the domain's name servers are this panel's or its address is this server's.<?php endif; ?></div>
    </div>
<?php elseif (($site['auto_ssl'] ?? '') === 'done' && $site['https']): ?>
    <div class="small text-body-secondary mb-2"><i class="bi bi-magic me-1"></i><?= e((string) $site['auto_ssl_note']) ?></div>
<?php endif; ?>
<div class="card mb-3" id="certificate">
    <div class="card-body">
        <div class="d-flex flex-wrap align-items-center gap-3">
            <span class="nim-feature-icon" aria-hidden="true"><i class="bi bi-<?= $site['https'] ? 'shield-lock' : 'shield-exclamation' ?>"></i></span>
            <div class="flex-grow-1 nim-minw-0">
                <?php if (!$site['https']): ?>
                    <div class="fw-semibold">HTTPS is not enabled</div>
                    <div class="small text-body-secondary">Visitors connect without encryption and browsers mark the site “Not secure”.</div>
                <?php elseif ($cert === null): ?>
                    <div class="fw-semibold">HTTPS is enabled, but the certificate could not be read</div>
                    <div class="small text-body-secondary">Issue or upload a certificate again below.</div>
                <?php else: ?>
                    <div class="fw-semibold">
                        <?php if ($st === 'valid'): ?><span class="nim-state is-ok">Secure</span><?php elseif ($st === 'expiring'): ?><span class="nim-state is-warn">Expires soon</span><?php else: ?><span class="nim-state is-error"><?= $st === 'expired' ? 'Expired' : 'Certificate problem' ?></span><?php endif; ?>
                        <span class="fw-normal text-body-secondary small ms-2"><?= $site['ssl_mode'] === 'letsencrypt' ? "Let's Encrypt" : 'Uploaded certificate' ?> · expires <?= e(gmdate('Y-m-d', (int) strtotime((string) $cert['not_after']))) ?> (<?= (int) $cert['days_remaining'] ?> days)</span>
                    </div>
                    <div class="small text-body-secondary">Covers <?= e(implode(', ', (array) ($cert['dns_names'] ?? []))) ?></div>
                <?php endif; ?>
            </div>
            <?php if ($canManage && !$site['https']): ?>
                <a class="btn btn-primary" href="#issue"><i class="bi bi-magic me-1"></i>Install free certificate</a>
            <?php elseif ($canManage && $site['ssl_mode'] === 'letsencrypt'): ?>
                <form method="post" action="<?= e($this->url('sites.ssl.renew', ['id' => $id])) ?>" data-nim-busy><?= $this->csrfField() ?><button class="btn btn-sm btn-outline-secondary"><span class="spinner-border spinner-border-sm d-none" aria-hidden="true"></span> Renew now</button></form>
            <?php endif; ?>
        </div>
        <?php if ($site['https'] && $cert !== null): ?>
            <dl class="nim-dl small mt-3 mb-0">
                <dt>Issuer</dt><dd><?= e($cert['issuer'] ?? '') ?></dd>
                <dt>Auto-renewal</dt><dd><?= $site['ssl_mode'] === 'letsencrypt' ? (!empty($renewal['timer_active']) ? $this->statusBadge('active', 'active (' . e($renewal['method']) . ')') : $this->statusBadge('warning', 'not scheduled')) : '<span class="text-body-secondary">manual (uploaded certificate)</span>' ?></dd>
            </dl>
        <?php endif; ?>
    </div>
</div>

<div class="row g-3">
    <?php if ($canManage): ?>
    <div class="col-lg-6">
        <div class="card mb-3" id="issue">
            <div class="card-header"><i class="bi bi-magic me-1"></i><?= $site['https'] ? 'Re-issue with' : 'Free certificate from' ?> Let's Encrypt</div>
            <div class="card-body">
                <form method="post" action="<?= e($this->url('sites.ssl.issue', ['id' => $id])) ?>" data-nim-busy>
                    <?= $this->csrfField() ?>
                    <p class="small mb-2"><i class="bi bi-envelope me-1 text-body-secondary" aria-hidden="true"></i>Expiry notices from Let's Encrypt go to <?= $defaultEmail !== '' ? '<strong>' . e($defaultEmail) . '</strong>' : 'nobody (your account has no email address)' ?>, the email address of your account.</p>
                    <?php if ($site['aliases'] !== []): ?>
                        <div class="form-check small"><input type="hidden" name="include_aliases" value="0"><input class="form-check-input" type="checkbox" name="include_aliases" value="1" id="le-al" checked><label class="form-check-label" for="le-al">Include aliases (<?= e(implode(', ', $site['aliases'])) ?>)</label></div>
                    <?php endif; ?>
                    <div class="form-check small mb-3"><input class="form-check-input" type="checkbox" name="staging" value="1" id="le-st"><label class="form-check-label" for="le-st">Use the staging environment (test, untrusted certificate)</label></div>
                    <button class="btn btn-sm btn-primary" type="submit"><span class="spinner-border spinner-border-sm d-none me-1" aria-hidden="true"></span>Issue certificate</button>
                </form>
            </div>
        </div>
        <div class="card mb-3" id="wildcard">
            <div class="card-header"><i class="bi bi-asterisk me-1"></i>Wildcard certificate (<code>*.<?= e($site['domain']) ?></code>)</div>
            <div class="card-body">
                <?php if ($wildcard['active']): ?>
                    <p class="small mb-2"><span class="nim-state is-ok">Active</span> This website has a certificate for <code><?= e($site['domain']) ?></code> and <code>*.<?= e($site['domain']) ?></code>. It renews on its own, with the same DNS.</p>
                <?php endif; ?>
                <p class="small text-body-secondary mb-2">One certificate for the domain and every subdomain (<code>shop.<?= e($site['domain']) ?></code>, <code>blog.<?= e($site['domain']) ?></code>, …), including subdomains you add later. Let's Encrypt only issues it after a <strong>DNS record</strong> proves you control the domain, so NimVor adds that record for you and removes it afterwards.</p>
                <?php if (!$wildcard['local'] && !$wildcard['cloudflare']): ?>
                    <div class="alert alert-warning small mb-0"><i class="bi bi-exclamation-triangle me-1"></i>NimVor needs to reach the domain's DNS. Either add the zone for <strong><?= e($site['domain']) ?></strong> on the DNS page (and point the domain's name servers to this server), or connect Cloudflare on the Cloudflare page.</div>
                <?php else: ?>
                <form method="post" action="<?= e($this->url('sites.ssl.wildcard', ['id' => $id])) ?>" data-nim-busy>
                    <?= $this->csrfField() ?>
                    <fieldset class="mb-2">
                        <legend class="form-label fs-6">Where is the domain's DNS?</legend>
                        <?php $first = true; foreach (\NimVor\Services\SslService::WILDCARD_DNS as $k => [$label, $help]): $ok = !empty($wildcard[$k]); ?>
                            <div class="form-check mb-1">
                                <input class="form-check-input" type="radio" name="dns" id="wc-<?= e($k) ?>" value="<?= e($k) ?>"<?= $ok ? '' : ' disabled' ?><?= $ok && $first ? ' checked' : '' ?> required>
                                <label class="form-check-label<?= $ok ? '' : ' text-body-secondary' ?>" for="wc-<?= e($k) ?>"><strong><?= e($label) ?></strong><?= $ok ? '' : ' (not available)' ?><span class="d-block small text-body-secondary"><?= e($help) ?></span></label>
                            </div>
                        <?php if ($ok) { $first = false; } endforeach; ?>
                    </fieldset>
                    <div class="form-check small mb-3"><input class="form-check-input" type="checkbox" name="staging" value="1" id="wc-st"><label class="form-check-label" for="wc-st">Use the staging environment (test, untrusted certificate)</label></div>
                    <button class="btn btn-sm btn-primary" type="submit"><span class="spinner-border spinner-border-sm d-none me-1" aria-hidden="true"></span><?= $wildcard['active'] ? 'Issue it again' : 'Issue wildcard certificate' ?></button>
                    <span class="small text-body-secondary ms-2">Takes up to a minute or two.</span>
                </form>
                <?php endif; ?>
            </div>
        </div>
        <?php if ($site['https']): ?>
            <div class="card mb-3" id="https-options">
                <div class="card-header"><i class="bi bi-sliders me-1"></i>HTTPS options</div>
                <div class="card-body">
                    <form method="post" action="<?= e($this->url('sites.ssl.options', ['id' => $id])) ?>" data-nim-busy>
                        <?= $this->csrfField() ?>
                        <div class="form-check form-switch"><input type="hidden" name="force_https" value="0"><input class="form-check-input" type="checkbox" role="switch" name="force_https" value="1" id="o-force"<?= $site['force_https'] ? ' checked' : '' ?>><label class="form-check-label" for="o-force">Redirect HTTP to HTTPS</label></div>
                        <div class="form-check form-switch mb-3"><input type="hidden" name="hsts" value="0"><input class="form-check-input" type="checkbox" role="switch" name="hsts" value="1" id="o-hsts"<?= $site['hsts'] ? ' checked' : '' ?>><label class="form-check-label" for="o-hsts">HSTS (browsers refuse plain HTTP for one year)</label></div>
                        <button class="btn btn-sm btn-primary" type="submit">Save</button>
                    </form>
                </div>
            </div>
        <?php endif; ?>
        <div class="card mb-3" id="security-headers">
            <div class="card-header"><i class="bi bi-shield-check me-1"></i>Security headers</div>
            <div class="card-body">
                <form method="post" action="<?= e($this->url('sites.security_headers', ['id' => $id])) ?>" data-nim-busy>
                    <?= $this->csrfField() ?>
                    <div class="form-check form-switch mb-2"><input type="hidden" name="security_headers" value="0"><input class="form-check-input" type="checkbox" role="switch" name="security_headers" value="1" id="o-headers"<?= !empty($site['security_headers']) ? ' checked' : '' ?>><label class="form-check-label" for="o-headers">Send recommended security headers</label></div>
                    <div class="small text-body-secondary mb-3"><code>Referrer-Policy: strict-origin-when-cross-origin</code>, <code>X-Frame-Options: SAMEORIGIN</code> (the site cannot be framed by others), <code>Permissions-Policy</code> denying camera, microphone, location, payment and USB, and over HTTPS <code>upgrade-insecure-requests</code>. <code>X-Content-Type-Options: nosniff</code> is always sent. No script policy is set, since that breaks many applications.</div>
                    <button class="btn btn-sm btn-primary" type="submit">Save</button>
                </form>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <details class="card mb-3" id="upload-certificate">
            <summary class="card-header"><i class="bi bi-upload me-1"></i>Upload your own certificate</summary>
            <div class="card-body">
                <form method="post" action="<?= e($this->url('sites.ssl.custom', ['id' => $id])) ?>" data-nim-busy>
                    <?= $this->csrfField() ?>
                    <label class="form-label small" for="c-cert">Certificate (PEM)</label>
                    <textarea class="form-control form-control-sm font-monospace mb-2" id="c-cert" name="certificate" rows="3" placeholder="-----BEGIN CERTIFICATE-----"></textarea>
                    <label class="form-label small" for="c-key">Private key (PEM)</label>
                    <textarea class="form-control form-control-sm font-monospace mb-2" id="c-key" name="private_key" rows="3" placeholder="-----BEGIN PRIVATE KEY-----" autocomplete="off"></textarea>
                    <label class="form-label small" for="c-chain">Intermediate chain (optional)</label>
                    <textarea class="form-control form-control-sm font-monospace mb-3" id="c-chain" name="chain" rows="2"></textarea>
                    <button class="btn btn-sm btn-outline-primary" type="submit">Validate and install</button>
                </form>
            </div>
        </details>
        <?php if ($site['https']): ?>
            <div class="card nim-danger-card">
                <div class="card-header"><i class="bi bi-exclamation-octagon me-1"></i>Danger zone</div>
                <div class="card-body">
                    <p class="small text-body-secondary">Turn HTTPS off. Visitors using https:// get errors until it is on again.</p>
                    <form method="post" action="<?= e($this->url('sites.ssl.disable', ['id' => $id])) ?>" data-nim-confirm="Disable HTTPS for <?= e($site['domain']) ?>? Visitors using https:// will get errors.">
                        <?= $this->csrfField() ?>
                        <?php if ($site['ssl_mode'] === 'letsencrypt'): ?><input type="hidden" name="delete_certificate" value="1"><?php endif; ?>
                        <button class="btn btn-sm btn-outline-danger">Disable HTTPS</button>
                    </form>
                </div>
            </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>
