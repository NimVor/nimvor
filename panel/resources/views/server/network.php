<?php
/**
 * Server → Network access: how the panel is reached, and the previewed, verified change between this computer only,
 * the local network and every address.
 *
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $status netmode.status
 * @var array<string, mixed>|null $plan netmode.plan of the wish
 * @var array<string, mixed> $wish
 * @var \NimVor\Agent\AgentException|null $agentError
 * @var string $host the address this page was opened at
 */
$s = (array) $status;
$canManage = $this->routeAllowed('server.network.apply');
$kindLabels = ['localhost' => 'This computer only', 'lan' => 'This computer and the local network', 'all' => 'Every address', 'address' => 'Specific addresses', 'unknown' => 'Unknown'];
$modes = [
    'localhost' => ['This computer only', 'display', 'Nginx listens on the loopback addresses only. Nothing on the network can reach the panel, and no port is needed in the firewall.'],
    'lan' => ['Local network', 'router', 'This computer and the chosen network (a computer on your Wi-Fi or office network). Everything else is refused, in Nginx and in the firewall.'],
    'public' => ['Every address', 'globe2', 'As a hosting server is installed: anyone who can reach the server can open the panel\'s sign-in page.'],
];
$unsupported = isset($s['supported']) && $s['supported'] === false;
$detected = (array) ($s['detected'] ?? []);
$configured = $s['configured'] ?? null;
$cert = (array) ($s['certificate'] ?? []);
$ca = (array) ($s['local_ca'] ?? []);
$ifaces = (array) ($s['interfaces'] ?? []);
$fw = (array) ($s['firewall'] ?? []);
$mdns = (array) ($s['mdns'] ?? []);
$wishMode = (string) ($wish['mode'] ?? '');
$classLabel = ['private' => 'private', 'shared' => 'shared (carrier NAT or VPN)', 'public' => 'public'];
?>
<?php $this->start(); ?>Network access<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>Network access<?php $this->end('title'); ?>

<?php if ($agentError !== null): ?><?= $this->partial('partials/agent_error', ['error' => $agentError]) ?><?php return; endif; ?>

<?php if ($unsupported): ?>
    <div class="alert alert-warning"><?= e((string) ($s['reason'] ?? 'The network mode cannot be changed on this server.')) ?></div>
<?php else: ?>

<div class="row g-3 mb-3">
    <div class="col-lg-7"><div class="nim-panel h-100 p-3">
        <div class="fw-semibold mb-2"><i class="bi bi-shield-lock me-1" aria-hidden="true"></i>How the panel is reached now</div>
        <dl class="row small mb-0">
            <dt class="col-sm-4 fw-normal nim-muted">Nginx accepts connections from</dt>
            <dd class="col-sm-8"><strong><?= e($kindLabels[$detected['kind'] ?? 'unknown'] ?? 'Unknown') ?></strong>
                <?php if (!empty($detected['subnet'])): ?>(<span class="font-monospace"><?= e((string) $detected['subnet']) ?></span>)<?php endif; ?>
                on port <span class="font-monospace"><?= (int) ($s['port'] ?? 0) ?></span></dd>
            <dt class="col-sm-4 fw-normal nim-muted">Mode chosen in NimVor</dt>
            <dd class="col-sm-8"><?php if ($configured === null): ?>none yet: <?= e((string) ($s['note'] ?? '')) ?><?php else: ?><strong><?= e((string) ((array) $configured)['mode']) ?></strong>, since <?= e(substr((string) ((array) $configured)['changed'], 0, 10)) ?><?php endif; ?></dd>
            <?php if (!empty($s['drift'])): ?><dt class="col-sm-4 fw-normal nim-muted">Attention</dt><dd class="col-sm-8 text-warning"><?= e((string) $s['drift']) ?></dd><?php endif; ?>
            <dt class="col-sm-4 fw-normal nim-muted">Addresses to open it at</dt>
            <dd class="col-sm-8"><?php foreach ((array) ($s['urls'] ?? []) as $u): ?><div><a class="font-monospace" href="<?= e((string) $u) ?>"><?= e((string) $u) ?></a></div><?php endforeach; ?></dd>
            <dt class="col-sm-4 fw-normal nim-muted">Certificate</dt>
            <dd class="col-sm-8"><?php if (empty($cert['names'])): ?>not readable<?php else: ?>
                <span class="font-monospace"><?= e(implode(', ', (array) $cert['names'])) ?></span><br>
                <?= !empty($cert['local_ca']) ? 'from the local CA' : (!empty($cert['self_signed']) ? 'self-signed' : 'from a certificate authority') ?>, <?= (int) ($cert['days_left'] ?? 0) ?> days left<?php endif; ?></dd>
            <dt class="col-sm-4 fw-normal nim-muted">Local CA</dt>
            <dd class="col-sm-8"><?php if (empty($ca['exists'])): ?>not created (SSL/TLS → Local CA)<?php else: ?><?= !empty($ca['trusted']) ? 'trusted by this server' : 'not trusted by this server yet' ?> · <a href="<?= e($this->url('ssl.local')) ?>">manage</a><?php endif; ?></dd>
            <dt class="col-sm-4 fw-normal nim-muted">Firewall</dt>
            <dd class="col-sm-8"><?php if (($fw['backend'] ?? '') === ''): ?>no firewall is active<?php else: ?><?= e((string) $fw['backend']) ?>: port <?= (int) ($s['port'] ?? 0) ?> is <?= !empty($fw['anywhere']) ? 'open to everyone' : (!empty($fw['from']) ? 'open to ' . e(implode(', ', (array) $fw['from'])) : 'not open') ?><?php endif; ?></dd>
            <dt class="col-sm-4 fw-normal nim-muted">Local names (mDNS)</dt>
            <dd class="col-sm-8"><?= !empty($mdns['active']) ? 'Avahi runs: ' . e((string) ($mdns['name'] ?? '')) : (!empty($mdns['installed']) ? 'Avahi is installed but not running' : 'Avahi is not installed') ?></dd>
        </dl>
        <?php /* The agent leaves "process" out when it cannot see the program's name (it runs in a sandbox): that is not a conflict. */ ?>
        <?php foreach ((array) ($s['listeners'] ?? []) as $l): $l = (array) $l; $proc = (string) ($l['process'] ?? ''); if ($proc !== '' && $proc !== 'nginx'): ?>
            <div class="alert alert-warning small mt-2 mb-0">Another program, <strong><?= e($proc) ?></strong>, listens on port <?= (int) ($l['port'] ?? 0) ?>.</div>
        <?php endif; endforeach; ?>
    </div></div>
    <div class="col-lg-5"><div class="nim-panel h-100 p-3">
        <div class="fw-semibold mb-2"><i class="bi bi-ethernet me-1" aria-hidden="true"></i>Network interfaces</div>
        <?php if ($ifaces === []): ?><p class="small nim-muted mb-0">No network interface with an IPv4 address was found.</p><?php else: ?>
        <div class="table-responsive"><table class="table table-sm small align-middle mb-0"><thead><tr><th>Interface</th><th>Address</th><th>Kind</th></tr></thead><tbody>
        <?php foreach ($ifaces as $i): $i = (array) $i; foreach ((array) $i['addresses'] as $k => $a): $a = (array) $a; ?>
            <tr><td><?= $k === 0 ? '<span class="font-monospace">' . e((string) $i['name']) . '</span>' . (!empty($i['default']) ? ' <span class="badge text-bg-light">default route</span>' : '') : '' ?></td>
                <td class="font-monospace"><?= e((string) $a['address']) ?>/<?= (int) $a['prefix'] ?></td>
                <td><?= e($classLabel[$a['class'] ?? ''] ?? (string) ($a['class'] ?? '')) ?></td></tr>
        <?php endforeach; endforeach; ?></tbody></table></div>
        <p class="small nim-muted mt-2 mb-0">Docker bridges, VPN tunnels and virtual machines' networks are not listed.</p>
        <?php endif; ?>
    </div></div>
</div>

<div class="nim-panel p-3 mb-3">
    <div class="fw-semibold mb-2"><i class="bi bi-sliders me-1" aria-hidden="true"></i>Change how the panel is reached</div>
    <form method="get" action="<?= e($this->url('server.network')) ?>" class="row g-2">
        <?php foreach ($modes as $key => [$label, $icon, $text]): ?>
        <div class="col-lg-4"><div class="form-check border rounded p-3 h-100">
            <input class="form-check-input" type="radio" name="mode" id="nm-<?= e($key) ?>" value="<?= e($key) ?>"<?= $wishMode === $key ? ' checked' : '' ?> required>
            <label class="form-check-label" for="nm-<?= e($key) ?>"><i class="bi bi-<?= e($icon) ?> me-1" aria-hidden="true"></i><strong><?= e($label) ?></strong><br><span class="small nim-muted"><?= e($text) ?></span></label>
        </div></div>
        <?php endforeach; ?>
        <div class="col-md-4"><label class="form-label small" for="nm-if">Interface (local network mode)</label>
            <select class="form-select form-select-sm" id="nm-if" name="interface"><option value="">Choose…</option>
            <?php foreach ($ifaces as $i): $i = (array) $i; if (empty($i['eligible'])) { continue; } ?><option value="<?= e((string) $i['name']) ?>"<?= ($wish['interface'] ?? '') === $i['name'] ? ' selected' : '' ?>><?= e((string) $i['name']) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-3"><label class="form-label small" for="nm-port">Port</label><input class="form-control form-control-sm" id="nm-port" name="port" type="number" min="1024" max="65535" value="<?= (int) ($wish['port'] ?? $s['port'] ?? 8443) ?>"></div>
        <div class="col-md-5"><label class="form-label small" for="nm-cert">Certificate</label>
            <select class="form-select form-select-sm" id="nm-cert" name="certificate"><option value="keep">Keep the panel's current certificate</option><option value="local_ca"<?= ($wish['certificate'] ?? '') === 'local_ca' ? ' selected' : '' ?>>One from the local CA (this computer and the local network)</option></select></div>
        <div class="col-12 d-flex flex-wrap gap-3">
            <div class="form-check"><input class="form-check-input" type="checkbox" name="create_ca" value="1" id="nm-ca"<?= !empty($wish['create_ca']) ? ' checked' : '' ?>><label class="form-check-label small" for="nm-ca">Create the local CA if it does not exist</label></div>
            <div class="form-check"><input class="form-check-input" type="checkbox" name="manage_firewall" value="1" id="nm-fw"<?= !empty($wish['manage_firewall']) ? ' checked' : '' ?>><label class="form-check-label small" for="nm-fw">Let NimVor add and remove its own firewall rule for the port</label></div>
        </div>
        <div class="col-12"><button class="btn btn-outline-primary btn-sm"><i class="bi bi-eye me-1" aria-hidden="true"></i>Preview the change</button> <span class="small nim-muted">Nothing is changed by previewing.</span></div>
    </form>
</div>

<?php if ($plan !== null): ?>
<div class="nim-panel p-3 mb-3" id="plan">
    <div class="fw-semibold mb-2"><i class="bi bi-list-check me-1" aria-hidden="true"></i>What the change would do</div>
    <?php foreach ((array) $plan['blockers'] as $b): ?><div class="alert alert-danger small py-2 mb-2"><?= e((string) $b) ?></div><?php endforeach; ?>
    <?php if (($wish['mode'] ?? '') === 'localhost' && !in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true)): ?>
        <div class="alert alert-warning small py-2 mb-2">You opened this page at <strong class="font-monospace"><?= e($host) ?></strong>. After this change that address stops working: the panel can then only be opened on this computer, at https://localhost.</div>
    <?php endif; ?>
    <ol class="small mb-2"><?php foreach ((array) $plan['changes'] as $c): ?><li><?= e((string) $c) ?></li><?php endforeach; ?></ol>
    <?php foreach ((array) $plan['warnings'] as $w): ?><div class="alert alert-warning small py-2 mb-2"><?= e((string) $w) ?></div><?php endforeach; ?>
    <p class="small mb-2">Afterwards, open the panel at: <?php foreach ((array) $plan['urls'] as $u): ?><span class="font-monospace me-2"><?= e((string) $u) ?></span><?php endforeach; ?></p>
    <p class="small nim-muted">NimVor backs up the panel's Nginx site, checks it with <span class="font-monospace">nginx -t</span>, applies it, then checks from this server that the panel answers where it should and nowhere else. If any step fails, everything is put back.</p>
    <?php if ($canManage && (array) $plan['blockers'] === []): ?>
    <form method="post" action="<?= e($this->url('server.network.apply')) ?>" data-nim-busy>
        <?= $this->csrfField() ?>
        <?php foreach (['mode', 'interface', 'address', 'port', 'certificate'] as $k): if (isset($wish[$k]) && $wish[$k] !== '') : ?><input type="hidden" name="<?= e($k) ?>" value="<?= e((string) $wish[$k]) ?>"><?php endif; endforeach; ?>
        <?php foreach (['create_ca', 'manage_firewall'] as $k): if (!empty($wish[$k])): ?><input type="hidden" name="<?= e($k) ?>" value="1"><?php endif; endforeach; ?>
        <?php if (!empty($plan['needs_acknowledgement'])): ?>
        <div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="acknowledge_exposure" value="1" id="nm-ack" required><label class="form-check-label small" for="nm-ack">I understand that other computers will be able to reach the panel's sign-in page.</label></div>
        <?php endif; ?>
        <div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="confirm" value="1" id="nm-confirm" required><label class="form-check-label small" for="nm-confirm">Apply this change now.</label></div>
        <button class="btn btn-primary btn-sm"><span class="spinner-border spinner-border-sm d-none me-1" aria-hidden="true"></span>Apply and check</button>
    </form>
    <?php endif; ?>
</div>
<?php endif; ?>
<?php endif; ?>
