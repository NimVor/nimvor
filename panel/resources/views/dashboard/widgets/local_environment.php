<?php
/**
 * How this installation is reached and what runs for development.
 *
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $d
 */
$net = $d['net'] ?? null;
$kinds = ['localhost' => 'This computer only', 'lan' => 'Local network', 'all' => 'Every address', 'address' => 'Specific addresses', 'unknown' => 'Unknown'];
$cfg = $net !== null ? (array) ($net['configured'] ?? []) : [];
$cert = $net !== null ? (array) ($net['certificate'] ?? []) : [];
$ca = $net !== null ? (array) ($net['local_ca'] ?? []) : [];
$rec = $d['recovery'] ?? null;
?>
<table class="table table-sm mb-2"><tbody>
<?php if ($net !== null && !empty($net['supported'])): ?>
    <tr><td>Panel reachable from</td><td class="text-end"><?= e($kinds[$net['kind'] ?? 'unknown'] ?? 'Unknown') ?><?= !empty($cfg['mode']) ? ' <span class="text-body-secondary">(chosen: ' . e((string) $cfg['mode']) . ')</span>' : ' <span class="text-body-secondary">(as installed)</span>' ?></td></tr>
    <?php if (!empty($net['install_profile'])): $pl = ['desktop-dev' => 'Desktop / laptop developer', 'local-server' => 'Local development server', 'lan-server' => 'LAN server', 'public-server' => 'VPS / dedicated public server', 'custom' => 'Custom']; ?>
    <tr><td>Installed as</td><td class="text-end"><?= e($pl[$net['install_profile']] ?? (string) $net['install_profile']) ?></td></tr>
    <?php endif; ?>
    <tr><td>Open it at</td><td class="text-end font-monospace"><?php foreach ((array) $net['urls'] as $u): ?><div><a href="<?= e((string) $u) ?>"><?= e((string) $u) ?></a></div><?php endforeach; ?></td></tr>
    <tr><td>Certificate</td><td class="text-end"><?= $cert === [] || empty($cert['names']) ? 'N/A' : (!empty($cert['local_ca']) ? 'local CA' : (!empty($cert['self_signed']) ? 'self-signed' : 'public CA')) . ', ' . (int) ($cert['days_left'] ?? 0) . ' days left' ?></td></tr>
    <tr><td>Local CA</td><td class="text-end"><?= empty($ca['exists']) ? 'not created' : (!empty($ca['trusted']) ? '<span class="text-success">trusted here</span>' : '<span class="text-warning">not trusted here</span>') ?></td></tr>
<?php elseif ($net !== null): ?>
    <tr><td>Panel access</td><td class="text-end text-body-secondary">not served by Nginx over HTTPS</td></tr>
<?php endif; ?>
<?php if ((array) $d['interfaces'] !== []): ?>
    <tr><td>Addresses</td><td class="text-end font-monospace"><?php foreach (array_slice((array) $d['interfaces'], 0, 4) as $i): ?><div><?= e((string) $i['address']) ?> <span class="text-body-secondary"><?= e((string) $i['name']) ?></span></div><?php endforeach; ?></td></tr>
<?php endif; ?>
<?php if ($d['domains'] !== null): ?>
    <tr><td>Local domains</td><td class="text-end"><a href="<?= e($this->url('server.localdomains')) ?>"><?= (int) $d['domains']['count'] ?></a><?= (int) $d['domains']['count'] > 0 ? ' · ' . (int) $d['domains']['resolving'] . ' resolving' : '' ?></td></tr>
<?php endif; ?>
<?php if ($d['mail'] !== null): ?>
    <tr><td>Mail inbox</td><td class="text-end"><a href="<?= e($this->url('server.mailinbox')) ?>"><?= !empty($d['mail']['running']) ? 'on, port ' . (int) $d['mail']['port'] . ' · ' . (int) $d['mail']['messages'] . ' messages' : 'off' ?></a></td></tr>
<?php endif; ?>
<?php if ($rec !== null): ?>
    <tr><td>Sleep recovery</td><td class="text-end"><a href="<?= e($this->url('server.recovery')) ?>"><?= !empty($rec['enabled']) ? 'on' : 'off' ?></a><?= (int) $rec['resumes'] > 0 ? ' · woke ' . (int) $rec['resumes'] . '×' : '' ?><?= (int) $rec['failed'] > 0 ? ' · <span class="text-warning">' . (int) $rec['failed'] . ' failed service' . ((int) $rec['failed'] === 1 ? '' : 's') . '</span>' : '' ?></td></tr>
<?php endif; ?>
</tbody></table>
<?php foreach ((array) $d['port_conflicts'] as $c): ?><div class="text-danger small">Port <?= (int) $c['port'] ?> is also used by <span class="font-monospace"><?= e((string) $c['process']) ?></span>.</div><?php endforeach; ?>
