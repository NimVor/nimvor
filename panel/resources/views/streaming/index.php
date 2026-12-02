<?php
/**
 * @var \NimVor\View\View $this
 * @var array<string, mixed>|null $status
 * @var array<string, string> $accounts
 * @var array<string, mixed>|null $revealed
 */
$revealed = $revealed ?? null;
$errors = (array) ($errors ?? []);
$streams = (array) ($status['streams'] ?? []);
$host = (string) ($status['hostname'] ?? 'localhost');
$maxPer = (int) ($status['max_per_account'] ?? 2);
$kinds = [
    'shoutcast' => ['SHOUTcast Server', 'SHOUTcast', (bool) ($status['shoutcast_installed'] ?? false)],
    'icecast' => ['Icecast Server', 'Icecast', (bool) ($status['icecast_installed'] ?? false)],
];
$tabButton = static fn (string $id, string $label, string $extra = '', bool $active = false): string => '<button type="button" role="tab" class="' . ($active ? 'active' : '') . '" data-bs-toggle="tab" data-bs-target="#' . $id . '" aria-controls="' . $id . '" aria-selected="' . ($active ? 'true' : 'false') . '"><i class="bi bi-broadcast me-1"></i>' . $label . $extra . '</button>';
?>
<?php $this->start(); ?>Streaming<?php $this->end('title'); ?>
<?php $this->start(); ?>Install SHOUTcast or Icecast and create streaming servers for accounts<?php $this->end('subtitle'); ?>
<?php if ($status === null): ?><?= $this->partial('partials/agent_error', ['error' => null]) ?><?php return; endif; ?>

<?php if (is_array($revealed)): ?>
<div class="alert alert-warning">
    <div class="fw-semibold mb-1"><i class="bi bi-key me-1" aria-hidden="true"></i>Passwords of stream <code><?= e((string) $revealed['id']) ?></code></div>
    <dl class="row mb-1 small">
        <dt class="col-sm-4">Broadcaster (source) password</dt><dd class="col-sm-8"><code><?= e((string) $revealed['source_password']) ?></code></dd>
        <dt class="col-sm-4">Administration password</dt><dd class="col-sm-8"><code><?= e((string) $revealed['admin_password']) ?></code></dd>
    </dl>
    <div class="small">Shown now only because you asked, and recorded in the audit log. Pass them on over a safe channel; <em>New passwords</em> replaces them.</div>
</div>
<?php endif; ?>

<div data-nim-hash-tabs>
<div class="nim-subtabs" role="tablist">
    <?php $first = true; foreach ($kinds as $kind => [$label, , $installed]): ?>
        <?= $tabButton('stream-tab-' . $kind, $label, '', $first) ?>
    <?php $first = false; endforeach; ?>
</div>
<div class="tab-content">
<?php $first = true; foreach ($kinds as $kind => [$label, $short, $installed]): ?>
<div class="tab-pane fade<?= $first ? ' show active' : '' ?>" id="stream-tab-<?= e($kind) ?>" role="tabpanel">
    <?php if (!$installed): ?>
        <div class="nim-panel mb-3"><div class="p-4 text-center">
            <p class="mb-3"><?= e($short) ?> streaming server is not installed.</p>
            <?php if ($kind === 'icecast'): ?>
                <form method="post" action="<?= e($this->url('streaming.icecast.install')) ?>" data-nim-busy><?= $this->csrfField() ?>
                    <button class="btn btn-primary" type="submit">Install Icecast</button>
                    <div class="form-text mt-2">Installed from your distribution's packages (on AlmaLinux and Rocky Linux from EPEL).</div>
                </form>
            <?php else: ?>
                <form method="post" action="<?= e($this->url('streaming.shoutcast.install')) ?>" data-nim-busy><?= $this->csrfField() ?>
                    <div class="form-check d-inline-block text-start mb-3">
                        <input class="form-check-input<?= isset($errors['confirm_licence']) ? ' is-invalid' : '' ?>" type="checkbox" name="confirm_licence" value="1" id="sc-licence">
                        <label class="form-check-label small" for="sc-licence">SHOUTcast DNAS is proprietary software, not open source. NimVor downloads it from shoutcast.com (over HTTPS, only the server program is unpacked) and I accept its licence terms.</label>
                        <?php if (isset($errors['confirm_licence'])): ?><div class="invalid-feedback d-block"><?= e($errors['confirm_licence']) ?></div><?php endif; ?>
                    </div>
                    <div><button class="btn btn-primary" type="submit">Install SHOUTcast Server</button></div>
                </form>
            <?php endif; ?>
        </div></div>
    <?php else: ?>
        <?php $mine = array_values(array_filter($streams, static fn ($s): bool => ($s['kind'] ?? '') === $kind)); ?>
        <div class="nim-panel mb-3" data-nim-dt>
            <div class="nim-actionbar"><div class="fw-semibold"><?= e($short) ?> streams <span class="badge rounded-pill text-bg-light border fw-normal"><?= count($mine) ?></span></div></div>
            <?php if ($mine === []): ?>
                <div class="nim-empty-state"><i class="bi bi-broadcast" aria-hidden="true"></i><div>No <?= e($short) ?> stream yet. Create one below.</div></div>
            <?php else: ?>
            <div class="nim-dtable table-responsive">
                <table class="table align-middle">
                    <thead><tr><th>Stream</th><th>Account</th><th>Address</th><th>Listeners</th><th>Status</th><th class="text-end">Actions</th></tr></thead>
                    <tbody>
                    <?php foreach ($mine as $s): $sid = (string) $s['id']; ?>
                        <tr data-nim-row>
                            <td><?= e((string) $s['name']) ?><div class="small text-body-secondary"><code><?= e($sid) ?></code></div></td>
                            <td><code><?= e((string) $s['user']) ?></code></td>
                            <td><code><?= e($host) ?>:<?= (int) $s['port'] ?></code></td>
                            <td>up to <?= (int) $s['max_listeners'] ?></td>
                            <td><?= $this->statusBadge(!empty($s['active']) ? 'active' : 'inactive', !empty($s['active']) ? 'running' : 'stopped') ?></td>
                            <td class="text-end text-nowrap">
                                <?php foreach (['start' => 'Start', 'restart' => 'Restart', 'stop' => 'Stop'] as $op => $text): if ($op === 'start' && !empty($s['active'])) { continue; } if ($op !== 'start' && empty($s['active'])) { continue; } ?>
                                    <form class="d-inline" method="post" action="<?= e($this->url('streaming.control', ['id' => $sid])) ?>" data-nim-busy><?= $this->csrfField() ?><input type="hidden" name="action" value="<?= e($op) ?>"><button class="btn btn-sm btn-outline-secondary" type="submit"><?= e($text) ?></button></form>
                                <?php endforeach; ?>
                                <form class="d-inline" method="post" action="<?= e($this->url('streaming.secrets', ['id' => $sid])) ?>"><?= $this->csrfField() ?><button class="btn btn-sm btn-outline-secondary" type="submit" title="Show the passwords (recorded in the audit log)"><i class="bi bi-key" aria-hidden="true"></i> Passwords</button></form>
                                <form class="d-inline" method="post" action="<?= e($this->url('streaming.firewall', ['id' => $sid])) ?>" data-nim-busy><?= $this->csrfField() ?><button class="btn btn-sm btn-outline-secondary" type="submit" title="Allow port <?= e((string) $s['ports']) ?> from anywhere">Open port</button></form>
                                <form class="d-inline" method="post" action="<?= e($this->url('streaming.update', ['id' => $sid])) ?>" data-nim-confirm="Give <?= e((string) $s['name']) ?> new passwords? The broadcaster is disconnected until it uses them."><?= $this->csrfField() ?><input type="hidden" name="rotate_passwords" value="1"><button class="btn btn-sm btn-outline-secondary" type="submit">New passwords</button></form>
                                <form class="d-inline" method="post" action="<?= e($this->url('streaming.delete', ['id' => $sid])) ?>" data-nim-confirm="Delete the stream <?= e((string) $s['name']) ?>? Its configuration and logs are removed."><?= $this->csrfField() ?><button class="btn btn-sm btn-outline-danger" type="submit">Delete</button></form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <div class="card"><div class="card-body">
            <h2 class="h6 mb-3">New <?= e($short) ?> stream</h2>
            <?php if ($accounts === []): ?>
                <p class="small text-body-secondary mb-0">Create a website first: a stream runs as a website's account.</p>
            <?php else: ?>
            <form class="row g-2 align-items-end" method="post" action="<?= e($this->url('streaming.create')) ?>" data-nim-busy novalidate>
                <?= $this->csrfField() ?><input type="hidden" name="kind" value="<?= e($kind) ?>">
                <div class="col-md-4"><label class="form-label small" for="st-user-<?= e($kind) ?>">Account</label>
                    <select class="form-select form-select-sm<?= isset($errors['user']) ? ' is-invalid' : '' ?>" id="st-user-<?= e($kind) ?>" name="user"><option value="">Choose…</option>
                        <?php foreach ($accounts as $u => $text): ?><option value="<?= e($u) ?>"><?= e($text) ?></option><?php endforeach; ?></select>
                    <?php if (isset($errors['user'])): ?><div class="invalid-feedback"><?= e($errors['user']) ?></div><?php endif; ?></div>
                <div class="col-md-4"><label class="form-label small" for="st-name-<?= e($kind) ?>">Name</label>
                    <input class="form-control form-control-sm<?= isset($errors['name']) ? ' is-invalid' : '' ?>" id="st-name-<?= e($kind) ?>" name="name" maxlength="60" placeholder="My radio">
                    <?php if (isset($errors['name'])): ?><div class="invalid-feedback"><?= e($errors['name']) ?></div><?php endif; ?></div>
                <div class="col-md-2"><label class="form-label small" for="st-max-<?= e($kind) ?>">Listeners</label>
                    <input class="form-control form-control-sm<?= isset($errors['max_listeners']) ? ' is-invalid' : '' ?>" id="st-max-<?= e($kind) ?>" name="max_listeners" type="number" min="1" max="10000" value="100">
                    <?php if (isset($errors['max_listeners'])): ?><div class="invalid-feedback"><?= e($errors['max_listeners']) ?></div><?php endif; ?></div>
                <div class="col-auto"><button class="btn btn-sm btn-primary" type="submit">Create stream</button></div>
            </form>
            <div class="form-text mt-2">Each account may have <?= $maxPer ?> streams. A stream runs as the account, gets its own port from <?= (int) ($status['port_first'] ?? 8100) ?> to <?= (int) ($status['port_last'] ?? 8998) ?> and its own passwords.</div>
            <?php endif; ?>
        </div></div>
    <?php endif; ?>
</div>
<?php $first = false; endforeach; ?>
</div>
</div>
