<?php
/**
 * Secure Kernel: the running kernel against the newest installed one, whether a restart is needed and why, and live kernel
 * patching (KernelCare, Canonical Livepatch, kpatch). Everything here is read from the agent's server.livepatch; nothing restarts
 * the server, and NimVor never installs a provider's client.
 *
 * @var \NimVor\View\View $this
 * @var array<string, mixed>|null $livepatch
 * @var array<string, mixed>|null $settings
 */
$canManage = $this->can(\NimVor\Security\Permissions::SERVER_MANAGE);
$livepatch = is_array($livepatch ?? null) ? $livepatch : null;
$settings = is_array($settings ?? null) ? $settings : [];
$kn = (array) ($livepatch['kernel'] ?? []);
$rb = $kn['reboot'] ?? null;
$hasProviders = !empty($livepatch['providers']);
?>
<?php $this->start(); ?>Secure Kernel<?php $this->end('title'); ?>
<?php $this->start(); ?><?= ($livepatch['running_kernel'] ?? '') !== '' ? e((string) $livepatch['running_kernel']) : 'Kernel and live patching' ?><?php $this->end('subtitle'); ?>

<?php if ($livepatch === null): ?>
    <div class="alert alert-warning"><i class="bi bi-exclamation-triangle me-1"></i>The kernel information is not available: the agent did not answer, or it is older than this page expects. Try again in a moment, or update NimVor.</div>
<?php else: ?>
<div data-nim-hash-tabs>
<div class="nim-subtabs" role="tablist">
    <button class="active" type="button" role="tab" data-bs-toggle="tab" data-bs-target="#kernel-tab-status" aria-controls="kernel-tab-status" aria-selected="true"><i class="bi bi-cpu me-1"></i>Kernel and restart<?= $rb !== null && ($rb['level'] ?? 'none') === 'required' ? ' <span class="badge text-bg-warning">restart</span>' : '' ?></button>
    <button type="button" role="tab" data-bs-toggle="tab" data-bs-target="#kernel-tab-livepatch" aria-controls="kernel-tab-livepatch" aria-selected="false"><i class="bi bi-shield-check me-1"></i>Live patching<?= !empty($livepatch['covered']) ? ' <span class="badge text-bg-success">active</span>' : ' <span class="badge text-bg-secondary">not active</span>' ?></button>
</div>
<div class="tab-content">
<div class="tab-pane fade show active" id="kernel-tab-status" role="tabpanel">
    <?php if (!empty($settings['scheduled_reboot'])): ?>
        <div class="alert alert-warning small"><i class="bi bi-arrow-clockwise me-1"></i>A restart is scheduled for <?= e(substr((string) $settings['scheduled_reboot'], 0, 16)) ?> UTC. It is managed under <a href="<?= e($this->url('server')) ?>#settings">Server → Server settings</a>.</div>
    <?php endif; ?>
    <?php if ($rb !== null && ($rb['level'] ?? 'none') !== 'none'): ?>
        <div class="alert alert-<?= $rb['level'] === 'optional' ? 'success' : 'warning' ?> small" id="restart-status">
            <div class="fw-semibold"><i class="bi bi-<?= $rb['level'] === 'optional' ? 'shield-check' : 'arrow-repeat' ?> me-1"></i><?= $rb['level'] === 'optional' ? 'A restart is optional' : 'A restart is required' ?></div>
            <ul class="mb-1 ps-3"><?php foreach ((array) $rb['reasons'] as $why): ?><li><?= e((string) $why['text']) ?></li><?php endforeach; ?></ul>
            <?php foreach ((array) ($rb['info'] ?? []) as $line): ?><div><?= e((string) $line) ?></div><?php endforeach; ?>
            <?php if ($rb['level'] === 'optional'): ?><div>Optional means only the kernel asks for it and a live patching provider confirms patches for the running kernel. The new kernel is used after the next restart.</div><?php endif; ?>
            <?php foreach ((array) ($rb['caveats'] ?? []) as $line): ?><div class="mt-1"><i class="bi bi-exclamation-triangle me-1"></i><?= e((string) $line) ?></div><?php endforeach; ?>
            <div class="text-body-secondary mt-1">NimVor never restarts the server by itself.</div>
        </div>
    <?php elseif ($rb !== null && ($rb['caveats'] ?? []) === []): ?>
        <div class="alert alert-success small" id="restart-status"><i class="bi bi-check-circle me-1"></i>No restart is needed.</div>
    <?php elseif ($rb !== null): ?>
        <div class="alert alert-secondary small" id="restart-status"><i class="bi bi-info-circle me-1"></i>Nothing has flagged a restart, but this server cannot report every reason for one:
            <ul class="mb-0 ps-3"><?php foreach ((array) $rb['caveats'] as $line): ?><li><?= e((string) $line) ?></li><?php endforeach; ?></ul>
        </div>
    <?php elseif (!empty($settings['reboot_required']) && !empty($settings['reboot_kernel_only']) && !empty($livepatch['covered'])): ?>
        <?php $lpName = ''; foreach ((array) ($livepatch['providers'] ?? []) as $lpp) { if (($lpp['id'] ?? '') === ($livepatch['provider'] ?? '')) { $lpName = (string) $lpp['label']; } } ?>
        <div class="alert alert-success small"><i class="bi bi-shield-check me-1"></i>A new kernel is installed (<?= e(implode(', ', (array) $settings['reboot_required_by'])) ?>) and <?= e($lpName) ?> is applying its security fixes to the running kernel, so a restart is optional. The new kernel is used after the next restart.</div>
    <?php elseif (!empty($settings['reboot_required'])): ?>
        <div class="alert alert-info small"><i class="bi bi-info-circle me-1"></i>A restart is required to finish installing updates<?= !empty($settings['reboot_required_by']) ? ' (' . e(implode(', ', (array) $settings['reboot_required_by'])) . ')' : '' ?>.<?= !empty($settings['reboot_kernel_only']) ? ' Only the kernel asks for it: live kernel patching (the Live patching tab) closes its security holes without a restart.' : '' ?></div>
    <?php endif; ?>
    <?php if ($kn !== []): ?>
            <div class="row g-2 small mb-3" id="kernel-status">
                <div class="col-sm-4"><div class="nim-muted">Running kernel</div><div class="font-monospace"><?= ($kn['running'] ?? '') !== '' ? e((string) $kn['running']) : '<span class="nim-muted">unknown (not readable)</span>' ?></div></div>
                <div class="col-sm-4"><div class="nim-muted">Newest installed kernel</div><div class="font-monospace"><?= ($kn['newest_installed'] ?? '') !== '' ? e((string) $kn['newest_installed']) : '<span class="nim-muted">no bootable kernel found</span>' ?><?= ($kn['newest_installed'] ?? '') !== '' && empty($kn['inventory']['confirmed']) ? ' <span class="badge text-bg-secondary" title="The package database could not confirm the kernels, so this comes from the files in /boot only.">unconfirmed</span>' : '' ?><?= !empty($kn['reboot']['kernel_behind']) ? ' <span class="badge text-bg-warning">not running</span>' : '' ?></div></div>
                <div class="col-sm-4"><div class="nim-muted">Kernel updates waiting</div><div><?php if (empty($kn['updates_known'])): ?><span class="nim-muted">not known (the update list could not be read)</span><?php elseif ($kn['pending_updates'] === []): ?>none<?php else: ?><?= e(implode(', ', array_map(static fn ($u): string => (string) $u['name'], (array) $kn['pending_updates']))) ?><?php endif; ?></div></div>
            </div>
            <?php $knLines = (array) ($kn['inventory']['notes'] ?? []); ?>
            <?php if ($knLines !== []): ?><ul class="small text-body-secondary ps-3" id="kernel-notes"><?php foreach ($knLines as $line): ?><li><?= e((string) $line) ?></li><?php endforeach; ?></ul><?php endif; ?>
            <?php endif; ?>
    <p class="small text-body-secondary mb-0">To restart the server, use <a href="<?= e($this->url('server')) ?>#settings">Server → Server settings → Restart</a>. NimVor never restarts the server by itself.</p>
</div>
<div class="tab-pane fade" id="kernel-tab-livepatch" role="tabpanel">
    <?php if (!$hasProviders): ?>
        <div class="alert alert-info small"><i class="bi bi-info-circle me-1"></i>No live kernel patching service was found on this server. NimVor does not install one: follow your provider's official instructions if you want it, and it will show up here.</div>
    <?php endif; ?>
    <?php if (!empty($livepatch['providers'])): ?>
    <div class="card mb-3" id="livepatch">
        <div class="card-header"><i class="bi bi-shield-check me-1"></i>Live kernel patching<?= !empty($livepatch['covered']) ? ' <span class="badge text-bg-success">active</span>' : ' <span class="badge text-bg-secondary">not active</span>' ?></div>
        <div class="card-body">
            <p class="small text-body-secondary">A kernel update installed on disk only takes effect after a restart. A live patching service applies the same security fixes to the <em>running</em> kernel<?= ($livepatch['running_kernel'] ?? '') !== '' ? ' (<span class="font-monospace">' . e((string) $livepatch['running_kernel']) . '</span>)' : '' ?> without one. NimVor uses it to tell you a restart is optional; you install and remove the patching client yourself, following the provider's official instructions.</p>
            <div class="list-group list-group-flush">
            <?php foreach ((array) $livepatch['providers'] as $lp): if (!$lp['installed'] && empty($lp['set_up_hint']) && empty($lp['can_set_up'])) { continue; } ?>
                <div class="list-group-item px-0">
                    <div class="d-flex justify-content-between flex-wrap gap-1">
                        <div class="fw-semibold"><?= e((string) $lp['label']) ?></div>
                        <div class="small"><?php if (array_key_exists('state_label', $lp)): $sc = (string) ($lp['state_code'] ?? ''); $cls = ['patch_applied' => 'success', 'connected_operational' => 'info', 'patch_available' => 'warning', 'installed_disabled' => 'warning', 'enabled_unregistered' => 'warning', 'registered_disconnected' => 'danger', 'unsupported_kernel' => 'danger', 'provider_error' => 'danger', 'not_installed' => 'secondary'][$sc] ?? 'secondary'; ?><span class="badge text-bg-<?= e($cls) ?>" title="<?= e((string) $lp['state_explain']) ?>"><?= e((string) $lp['state_label']) ?></span><?php elseif (!$lp['installed']): ?><span class="nim-muted">not installed</span><?php elseif ($lp['active']): ?><span class="text-success">covers this kernel</span><?php else: ?><span class="text-warning-emphasis"><?= e((string) ($lp['state'] !== '' ? $lp['state'] : 'not active')) ?></span><?php endif; ?></div>
                    </div>
                    <?php if ($lp['installed'] && $lp['state'] !== '' && $lp['active']): ?><div class="small text-body-secondary"><?= e((string) $lp['state']) ?><?= $lp['kernel'] !== '' ? ' · patches for ' . e((string) $lp['kernel']) : '' ?></div><?php endif; ?>
                    <?php if (array_key_exists('state_label', $lp) && $lp['installed']): ?>
                    <div class="small text-body-secondary"><?= e((string) $lp['state_explain']) ?></div>
                    <details class="small mt-1"><summary>Provider information</summary>
                        <table class="table table-sm mb-1"><tbody>
                        <?php $unv = (array) ($lp['unverified'] ?? []); $row = static function (string $label, string $key, string $value, bool $known) use ($unv): string {
                            $not = in_array($key, $unv, true) && $value === '';
                            return '<tr><th class="fw-normal nim-muted">' . e($label) . '</th><td>' . ($not ? '<span class="nim-muted" title="NimVor does not read this from the provider yet, and has not verified how against the vendor\'s documentation. It is not shown as none.">Not reported by NimVor yet</span>' : e($value !== '' ? $value : '—')) . '</td></tr>';
                        }; ?>
                        <?= $row('Provider', 'provider', (string) $lp['label'], true) ?>
                        <?= $row('Client version', 'client_version', (string) ($lp['client_version'] ?? ''), false) ?>
                        <?= $row('Running kernel', 'running_kernel', (string) ($livepatch['running_kernel'] ?? ''), true) ?>
                        <?= $row('Patches built for kernel', 'kernel_support', (string) ($lp['kernel'] ?? ''), false) ?>
                        <?= $row('Connection to the provider', 'connection', (string) ($lp['connection'] ?? ''), false) ?>
                        <?= $row('Last successful check', 'last_check', (string) ($lp['last_check'] ?? ''), false) ?>
                        <?= $row('Last applied patch', 'last_patch', (string) ($lp['last_patch'] ?? ''), false) ?>
                        <?= $row('CVEs addressed', 'cves', implode(', ', (array) ($lp['cves'] ?? [])), false) ?>
                        <?= $row('Security updates not applied or unsupported', 'unapplied_updates', implode(', ', (array) ($lp['unapplied'] ?? [])), false) ?>
                        </tbody></table>
                    </details>
                    <?php endif; ?>
                    <?php if (!empty($lp['detail'])): ?><div class="small text-body-secondary"><?= e((string) $lp['detail']) ?></div><?php endif; ?>
                    <?php if (!empty($lp['set_up_hint']) && !$lp['installed']): ?><div class="small text-body-secondary" data-lp-install-help="<?= e((string) $lp['id']) ?>"><?= e((string) $lp['set_up_hint']) ?><?php if (!empty($lp['docs_url']) && preg_match('#^https://#', (string) $lp['docs_url'])): ?> <a href="<?= e((string) $lp['docs_url']) ?>" target="_blank" rel="noopener noreferrer">Official documentation <i class="bi bi-box-arrow-up-right"></i></a><?php endif; ?></div><?php endif; ?>
                    <?php if ($canManage && !empty($lp['installed']) && !empty($lp['can_set_up']) && in_array($lp['id'], ['livepatch', 'kernelcare'], true) && !$lp['active']): ?>
                    <form class="row g-2 mt-1" method="post" action="<?= e($this->url('server.livepatch')) ?>" data-nim-busy autocomplete="off">
                        <?= $this->csrfField() ?><input type="hidden" name="provider" value="<?= e((string) $lp['id']) ?>">
                        <div class="col-md-8"><input class="form-control form-control-sm font-monospace" type="password" name="token" required minlength="8" maxlength="128" placeholder="<?= $lp['id'] === 'livepatch' ? 'Ubuntu Pro token' : 'KernelCare licence key' ?>" aria-label="<?= $lp['id'] === 'livepatch' ? 'Ubuntu Pro token' : 'KernelCare licence key' ?>" autocomplete="off"></div>
                        <div class="col-md-4"><button class="btn btn-sm btn-primary w-100"><?= $lp['id'] === 'livepatch' ? 'Enable' : 'Register key' ?></button></div>
                    </form>
                    <?php endif; ?>
                    <?php if ($canManage && $lp['id'] === 'kernelcare' && $lp['installed'] && (array_key_exists('can_update', $lp) ? !empty($lp['can_update']) : !empty($lp['active']))): ?>
                    <form class="mt-1" method="post" action="<?= e($this->url('server.livepatch.update')) ?>" data-nim-busy><?= $this->csrfField() ?><button class="btn btn-sm btn-outline-secondary">Update patches now</button></form>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            </div>
            <?php $cred = (array) ($livepatch['credentials'] ?? []); ?>
            <div class="small text-body-secondary mt-2" id="credential-notes">
                <div class="fw-semibold">How a token or key is handled</div>
                <ul class="ps-3 mb-1">
                    <li>It is sent to the server once and is not stored or written to the logs by NimVor; it is removed from any output NimVor shows or records.</li>
                    <?php foreach ((array) ($livepatch['providers'] ?? []) as $lpc): if (empty($lpc['credential']['detail'])) { continue; } ?><li><strong><?= e((string) $lpc['label']) ?>:</strong> <?= e((string) $lpc['credential']['detail']) ?></li><?php endforeach; ?>
                    <?php foreach ((array) ($cred['notes'] ?? []) as $line): ?><li><?= e((string) $line) ?></li><?php endforeach; ?>
                    <?php if (array_key_exists('process_list_hidden', $cred) && $cred['process_list_hidden'] === false): ?><li>Other accounts on this server can read a command's arguments while it runs: the process list is not hidden from them.</li><?php elseif (!array_key_exists('process_list_hidden', $cred) || $cred['process_list_hidden'] === null): ?><li>Whether the process list is hidden from other accounts could not be read.</li><?php endif; ?>
                </ul>
            </div>
            <p class="small text-body-secondary mb-0">NimVor never installs, downloads or removes a provider's client: you do that, following the provider's own instructions. KernelCare is a paid TuxCare service; Canonical Livepatch needs an Ubuntu Pro token.</p>
        </div>
    </div>
    <?php endif; ?>
</div>
</div>
</div>
<?php endif; ?>
