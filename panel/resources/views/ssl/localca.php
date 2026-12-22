<?php
/**
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $local
 */
$exists = !empty($local['exists']);
$ca = (array) ($local['ca'] ?? []);
$trust = (array) ($local['trust'] ?? []);
$certs = (array) ($local['certificates'] ?? []);
$manual = (array) ($local['manual'] ?? []);
$badge = static fn (string $s): string => match ($s) {
    'valid', 'trusted' => 'text-bg-success',
    'expiring', 'stale', 'installed_unverified' => 'text-bg-warning',
    'expired', 'revoked', 'tool_missing' => 'text-bg-danger',
    default => 'text-bg-secondary',
};
$trustLabels = ['trusted' => 'Trusted by this server', 'not_installed' => 'Not trusted yet', 'installed_unverified' => 'Added, not verified', 'stale' => 'Older CA installed', 'tool_missing' => 'Trust tool missing', 'no_ca' => 'No CA'];
$statusLabels = ['valid' => 'Valid', 'expiring' => 'Expiring soon', 'expired' => 'Expired', 'revoked' => 'Revoked', 'stale' => 'Signed by an older CA'];
$os = (array) ($local['os'] ?? []);
$fmt = static fn ($d): string => $d ? gmdate('Y-m-d', (int) strtotime((string) $d)) : '';
?>
<?= $this->partial('ssl/_tabs', get_defined_vars()) ?>

<div class="alert alert-info small" role="note">
    The local CA signs certificates for <span class="font-monospace">localhost</span>, <span class="font-monospace">127.0.0.1</span>, <span class="font-monospace">::1</span> and local development names such as <span class="font-monospace">project.test</span>. A browser trusts them only after the CA is trusted. A plain self-signed certificate is never presented as trusted.
    For public websites use a public certificate (Let's Encrypt) from the other tabs.
</div>

<?php if (!$exists): ?>
<div class="row g-3">
    <div class="col-lg-6"><div class="card h-100"><div class="card-header"><i class="bi bi-shield-plus me-1"></i>Create a local CA</div><div class="card-body">
        <form method="post" action="<?= e($this->url('ssl.local.create')) ?>" data-nim-busy>
            <?= $this->csrfField() ?>
            <div class="row g-2">
                <div class="col-md-6"><label class="form-label small" for="lc-kt">Key</label><select class="form-select form-select-sm" id="lc-kt" name="key_type"><?php foreach ((array) ($local['ca_key_types'] ?? ['ecdsa256']) as $k): ?><option value="<?= e((string) $k) ?>"><?= e((string) $k) ?></option><?php endforeach; ?></select></div>
                <div class="col-md-6"><label class="form-label small" for="lc-days">Valid for (days)</label><input class="form-control form-control-sm" id="lc-days" name="days" type="number" min="30" max="3650" value="3650"></div>
                <div class="col-12"><label class="form-label small" for="lc-perm">Names it may sign (optional)</label>
                    <input class="form-control form-control-sm font-monospace" id="lc-perm" name="permitted" placeholder="<?= e(implode(' ', (array) ($local['default_domains'] ?? []))) ?>" autocomplete="off">
                    <div class="form-text">By default the CA can only sign local names (<?= e(implode(', ', (array) ($local['default_domains'] ?? []))) ?>) and loopback and private addresses, so a leaked key cannot be used against a public website.</div></div>
                <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="unrestricted" value="1" id="lc-unres"><label class="form-check-label small" for="lc-unres">No name limits (not recommended)</label></div></div>
            </div>
            <button class="btn btn-primary btn-sm mt-3"><span class="spinner-border spinner-border-sm d-none me-1" aria-hidden="true"></span>Create CA</button>
        </form></div></div></div>
    <div class="col-lg-6"><div class="card h-100"><div class="card-header"><i class="bi bi-box-arrow-in-down me-1"></i>Import an existing CA</div><div class="card-body">
        <form method="post" action="<?= e($this->url('ssl.local.import')) ?>" data-nim-busy autocomplete="off">
            <?= $this->csrfField() ?>
            <label class="form-label small" for="li-cert">CA certificate (PEM)</label><textarea class="form-control form-control-sm font-monospace mb-2" id="li-cert" name="certificate" rows="4" required></textarea>
            <label class="form-label small" for="li-key">CA private key (PEM, without passphrase)</label><textarea class="form-control form-control-sm font-monospace" id="li-key" name="key" rows="4" required autocomplete="off" spellcheck="false"></textarea>
            <div class="form-text">The key is stored on this server only (root, mode 0600) and never shown again.</div>
            <button class="btn btn-outline-primary btn-sm mt-3">Import</button>
        </form></div></div></div>
</div>
<?php else: ?>

<div class="card mb-3">
    <div class="card-header d-flex flex-wrap align-items-center gap-2"><span><i class="bi bi-shield-lock me-1"></i><?= e((string) ($ca['subject'] ?? 'Local CA')) ?></span>
        <span class="badge <?= e($badge((string) ($ca['status'] ?? ''))) ?>"><?= e($statusLabels[$ca['status'] ?? ''] ?? (string) ($ca['status'] ?? '')) ?></span>
        <a class="btn btn-sm btn-outline-secondary ms-auto" href="<?= e($this->url('ssl.local.download', [], ['what' => 'ca'])) ?>"><i class="bi bi-download me-1"></i>Download CA certificate</a></div>
    <div class="card-body">
        <dl class="row small mb-0">
            <dt class="col-sm-3 fw-normal nim-muted">Fingerprint (SHA-256)</dt><dd class="col-sm-9 font-monospace text-break"><?= e((string) ($ca['fingerprint'] ?? '')) ?></dd>
            <dt class="col-sm-3 fw-normal nim-muted">Valid</dt><dd class="col-sm-9"><?= e($fmt($ca['not_before'] ?? null)) ?> to <?= e($fmt($ca['not_after'] ?? null)) ?> (<?= (int) ($ca['days_left'] ?? 0) ?> days left)</dd>
            <dt class="col-sm-3 fw-normal nim-muted">Key</dt><dd class="col-sm-9"><?= e((string) ($ca['key_type'] ?? '')) ?> · stored on this server only (root, mode 0600); never shown or downloaded<?= !empty($ca['imported']) ? ' · imported' : '' ?></dd>
            <dt class="col-sm-3 fw-normal nim-muted">May sign</dt><dd class="col-sm-9"><?= !empty($ca['unrestricted']) ? 'any name (no limits)' : e(implode(', ', (array) ($ca['permitted_domains'] ?? [])) . ', loopback and private addresses') ?></dd>
        </dl>
    </div>
</div>

<div class="card mb-3" id="trust">
    <div class="card-header d-flex flex-wrap align-items-center gap-2"><span><i class="bi bi-patch-check me-1"></i>Trust</span>
        <span class="badge <?= e($badge((string) ($trust['state'] ?? ''))) ?>"><?= e($trustLabels[$trust['state'] ?? ''] ?? (string) ($trust['state'] ?? '')) ?></span></div>
    <div class="card-body">
        <p class="small mb-2"><?= e((string) ($trust['message'] ?? '')) ?></p>
        <p class="small nim-muted mb-3">This server: <?= e((string) ($os['id'] ?? '')) ?> (<?= e((string) ($os['family'] ?? '')) ?>, <?= e((string) ($os['arch'] ?? '')) ?>) · trust store: <?= e((string) ($trust['mechanism'] ?? '')) ?> · file <span class="font-monospace"><?= e((string) ($trust['anchor_file'] ?? '')) ?></span></p>
        <?php if (empty($trust['trusted']) || empty($trust['managed'])): ?>
            <?php if (($trust['state'] ?? '') !== 'tool_missing'): ?>
            <form method="post" action="<?= e($this->url('ssl.local.trust')) ?>" data-nim-busy>
                <?= $this->csrfField() ?>
                <div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="confirm" value="1" id="lt-confirm" required><label class="form-check-label small" for="lt-confirm">I understand that this makes the whole server trust certificates signed by this CA.</label></div>
                <button class="btn btn-primary btn-sm"><span class="spinner-border spinner-border-sm d-none me-1" aria-hidden="true"></span>Trust on this server</button>
            </form>
            <?php endif; ?>
        <?php else: ?>
            <form method="post" action="<?= e($this->url('ssl.local.untrust')) ?>" data-nim-confirm="Remove the CA from this server's trust store? Tools on this server then warn about its certificates."><?= $this->csrfField() ?><button class="btn btn-outline-danger btn-sm">Remove from this server's trust store</button></form>
        <?php endif; ?>
        <h2 class="h6 mt-4">Browsers and other devices</h2>
        <p class="small nim-muted">Browsers keep their own lists, and other devices have their own. Download the CA certificate above and follow the steps for each.</p>
        <?php foreach ($manual as $m): ?>
            <details class="mb-1"><summary class="small fw-semibold"><?= e((string) ($m['target'] ?? '')) ?></summary>
                <ol class="small mt-1"><?php foreach ((array) ($m['steps'] ?? []) as $step): ?><li><?= e((string) $step) ?></li><?php endforeach; ?></ol></details>
        <?php endforeach; ?>
    </div>
</div>

<div class="card mb-3">
    <div class="card-header"><i class="bi bi-file-earmark-lock me-1"></i>Certificates</div>
    <div class="card-body">
        <form method="post" action="<?= e($this->url('ssl.local.issue')) ?>" data-nim-busy class="row g-2 mb-3">
            <?= $this->csrfField() ?>
            <div class="col-lg-6"><label class="form-label small" for="ci-names">Names and addresses</label><input class="form-control form-control-sm font-monospace" id="ci-names" name="names" value="localhost 127.0.0.1 ::1" required autocomplete="off">
                <div class="form-text">Separate with spaces. For example <span class="font-monospace">project.test api.project.test *.shop.test</span>.</div></div>
            <div class="col-lg-2"><label class="form-label small" for="ci-days">Days</label><input class="form-control form-control-sm" id="ci-days" name="days" type="number" min="1" max="825" value="365"></div>
            <div class="col-lg-2"><label class="form-label small" for="ci-kt">Key</label><select class="form-select form-select-sm" id="ci-kt" name="key_type"><?php foreach ((array) ($local['leaf_key_types'] ?? ['ecdsa256']) as $k): ?><option value="<?= e((string) $k) ?>"><?= e((string) $k) ?></option><?php endforeach; ?></select></div>
            <div class="col-lg-2 d-flex align-items-end"><button class="btn btn-primary btn-sm w-100"><span class="spinner-border spinner-border-sm d-none me-1" aria-hidden="true"></span>Issue</button></div>
        </form>
        <?php if ($certs === []): ?><p class="small nim-muted mb-0">No certificates yet.</p><?php else: ?>
        <div class="table-responsive"><table class="table table-sm align-middle small mb-0"><thead><tr><th>Names</th><th>Status</th><th>Expires</th><th class="text-end">Actions</th></tr></thead><tbody>
        <?php foreach ($certs as $c): $id = (string) $c['id']; ?>
            <tr><td class="font-monospace text-break"><?= e(implode(', ', (array) $c['names'])) ?></td>
                <td><span class="badge <?= e($badge((string) $c['status'])) ?>"><?= e($statusLabels[$c['status']] ?? (string) $c['status']) ?></span></td>
                <td><?= e($fmt($c['not_after'] ?? null)) ?> <span class="nim-muted">(<?= (int) $c['days_left'] ?> d)</span></td>
                <td class="text-end text-nowrap">
                    <a class="btn btn-sm btn-outline-secondary" href="<?= e($this->url('ssl.local.download', [], ['what' => 'chain', 'id' => $id])) ?>" title="Certificate and CA chain"><i class="bi bi-download"></i></a>
                    <?php if (($c['status'] ?? '') !== 'revoked'): ?>
                    <form class="d-inline" method="post" action="<?= e($this->url('ssl.local.renew')) ?>"><?= $this->csrfField() ?><input type="hidden" name="id" value="<?= e($id) ?>"><button class="btn btn-sm btn-outline-secondary">Renew</button></form>
                    <form class="d-inline" method="post" action="<?= e($this->url('ssl.local.revoke')) ?>" data-nim-confirm="Revoke this certificate? It is added to the CA's revocation list and its private key is deleted."><?= $this->csrfField() ?><input type="hidden" name="id" value="<?= e($id) ?>"><button class="btn btn-sm btn-outline-warning">Revoke</button></form>
                    <?php endif; ?>
                    <form class="d-inline" method="post" action="<?= e($this->url('ssl.local.delete')) ?>" data-nim-confirm="Delete this certificate and its private key?"><?= $this->csrfField() ?><input type="hidden" name="id" value="<?= e($id) ?>"><button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash" aria-label="Delete"></i></button></form>
                </td></tr>
        <?php endforeach; ?></tbody></table></div>
        <p class="small nim-muted mt-2 mb-0">Revocation is recorded in the CA's list (<a href="<?= e($this->url('ssl.local.download', [], ['what' => 'crl'])) ?>">download</a>), but browsers do not fetch a local CA's list. To invalidate everything, replace the CA.</p>
        <?php endif; ?>
    </div>
</div>

<div class="card border-danger-subtle mb-3">
    <div class="card-header"><i class="bi bi-arrow-repeat me-1"></i>Replace or delete the CA</div>
    <div class="card-body">
        <form method="post" action="<?= e($this->url('ssl.local.rotate')) ?>" data-nim-busy class="row g-2 mb-3">
            <?= $this->csrfField() ?>
            <div class="col-12 small">A new CA replaces this one: the old one is archived on the server, every certificate is reissued, and if this server trusted the old CA it now trusts the new one. Browsers and devices must trust the new CA again.</div>
            <div class="col-md-4"><label class="form-label small" for="lr-confirm">Type <span class="font-monospace">rotate</span> to confirm</label><input class="form-control form-control-sm" id="lr-confirm" name="confirm" autocomplete="off" required></div>
            <div class="col-md-3 d-flex align-items-end"><button class="btn btn-outline-warning btn-sm">Replace CA</button></div>
        </form>
        <form method="post" action="<?= e($this->url('ssl.local.destroy')) ?>" class="row g-2">
            <?= $this->csrfField() ?>
            <div class="col-12 small">Deleting the CA removes it from this server's trust store and deletes all its certificates and keys.</div>
            <div class="col-md-4"><label class="form-label small" for="ld-confirm">Type <span class="font-monospace">delete</span> to confirm</label><input class="form-control form-control-sm" id="ld-confirm" name="confirm" autocomplete="off" required></div>
            <div class="col-md-3 d-flex align-items-end"><button class="btn btn-outline-danger btn-sm">Delete CA</button></div>
        </form>
    </div>
</div>
<?php endif; ?>
