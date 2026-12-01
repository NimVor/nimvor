<?php
/**
 * @var \NimVor\View\View $this
 * @var array<string, mixed>|null $status
 * @var bool $isAdmin
 */
$enabled = (bool) ($status['enabled'] ?? false);
$available = (bool) ($status['available'] ?? $enabled);
$sessions = (array) ($status['sessions'] ?? []);
$modes = ['jailed' => 'Jailed', 'normal' => 'Normal', 'root' => 'Root', 'simulation' => 'Simulation'];
?>
<?php $this->start(); ?>Web terminal<?php $this->end('title'); ?>
<?php $this->start(); ?>Shells in the browser: open sessions and the root shell<?php $this->end('subtitle'); ?>
<?php if ($agentError !== null): ?><?= $this->partial('partials/agent_error', ['error' => $agentError]) ?><?php return; endif; ?>

<?php if (!$available): ?>
<div class="alert alert-warning">
    <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>
    The web terminal is not set up on this server. It needs the panel served over HTTPS by Nginx and write mode: run <code>sudo ./installer/install.sh --reinstall --public-https</code>, which sets <code>terminal_listen</code> in <code>/etc/nimvor/agent.json</code> and proxies <code>/terminal/ws</code> to it.
</div>
<?php endif; ?>

<?php $tabButton = static fn (string $id, string $icon, string $label, string $extra = '', bool $active = false): string => '<button type="button" role="tab" class="' . ($active ? 'active' : '') . '" data-bs-toggle="tab" data-bs-target="#' . $id . '" aria-controls="' . $id . '" aria-selected="' . ($active ? 'true' : 'false') . '"><i class="bi bi-' . $icon . ' me-1"></i>' . $label . $extra . '</button>'; ?>
<div data-nim-hash-tabs>
<div class="nim-subtabs" role="tablist">
    <?= $tabButton('term-tab-sessions', 'list-ul', 'Open sessions', ' <span class="badge rounded-pill text-bg-light border fw-normal">' . count($sessions) . '</span>', true) ?>
    <?= $tabButton('term-tab-terminal', 'terminal', 'Terminal') ?>
</div>
<div class="tab-content">
<div class="tab-pane fade show active" id="term-tab-sessions" role="tabpanel">
<div class="nim-infobar">
    <i class="bi bi-info-circle" aria-hidden="true"></i>
    <span>Website owners open a terminal from their website's <strong>Terminal</strong> page when the account has shell access (Security → Shell access) and the plan includes SSH. Each session runs as the account, in its shell mode and resource limits; at most <?= (int) ($status['max_per_account'] ?? 3) ?> per account and <?= (int) ($status['max_sessions'] ?? 20) ?> in all. Starts and ends are logged, keystrokes are not (they include passwords typed at prompts).</span>
</div>

<div class="nim-panel mb-3" data-nim-dt>
    <div class="nim-actionbar"><div class="fw-semibold">Open sessions <span class="badge rounded-pill text-bg-light border fw-normal"><?= count($sessions) ?></span></div></div>
    <?php if ($sessions === []): ?>
        <div class="nim-empty-state"><i class="bi bi-terminal" aria-hidden="true"></i><div>No terminal is open.</div></div>
    <?php else: ?>
    <div class="nim-dtable table-responsive">
        <table class="table align-middle">
            <thead><tr><th>Account</th><th>Shell</th><th>Opened by</th><th>From</th><th>Started</th><th>Last input</th><th class="text-end">Traffic</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($sessions as $s): ?>
                <tr data-nim-row>
                    <td><code><?= e((string) $s['user']) ?></code></td>
                    <td><?= e($modes[$s['mode']] ?? (string) $s['mode']) ?></td>
                    <td><?= e((string) $s['label']) ?></td>
                    <td><?= e((string) $s['client_ip']) ?></td>
                    <td><?= e(date('Y-m-d H:i', (int) strtotime((string) $s['started']))) ?></td>
                    <td><?= e(date('H:i:s', (int) strtotime((string) $s['last_input']))) ?></td>
                    <td class="text-end small"><?= e(format_bytes((int) $s['bytes_in'])) ?> in · <?= e(format_bytes((int) $s['bytes_out'])) ?> out</td>
                    <td class="text-end">
                        <form class="d-inline" method="post" action="<?= e($this->url('terminal.close', ['id' => (string) $s['id']])) ?>" data-nim-confirm="Close the terminal of <?= e((string) $s['user']) ?> opened by <?= e((string) $s['label']) ?>? Programs running in it are stopped."><?= $this->csrfField() ?><button class="btn btn-sm btn-outline-danger">Close</button></form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>

</div>
<div class="tab-pane fade" id="term-tab-terminal" role="tabpanel">
<?php if ($available): ?>
<div class="card mb-3"><div class="card-body">
    <h2 class="h6 mb-1">Web terminal</h2>
    <p class="small text-body-secondary mb-3">On by default. Website owners with shell access and administrators open shells in the browser; turning it off closes every open session.</p>
    <?php if ($isAdmin): ?>
    <form method="post" action="<?= e($this->url('terminal.configure')) ?>" data-nim-busy>
        <?= $this->csrfField() ?>
        <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" role="switch" name="enabled" value="1" id="term-on"<?= $enabled ? ' checked' : '' ?>><label class="form-check-label" for="term-on">Web terminal</label></div>
        <div class="form-check form-switch mb-1"><input class="form-check-input" type="checkbox" role="switch" name="root" value="1" id="term-root"<?= !empty($status['root_allowed']) ? ' checked' : '' ?>><label class="form-check-label" for="term-root">Root shell for administrators</label></div>
        <div class="form-text mb-3 ms-4">A root shell has no sandbox. Opening one asks for your password again<?= $needsCode ? ' and an authenticator code' : '' ?>.</div>
        <div class="row g-2 align-items-end">
            <div class="col-sm-5 col-md-4"><label class="form-label small" for="term-pw">Your password</label><input class="form-control form-control-sm" id="term-pw" name="password" type="password" autocomplete="current-password" required></div>
            <?php if ($needsCode): ?><div class="col-sm-4 col-md-3"><label class="form-label small" for="term-code">Authenticator code</label><input class="form-control form-control-sm" id="term-code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="12" required></div><?php endif; ?>
            <div class="col-auto"><button class="btn btn-sm btn-primary" type="submit">Save</button></div>
        </div>
    </form>
    <?php else: ?>
    <p class="small mb-0">The web terminal is <strong><?= $enabled ? 'on' : 'off' ?></strong>. Only administrators change it.</p>
    <?php endif; ?>
</div></div>
<?php endif; ?>

<?php if (!$available): ?>
<div class="nim-empty-state"><i class="bi bi-terminal" aria-hidden="true"></i><div>The web terminal is not set up on this server yet.</div></div>
<?php elseif (!$enabled): ?>
<div class="card"><div class="card-body small"><i class="bi bi-power me-1" aria-hidden="true"></i>The web terminal is <strong>off</strong>. An administrator can turn it on above.</div></div>
<?php else: ?>
<h2 class="h6 mt-4">Root shell</h2>
<?php if (!($status['root_allowed'] ?? false)): ?>
<div class="card"><div class="card-body small">
    <p class="mb-2"><i class="bi bi-shield-lock me-1" aria-hidden="true"></i>Root shells are <strong>off</strong>. A root shell in the browser means anyone who takes over an administrator's panel sign-in could control the whole server, which is why it asks for the password again. Turn it on here; your password is asked first.</p>
    <?php if ($isAdmin): ?>
    <form class="row g-2 align-items-end mb-3" method="post" action="<?= e($this->url('terminal.configure')) ?>" data-nim-busy>
        <?= $this->csrfField() ?>
        <input type="hidden" name="enabled" value="1"><input type="hidden" name="root" value="1">
        <div class="col-sm-5 col-md-4"><label class="form-label small" for="root-pw">Your password</label><input class="form-control form-control-sm" id="root-pw" name="password" type="password" autocomplete="current-password" required></div>
        <?php if ($needsCode): ?><div class="col-sm-4 col-md-3"><label class="form-label small" for="root-code">Authenticator code</label><input class="form-control form-control-sm" id="root-code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="12" required></div><?php endif; ?>
        <div class="col-auto"><button class="btn btn-sm btn-outline-danger" type="submit">Enable root shell</button></div>
    </form>
    <?php endif; ?>
    <p class="mb-0 text-body-secondary">Without it, use SSH as root, or open a website account's terminal from its website page.</p>
</div></div>
<?php elseif (!$isAdmin): ?>
<div class="card"><div class="card-body small">Only administrators open a root shell.</div></div>
<?php else: ?>
<div class="alert alert-danger small"><i class="bi bi-exclamation-octagon me-1" aria-hidden="true"></i>This is a root shell on the server, without the sandbox website accounts get. Everything is possible here, including breaking the server.</div>
<?= $this->partial('terminal/_console', ['styleNonce' => $styleNonce, 'openUrl' => $openUrl, 'unlocked' => $unlocked, 'needsCode' => $needsCode]) ?>
<?php endif; ?>
<?php endif; ?>
</div>
</div>
</div>
