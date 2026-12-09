<?php
/**
 * @var \NimVor\View\View $this
 * @var array<string, mixed>|null $status
 * @var array<string, string> $accounts
 * @var list<array<string, mixed>> $streams
 * @var array<string, int|string> $summary
 * @var array<string, string> $filters
 * @var array<string, string> $accountChoices
 * @var array<string, mixed>|null $revealed
 */
$revealed = $revealed ?? null;
$errors = (array) ($errors ?? []);
$host = (string) ($status['hostname'] ?? 'localhost');
$maxPer = (int) ($status['max_per_account'] ?? 2);
$kinds = [
    'shoutcast' => ['SHOUTcast Server', 'SHOUTcast', (bool) ($status['shoutcast_installed'] ?? false)],
    'icecast' => ['Icecast Server', 'Icecast', (bool) ($status['icecast_installed'] ?? false)],
];
$tabButton = static fn (string $id, string $icon, string $label, string $extra = '', bool $active = false): string => '<button type="button" role="tab" class="' . ($active ? 'active' : '') . '" data-bs-toggle="tab" data-bs-target="#' . $id . '" aria-controls="' . $id . '" aria-selected="' . ($active ? 'true' : 'false') . '"><i class="bi bi-' . $icon . ' me-1"></i>' . $label . $extra . '</button>';
$unavailable = '<span class="text-body-secondary" title="The streaming server does not report this">Unavailable</span>';
$n = static fn ($v): string => $v === null ? '' : number_format((int) $v);
$sortLink = function (string $key, string $label) use ($filters): string {
    $q = array_filter(['q' => $filters['q'], 'kind' => $filters['kind'], 'state' => $filters['state'], 'account' => $filters['account'], 'sort' => $key]);
    return '<a class="text-reset text-decoration-none" href="' . e($this->url('streaming')) . '?' . e(http_build_query($q)) . '#stream-tab-all">' . e($label) . ($filters['sort'] === $key ? ' <i class="bi bi-arrow-down-short"></i>' : '') . '</a>';
};
$filtered = $filters['q'] !== '' || $filters['kind'] !== '' || $filters['state'] !== '' || $filters['account'] !== '';
?>
<?php $this->start(); ?>Radio streaming<?php $this->end('title'); ?>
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

<?php if (!empty($streams) || !empty($summary['total'])): ?>
<div class="row g-3 mb-3">
    <?php foreach ([
        ['broadcast', 'Radio services', number_format((int) $summary['total']), (int) $summary['running'] . ' running'],
        ['broadcast-pin', 'SHOUTcast services', number_format((int) $summary['shoutcast']), (int) $summary['shoutcast_online'] . ' on air'],
        ['snow', 'Icecast services', number_format((int) $summary['icecast']), (int) $summary['icecast_online'] . ' on air'],
        ['record-circle', 'Broadcasting now', number_format((int) $summary['broadcasting']), 'with a source connected'],
        ['people', 'Listeners now', (int) $summary['listeners_known'] > 0 ? number_format((int) $summary['listeners']) : 'Unavailable', $summary['listeners_trend'] !== null ? ($summary['listeners_trend'] >= 0 ? '▲ ' : '▼ ') . abs((int) $summary['listeners_trend']) . '% vs the day before' : 'across all streams'],
        ['cloud-arrow-down', 'Traffic this month', (int) $summary['traffic'] > 0 ? format_bytes((int) $summary['traffic']) : 'Unavailable', (int) $summary['today'] > 0 ? format_bytes((int) $summary['today']) . ' today' : 'sent to listeners'],
    ] as [$icon, $label, $value, $note]): ?>
    <div class="col-6 col-lg-4 col-xl-2"><div class="nim-stat-card"><i class="bi bi-<?= e($icon) ?>" aria-hidden="true"></i><div><div class="nim-stat-label"><?= e($label) ?></div><div class="nim-stat-value"><?= e((string) $value) ?></div><div class="nim-stat-note"><?= e($note) ?></div></div></div></div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="d-flex justify-content-end mb-3">
    <div class="dropdown">
        <button class="btn btn-primary" type="button" data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Create service <i class="bi bi-chevron-down ms-1" aria-hidden="true"></i></button>
        <ul class="dropdown-menu dropdown-menu-end">
            <li><a class="dropdown-item" href="#stream-tab-shoutcast"><i class="bi bi-broadcast-pin me-2" aria-hidden="true"></i>SHOUTcast stream</a></li>
            <li><a class="dropdown-item" href="#stream-tab-icecast"><i class="bi bi-snow me-2" aria-hidden="true"></i>Icecast stream</a></li>
        </ul>
    </div>
</div>

<div data-nim-hash-tabs>
<div class="nim-subtabs" role="tablist">
    <?= $tabButton('stream-tab-all', 'list-ul', 'All services', ' <span class="badge rounded-pill text-bg-light border fw-normal">' . (int) $summary['total'] . '</span>', true) ?>
    <?php foreach ($kinds as $kind => [$label, , $installed]): ?><?= $tabButton('stream-tab-' . $kind, $kind === 'icecast' ? 'snow' : 'broadcast-pin', $label) ?><?php endforeach; ?>
</div>
<div class="tab-content">

<div class="tab-pane fade show active" id="stream-tab-all" role="tabpanel">
<div class="row g-3 mb-3">
    <?php foreach ($kinds as $kind => [$label, $short, $installed]):
        $count = (int) $summary[$kind]; $trend = $summary[$kind . '_trend'] ?? null; ?>
    <div class="col-lg-6"><div class="card h-100"><div class="card-body">
        <div class="d-flex align-items-start justify-content-between gap-2">
            <div><div class="d-flex align-items-center gap-2"><i class="bi bi-<?= $kind === 'icecast' ? 'snow' : 'broadcast-pin' ?> fs-4 text-primary" aria-hidden="true"></i><h2 class="h5 mb-0"><?= e($short) ?> Server</h2>
                <?= $installed ? $this->statusBadge('active', 'installed') : $this->statusBadge('inactive', 'not installed') ?></div>
                <div class="small text-body-secondary"><?= $kind === 'icecast' ? 'Open source streaming server' : 'Internet radio streaming (proprietary)' ?></div></div>
            <?php if ($trend !== null): ?><span class="badge <?= $trend >= 0 ? 'text-bg-success' : 'text-bg-secondary' ?>" title="Listeners in the last 24 hours compared with the 24 hours before"><i class="bi bi-arrow-<?= $trend >= 0 ? 'up' : 'down' ?>-right" aria-hidden="true"></i> <?= abs($trend) ?>%</span><?php endif; ?>
        </div>
        <div class="row text-center my-3 g-2">
            <div class="col-4"><div class="nim-stat-label">Streams</div><div class="nim-stat-value"><?= $count ?></div></div>
            <div class="col-4"><div class="nim-stat-label">Listeners now</div><div class="nim-stat-value"><?= $count > 0 ? number_format((int) $summary[$kind . '_listeners']) : '—' ?></div></div>
            <div class="col-4"><div class="nim-stat-label">Traffic today</div><div class="nim-stat-value"><?= (int) $summary[$kind . '_today'] > 0 ? e(format_bytes((int) $summary[$kind . '_today'])) : '—' ?></div></div>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <a class="btn btn-sm btn-primary" href="#stream-tab-<?= e($kind) ?>"><?= $installed ? 'Manage streams' : 'Install' ?></a>
            <?php if ($installed && $count > 0): ?>
                <form method="post" action="<?= e($this->url('streaming.kind.control', ['kind' => $kind])) ?>" data-nim-busy><?= $this->csrfField() ?><input type="hidden" name="action" value="start"><button class="btn btn-sm btn-outline-secondary" type="submit">Start all</button></form>
                <form method="post" action="<?= e($this->url('streaming.kind.control', ['kind' => $kind])) ?>" data-nim-busy data-nim-confirm="Stop every <?= e($short) ?> stream? All their listeners are disconnected."><?= $this->csrfField() ?><input type="hidden" name="action" value="stop"><button class="btn btn-sm btn-outline-danger" type="submit">Stop all</button></form>
            <?php endif; ?>
        </div>
    </div></div></div>
    <?php endforeach; ?>
</div>
    <div class="nim-panel mb-3" data-nim-dt>
        <form class="nim-actionbar flex-wrap gap-2" method="get" action="<?= e($this->url('streaming')) ?>">
            <div class="fw-semibold me-auto">All radio streams</div>
            <input class="form-control form-control-sm w-auto" type="search" name="q" value="<?= e($filters['q']) ?>" placeholder="Search stations…" aria-label="Search stations">
            <select class="form-select form-select-sm w-auto" name="kind" aria-label="Server type"><option value="">All servers</option><option value="shoutcast"<?= $filters['kind'] === 'shoutcast' ? ' selected' : '' ?>>SHOUTcast</option><option value="icecast"<?= $filters['kind'] === 'icecast' ? ' selected' : '' ?>>Icecast</option></select>
            <select class="form-select form-select-sm w-auto" name="account" aria-label="Account"><option value="">All customers</option><?php foreach ($accountChoices as $a => $label): ?><option value="<?= e($a) ?>"<?= $filters['account'] === $a ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select>
            <select class="form-select form-select-sm w-auto" name="state" aria-label="Status"><option value="">All status</option><option value="online"<?= $filters['state'] === 'online' ? ' selected' : '' ?>>On air</option><option value="offline"<?= $filters['state'] === 'offline' ? ' selected' : '' ?>>Not broadcasting</option><option value="stopped"<?= $filters['state'] === 'stopped' ? ' selected' : '' ?>>Stopped</option></select>
            <input type="hidden" name="sort" value="<?= e($filters['sort']) ?>">
            <button class="btn btn-sm btn-outline-secondary" type="submit">Filter</button>
            <?php if ($filtered): ?><a class="btn btn-sm btn-link" href="<?= e($this->url('streaming')) ?>">Clear</a><?php endif; ?>
        </form>
        <?php if ($streams === []): ?>
            <div class="nim-empty-state"><i class="bi bi-broadcast" aria-hidden="true"></i><div><?= $filtered ? 'No stream matches these filters.' : 'No radio stream yet. Install a server and create a stream in its tab.' ?></div></div>
        <?php else: ?>
        <div class="nim-dtable table-responsive">
            <table class="table align-middle">
                <thead><tr><th>ID</th><th><?= $sortLink('name', 'Station') ?></th><th><?= $sortLink('customer', 'Customer') ?></th><th><?= $sortLink('type', 'Server') ?></th><th>Host</th><th><?= $sortLink('port', 'Port') ?></th><th>Mount</th><th>Format</th><th>Bitrate</th><th><?= $sortLink('listeners', 'Listeners') ?></th><th>Today</th><th><?= $sortLink('bandwidth', 'Traffic (month)') ?></th><th>Status</th><th class="text-end">Actions</th></tr></thead>
                <tbody>
                <?php foreach ($streams as $s): $sid = (string) $s['id']; $bit = $s['live_bitrate'] ?? ((int) $s['bitrate_kbps'] > 0 ? (int) $s['bitrate_kbps'] : null); ?>
                    <tr data-nim-row>
                        <td><code><?= e($sid) ?></code></td>
                        <td><a href="<?= e($this->url('radio.show', ['id' => $sid])) ?>"><?= e((string) $s['name']) ?></a><div class="small text-body-secondary"><code><?= e((string) $s['user']) ?></code></div></td>
                        <td><?= $s['customer'] !== '' ? e((string) $s['customer']) : '<span class="text-body-secondary">—</span>' ?></td>
                        <td><span class="badge <?= $s['kind'] === 'icecast' ? 'text-bg-info' : 'text-bg-warning' ?>"><?= $s['kind'] === 'icecast' ? 'Icecast' : 'SHOUTcast' ?></span></td>
                        <td><code><?= e($host) ?></code></td>
                        <td><?= (int) $s['port'] ?></td>
                        <td><code><?= e((string) $s['mount']) ?></code></td>
                        <td><?= e(strtoupper((string) $s['format'])) ?></td>
                        <td><?= $bit !== null ? (int) $bit . ' kbps' : '<span class="text-body-secondary">—</span>' ?></td>
                        <td><?= $s['listeners'] !== null ? $n($s['listeners']) : $unavailable ?> <span class="text-body-secondary">/ <?= $n($s['max_listeners']) ?></span></td>
                        <td><?= $s['today_bytes'] !== null ? e(format_bytes((int) $s['today_bytes'])) : $unavailable ?></td>
                        <td><?= $s['month_bytes'] !== null ? e(format_bytes((int) $s['month_bytes'])) : $unavailable ?></td>
                        <td><?= empty($s['active']) ? $this->statusBadge('inactive', 'stopped') : (!empty($s['online']) ? $this->statusBadge('active', 'on air') : $this->statusBadge('warning', 'no source')) ?></td>
                        <td class="text-end text-nowrap">
                            <?php if (!empty($status['proxy_ready']) && !empty($s['online'])): ?><button class="btn btn-sm btn-outline-primary" type="button" data-radio-listen="<?= e('/radio/' . (string) $s['token']) ?>" data-radio-name="<?= e((string) $s['name']) ?>" aria-label="Listen to <?= e((string) $s['name']) ?>"><i class="bi bi-play-fill" aria-hidden="true"></i></button><?php endif; ?>
                            <a class="btn btn-sm btn-outline-secondary" href="<?= e($this->url('radio.show', ['id' => $sid])) ?>">Details</a>
                            <?php if (empty($s['active'])): ?>
                                <form class="d-inline" method="post" action="<?= e($this->url('streaming.control', ['id' => $sid])) ?>" data-nim-busy><?= $this->csrfField() ?><input type="hidden" name="action" value="start"><button class="btn btn-sm btn-outline-success" type="submit"><i class="bi bi-play-fill me-1" aria-hidden="true"></i>Start</button></form>
                            <?php else: ?>
                                <form class="d-inline" method="post" action="<?= e($this->url('streaming.control', ['id' => $sid])) ?>" data-nim-busy data-nim-confirm="Stop the stream <?= e((string) $s['name']) ?>? Its listeners are disconnected."><?= $this->csrfField() ?><input type="hidden" name="action" value="stop"><button class="btn btn-sm btn-outline-secondary" type="submit"><i class="bi bi-stop-fill me-1" aria-hidden="true"></i>Stop</button></form>
                            <?php endif; ?>
                            <div class="dropdown d-inline-block">
                                <button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false" aria-label="More actions for <?= e((string) $s['name']) ?>"><i class="bi bi-three-dots-vertical" aria-hidden="true"></i></button>
                                <ul class="dropdown-menu dropdown-menu-end">
                                    <?php if (!empty($s['active'])): ?>
                                    <li><form method="post" action="<?= e($this->url('streaming.control', ['id' => $sid])) ?>" data-nim-busy><?= $this->csrfField() ?><input type="hidden" name="action" value="restart"><button class="dropdown-item" type="submit"><i class="bi bi-arrow-repeat me-2" aria-hidden="true"></i>Restart</button></form></li>
                                    <?php endif; ?>
                                    <li><form method="post" action="<?= e($this->url('streaming.secrets', ['id' => $sid])) ?>"><?= $this->csrfField() ?><button class="dropdown-item" type="submit"><i class="bi bi-key me-2" aria-hidden="true"></i>Show passwords</button></form></li>
                                    <li><form method="post" action="<?= e($this->url('streaming.update', ['id' => $sid])) ?>" data-nim-confirm="Give <?= e((string) $s['name']) ?> new passwords? The broadcaster is disconnected until it uses them."><?= $this->csrfField() ?><input type="hidden" name="rotate_passwords" value="1"><button class="dropdown-item" type="submit"><i class="bi bi-arrow-clockwise me-2" aria-hidden="true"></i>New passwords</button></form></li>
                                    <li><form method="post" action="<?= e($this->url('streaming.firewall', ['id' => $sid])) ?>" data-nim-busy><?= $this->csrfField() ?><button class="dropdown-item" type="submit" title="Allow port <?= e((string) $s['ports']) ?> again"><i class="bi bi-shield-check me-2" aria-hidden="true"></i>Open port again</button></form></li>
                                    <li><hr class="dropdown-divider"></li>
                                    <li><form method="post" action="<?= e($this->url('streaming.delete', ['id' => $sid])) ?>" data-nim-confirm="Delete the stream <?= e((string) $s['name']) ?>? Its configuration and logs are removed, its listeners disconnected and its firewall port closed."><?= $this->csrfField() ?><button class="dropdown-item text-danger" type="submit"><i class="bi bi-trash me-2" aria-hidden="true"></i>Delete</button></form></li>
                                </ul>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
    <?php if (empty($status['proxy_ready']) && !empty($status['streams'])): ?>
        <div class="alert alert-info small"><i class="bi bi-info-circle me-1" aria-hidden="true"></i>The panel is not served by Nginx here (<code>sudo nimvor reinstall --public-https</code>), so streams have no HTTPS address and the embeddable player cannot play them. Listeners can still connect to <code>http://<?= e($host) ?>:PORT/mount</code> directly.</div>
    <?php endif; ?>
</div>

<?php foreach ($kinds as $kind => [$label, $short, $installed]): ?>
<div class="tab-pane fade" id="stream-tab-<?= e($kind) ?>" role="tabpanel">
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
        <div class="card"><div class="card-body">
            <h2 class="h6 mb-3">New <?= e($short) ?> stream</h2>
            <?php if ($accounts === []): ?>
                <p class="small text-body-secondary mb-0">Create a website first: a stream runs as a website's account.</p>
            <?php else: ?>
            <form class="row g-2 align-items-end" method="post" action="<?= e($this->url('streaming.create')) ?>" data-nim-busy novalidate>
                <?= $this->csrfField() ?><input type="hidden" name="kind" value="<?= e($kind) ?>">
                <div class="col-md-4"><label class="form-label small" for="st-user-<?= e($kind) ?>">Customer account</label>
                    <select class="form-select form-select-sm<?= isset($errors['user']) ? ' is-invalid' : '' ?>" id="st-user-<?= e($kind) ?>" name="user"><option value="">Choose…</option>
                        <?php foreach ($accounts as $u => $text): ?><option value="<?= e($u) ?>"><?= e($text) ?></option><?php endforeach; ?></select>
                    <?php if (isset($errors['user'])): ?><div class="invalid-feedback"><?= e($errors['user']) ?></div><?php endif; ?></div>
                <div class="col-md-4"><label class="form-label small" for="st-name-<?= e($kind) ?>">Station name</label>
                    <input class="form-control form-control-sm<?= isset($errors['name']) ? ' is-invalid' : '' ?>" id="st-name-<?= e($kind) ?>" name="name" maxlength="60" placeholder="My radio">
                    <?php if (isset($errors['name'])): ?><div class="invalid-feedback"><?= e($errors['name']) ?></div><?php endif; ?></div>
                <div class="col-md-2"><label class="form-label small" for="st-max-<?= e($kind) ?>">Max listeners</label>
                    <input class="form-control form-control-sm<?= isset($errors['max_listeners']) ? ' is-invalid' : '' ?>" id="st-max-<?= e($kind) ?>" name="max_listeners" type="number" min="1" max="10000" value="100">
                    <?php if (isset($errors['max_listeners'])): ?><div class="invalid-feedback"><?= e($errors['max_listeners']) ?></div><?php endif; ?></div>
                <div class="col-md-2"><label class="form-label small" for="st-fmt-<?= e($kind) ?>">Format</label>
                    <select class="form-select form-select-sm<?= isset($errors['format']) ? ' is-invalid' : '' ?>" id="st-fmt-<?= e($kind) ?>" name="format"><option value="mp3">MP3</option><option value="aac">AAC</option><?php if ($kind === 'icecast'): ?><option value="ogg">Ogg</option><option value="opus">Opus</option><?php endif; ?></select>
                    <?php if (isset($errors['format'])): ?><div class="invalid-feedback"><?= e($errors['format']) ?></div><?php endif; ?></div>
                <div class="col-md-2"><label class="form-label small" for="st-br-<?= e($kind) ?>">Bitrate (kbps)</label>
                    <input class="form-control form-control-sm<?= isset($errors['bitrate_kbps']) ? ' is-invalid' : '' ?>" id="st-br-<?= e($kind) ?>" name="bitrate_kbps" type="number" min="0" max="512" value="128">
                    <?php if (isset($errors['bitrate_kbps'])): ?><div class="invalid-feedback"><?= e($errors['bitrate_kbps']) ?></div><?php endif; ?></div>
                <?php if ($kind === 'icecast'): ?>
                <div class="col-md-2"><label class="form-label small" for="st-mount-<?= e($kind) ?>">Mount</label>
                    <input class="form-control form-control-sm<?= isset($errors['mount']) ? ' is-invalid' : '' ?>" id="st-mount-<?= e($kind) ?>" name="mount" maxlength="40" placeholder="/live">
                    <?php if (isset($errors['mount'])): ?><div class="invalid-feedback"><?= e($errors['mount']) ?></div><?php endif; ?></div>
                <?php endif; ?>
                <div class="col-auto"><button class="btn btn-sm btn-primary" type="submit">Create stream</button></div>
            </form>
            <div class="form-text mt-2">Each account may have <?= $maxPer ?> streams. A stream runs as the account, gets its own port from <?= (int) ($status['port_first'] ?? 8100) ?> to <?= (int) ($status['port_last'] ?? 8998) ?> and its own passwords. The format and bitrate describe what the broadcaster sends; the streaming server does not enforce them.</div>
            <?php endif; ?>
        </div></div>
    <?php endif; ?>
</div>
<?php endforeach; ?>

</div>
</div>
<script src="<?= e($this->asset('assets/js/radio-listen.js')) ?>"></script>
