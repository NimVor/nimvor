<?php
/**
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $stream
 * @var array<string, mixed> $settings
 * @var string $streamUrl
 * @var string $playerUrl
 * @var string $embed
 * @var list<array{t: int, listeners: float}> $history
 * @var int|null $uptime
 * @var bool $proxyReady
 * @var list<string>|null $logs
 * @var array<string, string>|null $revealed
 * @var bool $admin
 * @var array<string, mixed> $conn
 * @var array<string, bool> $can
 */
$s = $stream;
$sid = (string) $s['id'];
$errors = (array) ($errors ?? []);
$un = '<span class="text-body-secondary">Unavailable</span>';
$bit = $s['live_bitrate'] ?? ((int) $s['bitrate_kbps'] > 0 ? (int) $s['bitrate_kbps'] : null);
$host = (string) ($conn['host'] ?? $host ?? 'localhost');
$direct = 'http://' . $host . ':' . (int) $s['port'] . (string) $s['mount'];
$duration = static function (?int $sec): string {
    if ($sec === null) {
        return '';
    }
    $d = intdiv($sec, 86400); $h = intdiv($sec % 86400, 3600); $m = intdiv($sec % 3600, 60);
    return ($d > 0 ? $d . ' d ' : '') . ($h > 0 || $d > 0 ? $h . ' h ' : '') . $m . ' min';
};
$tabButton = static fn (string $id, string $icon, string $label, bool $active = false): string => '<button type="button" role="tab" class="' . ($active ? 'active' : '') . '" data-bs-toggle="tab" data-bs-target="#' . $id . '" aria-controls="' . $id . '" aria-selected="' . ($active ? 'true' : 'false') . '"><i class="bi bi-' . $icon . ' me-1"></i>' . $label . '</button>';
$series = array_map(static fn (array $p): array => ['listeners' => $p['listeners']], $history);
?>
<?php $this->start(); ?><?= e((string) $s['name']) ?><?php $this->end('title'); ?>
<?php $this->start(); ?><?= $s['kind'] === 'icecast' ? 'Icecast' : 'SHOUTcast' ?> radio stream · <a href="<?= e($this->url($admin ? 'streaming' : 'radio')) ?>">back to the list</a><?php $this->end('subtitle'); ?>

<?php if (is_array($revealed)): ?>
<div class="alert alert-warning">
    <div class="fw-semibold mb-1"><i class="bi bi-key me-1" aria-hidden="true"></i>Connection details for your broadcasting software</div>
    <dl class="row mb-1 small">
        <dt class="col-sm-3">Server</dt><dd class="col-sm-9"><code id="rc-host"><?= e((string) $host) ?></code> <button class="btn btn-sm btn-outline-secondary py-0" type="button" data-nim-copy="#rc-host" aria-label="Copy"><i class="bi bi-clipboard" aria-hidden="true"></i></button></dd>
        <dt class="col-sm-3">Port</dt><dd class="col-sm-9"><code id="rc-port"><?= e((string) $s['port']) ?></code> <button class="btn btn-sm btn-outline-secondary py-0" type="button" data-nim-copy="#rc-port" aria-label="Copy"><i class="bi bi-clipboard" aria-hidden="true"></i></button></dd>
        <?php if ($s['kind'] === 'icecast'): ?><dt class="col-sm-3">Mount</dt><dd class="col-sm-9"><code id="rc-mount"><?= e((string) $s['mount']) ?></code> <button class="btn btn-sm btn-outline-secondary py-0" type="button" data-nim-copy="#rc-mount" aria-label="Copy"><i class="bi bi-clipboard" aria-hidden="true"></i></button></dd><dt class="col-sm-3">User</dt><dd class="col-sm-9"><code id="rc-user">source</code> <button class="btn btn-sm btn-outline-secondary py-0" type="button" data-nim-copy="#rc-user" aria-label="Copy"><i class="bi bi-clipboard" aria-hidden="true"></i></button></dd><?php endif; ?>
        <dt class="col-sm-3">Source password</dt><dd class="col-sm-9"><code id="rs-pass"><?= e((string) $revealed['source_password']) ?></code> <button class="btn btn-sm btn-outline-secondary py-0" type="button" data-nim-copy="#rs-pass">Copy</button></dd>
        <?php if (isset($revealed['admin_password'])): ?><dt class="col-sm-3">Administration password</dt><dd class="col-sm-9"><code id="rc-admin"><?= e((string) $revealed['admin_password']) ?></code> <button class="btn btn-sm btn-outline-secondary py-0" type="button" data-nim-copy="#rc-admin" aria-label="Copy"><i class="bi bi-clipboard" aria-hidden="true"></i></button></dd><?php endif; ?>
    </dl>
    <textarea class="visually-hidden" id="rc-all" readonly aria-hidden="true" tabindex="-1"><?= e("Server: {$host}\nPort: " . (int) $s['port'] . ($s['kind'] === 'icecast' ? "\nMount: {$s['mount']}\nUser: source" : '') . "\nPassword: " . (string) $revealed['source_password']) ?></textarea>
    <button class="btn btn-sm btn-outline-secondary mb-2" type="button" data-nim-copy="#rc-all"><i class="bi bi-clipboard" aria-hidden="true"></i> Copy all connection details</button>
    <div class="small">Shown now only because you asked, and recorded in the audit log. Keep it private: anyone with it can broadcast on your stream.</div>
</div>
<?php endif; ?>

<div class="nim-panel mb-3"><div class="p-3 d-flex flex-wrap align-items-center gap-3">
    <i class="bi bi-broadcast fs-2 text-primary" aria-hidden="true"></i>
    <div class="me-auto">
        <div class="h5 mb-0"><?= e((string) $s['name']) ?> <?= empty($s['active']) ? $this->statusBadge('inactive', 'Stopped') : (!empty($s['online']) ? $this->statusBadge('active', 'On air') : $this->statusBadge('warning', 'Waiting for the source')) ?></div>
        <div class="small text-body-secondary"><code><?= e($sid) ?></code> · <?= $s['kind'] === 'icecast' ? 'Icecast' : 'SHOUTcast' ?></div>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <?php if ($proxyReady && !empty($s['online'])): ?><button class="btn btn-sm btn-primary" type="button" data-radio-listen="<?= e('/radio/' . (string) $s['token']) ?>" data-radio-name="<?= e((string) $s['name']) ?>"><i class="bi bi-play-fill me-1" aria-hidden="true"></i><span>Listen</span></button><?php endif; ?>
        <?php foreach (['start' => ['Start', 'play-fill'], 'restart' => ['Restart', 'arrow-repeat'], 'stop' => ['Stop', 'stop-fill']] as $op => [$text, $icon]): if (empty($can['control'])) { break; } if ($op === 'start' && !empty($s['active'])) { continue; } if ($op !== 'start' && empty($s['active'])) { continue; } ?>
            <form method="post" action="<?= e($this->url('radio.control', ['id' => $sid])) ?>" data-nim-busy<?= $op === 'stop' ? ' data-nim-confirm="Stop this stream? Your listeners are disconnected until you start it again."' : '' ?>><?= $this->csrfField() ?><input type="hidden" name="action" value="<?= e($op) ?>"><button class="btn btn-sm <?= $op === 'stop' ? 'btn-outline-danger' : 'btn-outline-secondary' ?>" type="submit"><i class="bi bi-<?= e($icon) ?> me-1" aria-hidden="true"></i><?= e($text) ?></button></form>
        <?php endforeach; ?>
        <?php if (!empty($can['create']) && !$admin): ?>
            <form method="post" action="<?= e($this->url('radio.delete', ['id' => $sid])) ?>" data-nim-busy data-nim-confirm="Delete this stream? Its listeners are disconnected and its configuration, settings and history are removed. This cannot be undone."><?= $this->csrfField() ?><button class="btn btn-sm btn-outline-danger" type="submit"><i class="bi bi-trash me-1" aria-hidden="true"></i>Delete</button></form>
        <?php endif; ?>
    </div>
</div></div>

<div class="row g-3 mb-3">
    <?php foreach ([
        ['people', 'Listeners now', $s['listeners'] !== null ? number_format((int) $s['listeners']) : $un, 'of ' . number_format((int) $s['max_listeners']) . ' allowed'],
        ['graph-up', 'Peak (last 24 h)', $s['peak_24h'] !== null ? number_format((int) $s['peak_24h']) : $un, $s['peak_listeners'] !== null ? 'since the source connected: ' . number_format((int) $s['peak_listeners']) : ''],
        ['speedometer2', 'Bitrate', $bit !== null ? (int) $bit . ' kbps' : $un, strtoupper((string) $s['format'])],
        ['clock-history', 'On air for', $uptime !== null ? e($duration($uptime)) : $un, 'from the recorded samples'],
        ['cloud-arrow-down', 'Traffic this month', $s['month_bytes'] !== null ? e(format_bytes((int) $s['month_bytes'])) : $un, $s['month_since'] ? 'since ' . gmdate('M j', (int) $s['month_since']) : ''],
        ['heart-pulse', 'Server', empty($s['active']) ? 'Stopped' : ($s['reachable'] === null ? $un : ($s['reachable'] ? 'Answering' : 'Not answering')), !empty($s['sampled_at']) ? 'checked ' . gmdate('H:i', (int) $s['sampled_at']) . ' UTC' : ''],
    ] as [$icon, $label, $value, $note]): ?>
    <div class="col-6 col-lg-4 col-xl-2"><div class="nim-stat-card"><i class="bi bi-<?= e($icon) ?>" aria-hidden="true"></i><div><div class="nim-stat-label"><?= e($label) ?></div><div class="nim-stat-value"><?= $value ?></div><div class="nim-stat-note"><?= e((string) $note) ?></div></div></div></div>
    <?php endforeach; ?>
</div>

<div data-nim-hash-tabs>
<div class="nim-subtabs" role="tablist">
    <?= $tabButton('radio-tab-overview', 'link-45deg', 'Stream details', true) ?>
    <?php if (!empty($can['player'])): ?><?= $tabButton('radio-tab-player', 'play-circle', 'Player and embed') ?><?php endif; ?>
    <?= $tabButton('radio-tab-settings', 'sliders', 'Settings') ?>
    <?= $tabButton('radio-tab-logs', 'journal-text', 'Log') ?>
</div>
<div class="tab-content">

<div class="tab-pane fade show active" id="radio-tab-overview" role="tabpanel">
    <div class="row g-3">
        <div class="col-lg-7"><div class="card h-100"><div class="card-body">
            <h2 class="h6 mb-3">Stream details</h2>
            <?php if (empty($can['connection'])): ?>
                <p class="small text-body-secondary mb-0"><i class="bi bi-lock me-1" aria-hidden="true"></i>The connection details are not included in your hosting plan. Your hosting provider can switch them on.</p>
            <?php else: ?>
            <?php $listen = $proxyReady ? $conn['https_url'] : $conn['listen_url']; ?>
            <?php foreach (array_filter([['Listener address', 'rs-stream', $listen, $proxyReady ? 'HTTPS address for players and websites' : 'direct address (no HTTPS address: the panel is not served by Nginx)'], !empty($can['player']) ? ['Player page', 'rs-player', $conn['player_url'], 'a page you can share'] : null]) as [$label, $elId, $value, $hint]): ?>
            <div class="mb-3"><label class="form-label small mb-1" for="<?= e($elId) ?>"><?= e($label) ?> <span class="text-body-secondary">— <?= e($hint) ?></span></label>
                <div class="input-group input-group-sm"><input class="form-control" id="<?= e($elId) ?>" value="<?= e($value) ?>" readonly><button class="btn btn-outline-secondary" type="button" data-nim-copy="#<?= e($elId) ?>"><i class="bi bi-clipboard" aria-hidden="true"></i> Copy</button></div></div>
            <?php endforeach; ?>
            <h3 class="h6 mt-4">Connect your broadcasting software</h3>
            <dl class="row small mb-2">
                <dt class="col-sm-4">Server</dt><dd class="col-sm-8"><code id="rd-host"><?= e($conn['host']) ?></code> <button class="btn btn-sm btn-outline-secondary py-0" type="button" data-nim-copy="#rd-host" aria-label="Copy"><i class="bi bi-clipboard" aria-hidden="true"></i></button>
                    <?= $conn['custom'] === '' ? '<span class="badge text-bg-secondary fw-normal ms-1">server host name</span>' : ($conn['fallback'] ? '<span class="badge text-bg-warning fw-normal ms-1">fallback: DNS of ' . e($conn['custom']) . ' is not ready</span>' : '<span class="badge text-bg-success fw-normal ms-1">own domain</span>') ?></dd>
                <dt class="col-sm-4">Port</dt><dd class="col-sm-8"><code id="rd-port"><?= (int) $conn['port'] ?></code> <button class="btn btn-sm btn-outline-secondary py-0" type="button" data-nim-copy="#rd-port" aria-label="Copy"><i class="bi bi-clipboard" aria-hidden="true"></i></button><?= $s['kind'] === 'shoutcast' ? ' <span class="text-body-secondary">(and ' . ((int) $conn['port'] + 1) . ')</span>' : '' ?></dd>
                <?php if ($s['kind'] === 'icecast'): ?><dt class="col-sm-4">Mount</dt><dd class="col-sm-8"><code id="rd-mount"><?= e($conn['mount']) ?></code> <button class="btn btn-sm btn-outline-secondary py-0" type="button" data-nim-copy="#rd-mount" aria-label="Copy"><i class="bi bi-clipboard" aria-hidden="true"></i></button></dd><dt class="col-sm-4">User</dt><dd class="col-sm-8"><code id="rd-user">source</code> <button class="btn btn-sm btn-outline-secondary py-0" type="button" data-nim-copy="#rd-user" aria-label="Copy"><i class="bi bi-clipboard" aria-hidden="true"></i></button></dd><?php endif; ?>
                <?php if (!empty($s['extra_mounts'])): ?><dt class="col-sm-4">Other mountpoints</dt><dd class="col-sm-8"><?php foreach ((array) $s['extra_mounts'] as $m): ?><code class="me-2"><?= e((string) $m) ?></code><?php endforeach; ?></dd><?php endif; ?>
                <dt class="col-sm-4">Full address</dt><dd class="col-sm-8"><code id="rd-full"><?= e($conn['source_url']) ?></code> <button class="btn btn-sm btn-outline-secondary py-0" type="button" data-nim-copy="#rd-full" aria-label="Copy"><i class="bi bi-clipboard" aria-hidden="true"></i></button><div class="text-body-secondary">replace PASSWORD with the source password</div></dd>
            </dl>
            <form method="post" action="<?= e($this->url('radio.secrets', ['id' => $sid])) ?>"><?= $this->csrfField() ?><button class="btn btn-sm btn-outline-secondary" type="submit"><i class="bi bi-key me-1" aria-hidden="true"></i>Show the source password</button><span class="small text-body-secondary ms-2">recorded in the audit log</span></form>

            <div class="nim-infobar mt-4" role="note"><i class="bi bi-diagram-3" aria-hidden="true"></i><div class="small">
                <div class="fw-semibold mb-1">DNS and firewall</div>
                <?php if ($conn['custom'] !== ''): ?>
                    <div class="mb-1"><strong>Domain:</strong> <code><?= e($conn['custom']) ?></code> —
                    <?php if ($conn['dns']['state'] === 'ok'): ?>its DNS record points at this server, so it is used.
                    <?php elseif ($conn['dns']['state'] === 'mismatch'): ?>its DNS record points at <code><?= e(implode(', ', $conn['dns']['found'])) ?></code>, not at this server (<code><?= e(implode(', ', $conn['dns']['expected'])) ?></code>). Until it does, <code><?= e($conn['server_host']) ?></code> is given out instead.
                    <?php else: ?>it has no DNS record yet. Create an <strong>A</strong> record (and an <strong>AAAA</strong> record if the server has an IPv6 address) for it pointing at <code><?= e(implode(', ', $conn['dns']['expected']) ?: $conn['server_host']) ?></code>. Until then, <code><?= e($conn['server_host']) ?></code> is given out instead.<?php endif; ?></div>
                <?php else: ?>
                    <div class="mb-1"><strong>Host name:</strong> this stream uses the server's host name <code><?= e($conn['server_host']) ?></code>. <?= $admin ? 'Set a domain of its own under Settings; its DNS record must point at this server.' : 'Your hosting provider can give it a domain of its own.' ?></div>
                <?php endif; ?>
                <div><strong>Firewall:</strong> TCP port <code><?= e($conn['ports']) ?></code> must be reachable from where you broadcast and where listeners connect. NimVor opened it in this server's firewall; a firewall at your hosting provider (a cloud security group) has to allow it too.</div>
            </div></div>
            <?php endif; ?>
        </div></div></div>
        <div class="col-lg-5"><div class="card"><div class="card-body">
            <h2 class="h6 mb-2">Listeners over the last 24 hours</h2>
            <?= $this->partial('radio/_bars', ['history' => $history]) ?>
        </div></div>
        <div class="card mt-3"><div class="card-body">
            <h2 class="h6 mb-3">Monthly traffic</h2>
            <?php $q = (array) ($quota ?? ['used' => 0, 'limit' => 0, 'percent' => 0]); $pct = max(0, min(100, (int) $q['percent'])); ?>
            <?php if ((int) $q['limit'] > 0): ?>
            <div class="d-flex align-items-center gap-3">
                <svg class="nim-ring<?= (int) $q['percent'] >= 100 ? ' is-over' : ((int) $q['percent'] >= 80 ? ' is-warn' : '') ?>" viewBox="0 0 36 36" width="84" height="84" role="img" aria-label="<?= (int) $q['percent'] ?>% of the monthly radio traffic used">
                    <circle class="nim-ring-track" cx="18" cy="18" r="15.9155" fill="none" stroke-width="3.5"/>
                    <circle class="nim-ring-bar" cx="18" cy="18" r="15.9155" fill="none" stroke-width="3.5" stroke-dasharray="<?= $pct ?> <?= 100 - $pct ?>" transform="rotate(-90 18 18)"/>
                    <text class="nim-ring-text" x="18" y="20.5" text-anchor="middle"><?= (int) $q['percent'] ?>%</text>
                </svg>
                <div class="small"><div class="fw-semibold"><?= number_format((int) $q['used']) ?> MB of <?= number_format((int) $q['limit']) ?> MB</div>
                    <div class="text-body-secondary">sent by all your radio streams this month</div>
                    <?php if ((int) $q['percent'] >= 100): ?><div class="text-danger mt-1">Over the plan's traffic. Your streams keep running; ask your hosting provider for a larger plan.</div><?php endif; ?></div>
            </div>
            <?php else: ?>
            <div class="small"><?= (int) $q['used'] > 0 ? '<span class="fw-semibold">' . number_format((int) $q['used']) . ' MB</span> sent this month. ' : '' ?><span class="text-body-secondary">Your plan sets no limit on radio traffic.</span></div>
            <?php endif; ?>
        </div></div>
        </div>
    </div>
</div>

<?php if (!empty($can['player'])): ?>
<div class="tab-pane fade" id="radio-tab-player" role="tabpanel">
    <div class="row g-3">
        <div class="col-lg-5"><div class="card h-100"><div class="card-body">
            <h2 class="h6 mb-3">Player settings</h2>
            <form method="post" action="<?= e($this->url('radio.player', ['id' => $sid])) ?>" data-nim-busy>
                <?= $this->csrfField() ?>
                <div class="mb-2"><label class="form-label small" for="pl-title">Title</label><input class="form-control form-control-sm" id="pl-title" name="title" maxlength="60" value="<?= e((string) $settings['title']) ?>" placeholder="<?= e((string) $s['name']) ?>"></div>
                <div class="mb-2"><label class="form-label small" for="pl-logo">Station logo (https address of an image, optional)</label><input class="form-control form-control-sm" id="pl-logo" name="logo_url" maxlength="300" inputmode="url" value="<?= e((string) $settings['logo_url']) ?>" placeholder="https://example.com/logo.png"></div>
                <div class="row g-2 mb-2">
                    <div class="col-4"><label class="form-label small" for="pl-theme">Theme</label><select class="form-select form-select-sm" id="pl-theme" name="theme"><option value="dark"<?= $settings['theme'] === 'dark' ? ' selected' : '' ?>>Dark</option><option value="light"<?= $settings['theme'] === 'light' ? ' selected' : '' ?>>Light</option></select></div>
                    <div class="col-4"><label class="form-label small" for="pl-width">Width</label><input class="form-control form-control-sm" id="pl-width" name="width" value="<?= e((string) $settings['width']) ?>" placeholder="100% or pixels"></div>
                    <div class="col-4"><label class="form-label small" for="pl-height">Height (px)</label><input class="form-control form-control-sm" id="pl-height" name="height" type="number" min="80" max="600" value="<?= (int) $settings['height'] ?>"></div>
                </div>
                <?php foreach (['show_name' => 'Show the station name', 'show_listeners' => 'Show the listener count', 'show_bitrate' => 'Show the bitrate', 'show_volume' => 'Show the volume control'] as $k => $text): ?>
                    <div class="form-check"><input class="form-check-input" type="checkbox" name="<?= e($k) ?>" value="1" id="pl-<?= e($k) ?>"<?= !empty($settings[$k]) ? ' checked' : '' ?>><label class="form-check-label small" for="pl-<?= e($k) ?>"><?= e($text) ?></label></div>
                <?php endforeach; ?>
                <div class="form-text my-2">The player never starts by itself: browsers block sound that starts without a click. A live stream has no playback progress and the servers send no album artwork, so neither is offered.</div>
                <button class="btn btn-sm btn-primary" type="submit">Save player settings</button>
            </form>
        </div></div></div>
        <div class="col-lg-7"><div class="card h-100"><div class="card-body">
            <h2 class="h6 mb-2">Preview</h2>
            <?php if (!$proxyReady): ?><div class="alert alert-warning small">The preview and embed code need the panel to be served by Nginx over HTTPS (<code>sudo nimvor reinstall --public-https</code>); without it the player cannot reach the stream.</div><?php endif; ?>
            <iframe class="radio-preview" src="<?= e($playerUrl) ?>" width="<?= e((string) $settings['width'] === '100%' ? '100%' : (string) (int) $settings['width']) ?>" height="<?= (int) $settings['height'] ?>" frameborder="0" loading="lazy" title="Player preview"></iframe>
            <h2 class="h6 mt-3 mb-2">Embed code</h2>
            <textarea class="form-control form-control-sm font-monospace" id="rs-embed" rows="8" readonly><?= e($embed) ?></textarea>
            <div class="mt-2 d-flex gap-2"><button class="btn btn-sm btn-outline-secondary" type="button" data-nim-copy="#rs-embed"><i class="bi bi-clipboard" aria-hidden="true"></i> Copy embed code</button></div>
        </div></div></div>
    </div>
</div>

<?php endif; ?>

<div class="tab-pane fade" id="radio-tab-settings" role="tabpanel">
    <div class="row g-3">
        <div class="col-lg-6"><div class="card h-100"><div class="card-body">
            <h2 class="h6 mb-3">Stream settings</h2>
            <?php if (empty($can['manage'])): ?><p class="small text-body-secondary mb-0"><i class="bi bi-lock me-1" aria-hidden="true"></i>Changing the stream's settings is not included in your hosting plan.</p><?php else: ?>
            <form method="post" action="<?= e($this->url('radio.settings', ['id' => $sid])) ?>" data-nim-busy>
                <?= $this->csrfField() ?>
                <div class="mb-2"><label class="form-label small" for="ss-name">Station name</label><input class="form-control form-control-sm<?= isset($errors['name']) ? ' is-invalid' : '' ?>" id="ss-name" name="name" maxlength="60" value="<?= e((string) $s['name']) ?>"><?php if (isset($errors['name'])): ?><div class="invalid-feedback"><?= e($errors['name']) ?></div><?php endif; ?></div>
                <div class="row g-2 mb-2">
                    <div class="col-6"><label class="form-label small" for="ss-fmt">Audio format</label><select class="form-select form-select-sm" id="ss-fmt" name="format"><?php foreach ($s['kind'] === 'shoutcast' ? ['mp3' => 'MP3', 'aac' => 'AAC'] : ['mp3' => 'MP3', 'aac' => 'AAC', 'ogg' => 'Ogg', 'opus' => 'Opus'] as $v => $t): ?><option value="<?= e($v) ?>"<?= $s['format'] === $v ? ' selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select></div>
                    <div class="col-6"><label class="form-label small" for="ss-br">Bitrate (kbps)</label><input class="form-control form-control-sm<?= isset($errors['bitrate_kbps']) ? ' is-invalid' : '' ?>" id="ss-br" name="bitrate_kbps" type="number" min="0" max="512" value="<?= (int) $s['bitrate_kbps'] ?>"><?php if (isset($errors['bitrate_kbps'])): ?><div class="invalid-feedback"><?= e($errors['bitrate_kbps']) ?></div><?php endif; ?></div>
                </div>
                <div class="form-text mb-2">Format and bitrate describe what your broadcasting software sends; they are shown to listeners and used by the player. Saving restarts the stream, which briefly disconnects the broadcaster and the listeners.</div>
                <button class="btn btn-sm btn-primary" type="submit">Save</button>
            </form>
            <?php endif; ?>
        </div></div></div>
        <?php if ($admin): ?>
        <div class="col-lg-6"><div class="card h-100"><div class="card-body">
            <h2 class="h6 mb-3">Server settings <span class="badge text-bg-secondary fw-normal">administrator</span></h2>
            <form method="post" action="<?= e($this->url('streaming.update', ['id' => $sid])) ?>" data-nim-busy>
                <?= $this->csrfField() ?><input type="hidden" name="back" value="detail">
                <div class="row g-2 mb-2">
                    <div class="col-6"><label class="form-label small" for="sv-max">Maximum listeners</label><input class="form-control form-control-sm" id="sv-max" name="max_listeners" type="number" min="1" max="10000" value="<?= (int) $s['max_listeners'] ?>"></div>
                    <?php if ($s['kind'] === 'icecast'): ?><div class="col-6"><label class="form-label small" for="sv-mount">Main mountpoint</label><input class="form-control form-control-sm" id="sv-mount" name="mount" maxlength="40" value="<?= e((string) $s['mount']) ?>"></div>
                    <div class="col-7"><label class="form-label small" for="sv-host">Own domain (empty = the server's host name)</label><input class="form-control form-control-sm<?= isset($errors['hostname']) ? ' is-invalid' : '' ?>" id="sv-host" name="hostname" maxlength="253" value="<?= e((string) ($s['hostname'] ?? '')) ?>" placeholder="radio.example.com"><?php if (isset($errors['hostname'])): ?><div class="invalid-feedback"><?= e($errors['hostname']) ?></div><?php endif; ?></div>
                    <div class="col-5"><label class="form-label small" for="sv-port">Port</label><input class="form-control form-control-sm<?= isset($errors['port']) ? ' is-invalid' : '' ?>" id="sv-port" name="port" type="number" min="8100" max="8998" value="<?= (int) $s['port'] ?>"><?php if (isset($errors['port'])): ?><div class="invalid-feedback"><?= e($errors['port']) ?></div><?php endif; ?></div>
                    <div class="col-12"><label class="form-label small" for="sv-extra">Extra mountpoints (up to 4, separated by commas)</label><input class="form-control form-control-sm<?= isset($errors['extra_mounts']) ? ' is-invalid' : '' ?>" id="sv-extra" name="extra_mounts" value="<?= e(implode(', ', (array) ($s['extra_mounts'] ?? []))) ?>" placeholder="/rock, /jazz"><?php if (isset($errors['extra_mounts'])): ?><div class="invalid-feedback"><?= e($errors['extra_mounts']) ?></div><?php endif; ?><div class="form-text">Each is a separate feed with the same listener limit; listeners and traffic are counted for the station. Only the main one has an HTTPS address and a player.</div></div><?php endif; ?>
                </div>
                <button class="btn btn-sm btn-primary" type="submit">Save server settings</button>
            </form>
            <div class="small text-body-secondary mt-3">Port <?= (int) $s['port'] ?> · account <code><?= e((string) $s['user']) ?></code>. Customers cannot change these.</div>
        </div></div></div>
        <?php endif; ?>
    </div>
</div>

<div class="tab-pane fade" id="radio-tab-logs" role="tabpanel">
    <div class="card"><div class="card-body">
        <h2 class="h6 mb-2">Server log</h2>
        <?php if ($logs === null): ?>
            <p class="small text-body-secondary">The last lines of your stream server's own log. Listener addresses are not part of it.</p>
            <a class="btn btn-sm btn-outline-secondary" href="<?= e($this->url('radio.show', ['id' => $sid])) ?>?logs=1#radio-tab-logs">Show the log</a>
        <?php elseif ($logs === []): ?>
            <p class="small text-body-secondary mb-0">Nothing has been logged yet.</p>
        <?php else: ?>
            <pre class="small mb-0 radio-log"><?= e(implode("\n", $logs)) ?></pre>
        <?php endif; ?>
    </div></div>
</div>

</div>
</div>
<script src="<?= e($this->asset('assets/js/radio-listen.js')) ?>"></script>
