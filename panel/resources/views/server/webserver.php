<?php
/**
 * Server → Web Server. Which web server serves the websites, who owns ports 80 and 443, each supported engine's state, and
 * what each website runs on. Nginx is the default and the only engine NimVor builds website configuration for; this page
 * changes nothing and does not offer a switch.
 *
 * @var \NimVor\View\View $this
 * @var array<string, mixed>|null $status
 * @var array<string, mixed>|null $tomcat
 * @var array<string, mixed>|null $http3
 * @var array{sites: list<array<string, mixed>>}|null $preview the Apache preview just asked for
 * @var list<array{domain: string, kind: string, runtime: string, detail: string}> $runtimes
 */
$status = is_array($status ?? null) ? $status : null;
$tomcat = is_array($tomcat ?? null) ? $tomcat : null;
$http3 = is_array($http3 ?? null) ? $http3 : null;
$preview = is_array($preview ?? null) ? $preview : null;
$migrationOpen = $preview !== null;
$canManage = $this->can(\NimVor\Security\Permissions::SERVER_MANAGE);
$levels = ['invalid' => ['danger', 'Invalid'], 'unsupported' => ['danger', 'Not translated'], 'changed' => ['warning', 'Changed'], 'review' => ['info', 'Review']];
$engines = [];
foreach ((array) ($status['engines'] ?? []) as $e) {
    $engines[(string) $e['id']] = (array) $e;
}
$nginx = $engines['nginx'] ?? [];
$activeId = (string) ($status['active'] ?? 'nginx');
$activeEngine = $engines[$activeId] ?? $nginx;
$listeners = (array) ($status['listeners'] ?? []);
$conflicts = (array) ($status['conflicts'] ?? []);
$owner = static function (int $port) use ($listeners): ?array {
    foreach ($listeners as $l) {
        if ((int) $l['port'] === $port) {
            return (array) $l;
        }
    }
    return null;
};
?>
<?php $this->start(); ?>Web Server<?php $this->end('title'); ?>
<?php $this->start(); ?>Which web server runs your websites<?php $this->end('subtitle'); ?>

<?php if ($status === null): ?>
    <div class="alert alert-warning"><i class="bi bi-exclamation-triangle me-1"></i>The web server information is not available: the agent did not answer, or it is older than this page expects. Try again in a moment, or update NimVor.</div>
<?php else: ?>
<div data-nim-hash-tabs>
<div class="nim-subtabs" role="tablist">
    <button class="<?= !$migrationOpen ? 'active' : '' ?>" type="button" role="tab" data-bs-toggle="tab" data-bs-target="#ws-tab-overview" aria-controls="ws-tab-overview" aria-selected="<?= !$migrationOpen ? 'true' : 'false' ?>"><i class="bi bi-speedometer2 me-1"></i>Overview</button>
    <button type="button" role="tab" data-bs-toggle="tab" data-bs-target="#ws-tab-engines" aria-controls="ws-tab-engines" aria-selected="false"><i class="bi bi-hdd-network me-1"></i>Engines</button>
    <button type="button" role="tab" data-bs-toggle="tab" data-bs-target="#ws-tab-websites" aria-controls="ws-tab-websites" aria-selected="false"><i class="bi bi-globe me-1"></i>Websites <span class="badge text-bg-light"><?= count($runtimes) ?></span></button>
    <button class="<?= $migrationOpen ? 'active' : '' ?>" type="button" role="tab" data-bs-toggle="tab" data-bs-target="#ws-tab-migration" aria-controls="ws-tab-migration" aria-selected="<?= $migrationOpen ? 'true' : 'false' ?>"><i class="bi bi-arrow-left-right me-1"></i>Migration preview</button>
    <button type="button" role="tab" data-bs-toggle="tab" data-bs-target="#ws-tab-java" aria-controls="ws-tab-java" aria-selected="false"><i class="bi bi-cup-hot me-1"></i>Java (Tomcat)</button>
    <button type="button" role="tab" data-bs-toggle="tab" data-bs-target="#ws-tab-logs" aria-controls="ws-tab-logs" aria-selected="false"><i class="bi bi-journal-text me-1"></i>Logs</button>
</div>
<div class="tab-content">

<div class="tab-pane fade <?= !$migrationOpen ? 'show active' : '' ?>" id="ws-tab-overview" role="tabpanel">
    <?php foreach ((array) ($status['live_warnings'] ?? []) as $w): ?>
        <div class="alert alert-warning small"><i class="bi bi-exclamation-triangle me-1"></i>Apache is the web server and this setting has no Apache translation, so it does not take effect: <?= e((string) $w) ?></div>
    <?php endforeach; ?>
    <?php foreach ($conflicts as $c): ?>
        <div class="alert alert-warning small"><i class="bi bi-exclamation-triangle me-1"></i><?= e((string) $c) ?> Only one web server may own ports 80 and 443 on an address; NimVor will not start a second web server while another one holds them.</div>
    <?php endforeach; ?>
    <div class="card mb-3"><div class="card-body">
        <div class="d-flex flex-wrap align-items-center gap-3">
            <div class="fs-4 fw-semibold"><i class="bi bi-hdd-network me-2"></i><?= e((string) ($activeEngine['name'] ?? 'Nginx')) ?></div>
            <span class="badge text-bg-primary">Active web server</span>
            <?php if ($activeId === 'nginx'): ?><span class="badge text-bg-secondary">Default</span><?php endif; ?>
            <?php $nginx = $activeEngine; if (!empty($nginx['installed'])): ?>
                <span class="badge <?= !empty($nginx['running']) ? 'text-bg-success' : 'text-bg-danger' ?>"><?= !empty($nginx['running']) ? 'Running' : 'Stopped' ?></span>
                <?php if (($nginx['version'] ?? '') !== ''): ?><span class="text-body-secondary small">Version <?= e((string) $nginx['version']) ?></span><?php endif; ?>
                <?php if (isset($nginx['memory_bytes'])): ?><span class="text-body-secondary small">Memory <?= e(format_bytes((int) $nginx['memory_bytes'])) ?></span><?php endif; ?>
                <?php if (($nginx['config_ok'] ?? null) === true): ?><span class="badge text-bg-success">Configuration valid</span>
                <?php elseif (($nginx['config_ok'] ?? null) === false): ?><span class="badge text-bg-danger">Configuration invalid</span><?php endif; ?>
            <?php else: ?>
                <span class="badge text-bg-warning">Not installed</span>
            <?php endif; ?>
        </div>
        <?php if (($nginx['config_error'] ?? '') !== ''): ?><pre class="nim-pre small mt-3 mb-0"><?= e((string) $nginx['config_error']) ?></pre><?php endif; ?>
        <?php if ($activeId === 'apache'): ?>
        <p class="small text-body-secondary mt-3 mb-0">Apache serves the websites and the panel from NimVor's own instance (<code>nimvor-apache.service</code>). Nginx and its configuration are kept untouched, so you can go back from the <strong>Engines</strong> tab. Start, stop and restart are on <a href="<?= e($this->url('services')) ?>">Services</a>; a configuration is always tested before Apache is reloaded.</p>
        <?php else: ?>
        <p class="small text-body-secondary mt-3 mb-0">Nginx is the default web server and the one NimVor builds every website's configuration for. Its configuration is validated before every reload and put back if a change is refused. Start, stop and restart are on <a href="<?= e($this->url('services')) ?>">Services</a>; the configuration test, reload and tuning are on the <a href="<?= e($this->url('nginx')) ?>">Nginx page</a>.</p>
        <?php endif; ?>
    </div></div>
    <div class="card mb-3"><div class="card-header fw-semibold">Who owns ports 80 and 443</div>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0">
        <thead><tr><th>Port</th><th>Used by</th><th>Process</th></tr></thead>
        <tbody>
        <?php foreach ((array) ($status['ports'] ?? [80, 443]) as $port): $l = $owner((int) $port); ?>
            <tr>
                <td><code><?= (int) $port ?></code> <span class="text-body-secondary small"><?= (int) $port === 80 ? 'HTTP' : 'HTTPS' ?></span></td>
                <?php if ($l === null): ?>
                    <td colspan="2" class="text-body-secondary"><?= !empty($status['listeners_known']) ? 'Nothing is listening' : 'Could not be read on this server' ?></td>
                <?php else: ?>
                    <td><?= e((string) ($l['engine'] !== '' ? (($engines[$l['engine']]['name'] ?? $l['engine'])) : 'Other software')) ?></td>
                    <td><code><?= e((string) $l['process']) ?></code><?= (int) $l['pid'] > 0 ? ' <span class="text-body-secondary small">pid ' . (int) $l['pid'] . '</span>' : '' ?></td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div></div>
    <?php if ($http3 !== null): $fw = (string) ($http3['firewall']['state'] ?? 'unknown'); ?>
    <div class="card mb-3" id="http3">
        <div class="card-header d-flex flex-wrap gap-2 align-items-center"><span class="fw-semibold"><i class="bi bi-lightning-charge me-1"></i>HTTP/3 (QUIC)</span>
            <?php if (!empty($http3['enabled'])): ?><span class="badge text-bg-success">On</span><?php else: ?><span class="badge text-bg-secondary">Off</span><?php endif; ?>
        </div>
        <div class="card-body">
            <p class="small mb-2">HTTP/3 is the newest HTTP, over UDP port 443 instead of TCP. Pages load faster on slow or changing connections (mobile networks, Wi-Fi). Browsers learn about it from an <code>Alt-Svc</code> header on a normal HTTPS answer and switch by themselves; a visitor whose network blocks UDP simply keeps using HTTP/2, so nothing breaks.</p>
            <?php if (empty($http3['supported'])): ?>
                <div class="alert alert-warning small mb-0"><i class="bi bi-exclamation-triangle me-1"></i><?= e((string) ($http3['reason'] ?? 'This web server cannot serve HTTP/3.')) ?></div>
            <?php else: ?>
                <dl class="row small mb-2">
                    <dt class="col-sm-4">Nginx</dt><dd class="col-sm-8"><?= e((string) $http3['nginx_version']) ?> <span class="text-body-secondary">(has the HTTP/3 module)</span></dd>
                    <dt class="col-sm-4">HTTPS websites</dt><dd class="col-sm-8"><?= (int) $http3['websites_with_http3'] ?> of <?= (int) $http3['https_websites'] ?> serve HTTP/3<?= !empty($http3['enabled']) && (int) $http3['websites_with_http3'] < (int) $http3['https_websites'] ? ' <span class="text-body-secondary">(the others use a configuration NimVor did not write)</span>' : '' ?></dd>
                    <dt class="col-sm-4">Listening on UDP 443</dt><dd class="col-sm-8"><?= !empty($http3['listening_udp_443']) ? 'Yes' : (!empty($http3['enabled']) ? '<span class="text-danger">No: check the Nginx log</span>' : 'No (HTTP/3 is off)') ?></dd>
                    <dt class="col-sm-4">Firewall</dt><dd class="col-sm-8"><?php if ($fw === 'open'): ?><span class="text-success">UDP 443 is allowed</span><?php elseif ($fw === 'closed'): ?><span class="text-danger">UDP 443 is not allowed</span> — browsers cannot reach HTTP/3 until it is opened under Security → Firewall (UDP, port 443)<?php elseif ($fw === 'inactive'): ?>No firewall is active on this server<?php else: ?>Could not be read<?php endif; ?></dd>
                </dl>
                <?php if ($canManage): ?>
                    <form method="post" action="<?= e($this->url('server.webserver.http3')) ?>" data-nim-busy>
                        <?= $this->csrfField() ?><input type="hidden" name="enabled" value="<?= !empty($http3['enabled']) ? '0' : '1' ?>">
                        <button class="btn btn-sm <?= !empty($http3['enabled']) ? 'btn-outline-secondary' : 'btn-primary' ?>" type="submit"><?= !empty($http3['enabled']) ? 'Turn off HTTP/3' : 'Turn on HTTP/3' ?></button>
                        <span class="small text-body-secondary ms-2">Checked with <code>nginx -t</code> and reloaded; undone automatically if Nginx refuses it. Websites need HTTPS.</span>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
    <div class="alert alert-info small mb-0"><i class="bi bi-info-circle me-1"></i><?php if ($activeId === 'apache'): ?>Apache is the active web server (NimVor's own Apache instance). You can go back to Nginx from the Engines tab; Nginx's configuration is kept.<?php else: ?>Nginx is the active web server. Apache can take over from the Engines tab once every condition there is met, and the switch is undone automatically if Apache does not answer like Nginx. OpenLiteSpeed is only detected.<?php endif; ?></div>
</div>

<div class="tab-pane fade" id="ws-tab-engines" role="tabpanel">
    <?php $toApache = $activeId !== 'apache'; ?>
    <div class="card mb-3"><div class="card-header fw-semibold"><?= $toApache ? 'Switch the web server to Apache' : 'Switch the web server back to Nginx' ?></div>
    <div class="card-body">
        <p class="small text-body-secondary mb-2"><?= $toApache
            ? 'One button does everything, one step at a time, and stops at the first step that fails. Nginx keeps serving until the very last steps.'
            : 'Nginx is still installed with its configuration. One button brings it up to date with the websites, stops Apache, starts Nginx and checks that it answers like Apache did; if it does not, Apache is started again.' ?></p>
        <ol class="small mb-3">
        <?php if ($toApache): ?>
            <li>Install Apache if it is missing (its program and modules only; no Apache service takes port 80 or 443)</li>
            <li>Prepare SELinux on AlmaLinux, Rocky Linux and RHEL (the ports Apache uses, and its access to the panel and applications)</li>
            <li>Write every website and the panel for Apache and test the result, on a private copy on 127.0.0.1</li>
            <li>Start that private copy and check that it keeps running</li>
            <li>Ask Apache and Nginx the same questions about every website and the panel, and compare</li>
            <li>Check that nothing else blocks the switch (certificate renewal, host-name site, the backup)</li>
            <li>Write the live Apache configuration, test it and note what Nginx answers</li>
            <li>Archive Nginx's configuration</li>
            <li>Stop Nginx and start Apache</li>
            <li>Ask Apache the same questions: if any answer differs, Nginx is started again</li>
        <?php else: ?>
            <li>Check Nginx's configuration and bring it up to date with the websites</li>
            <li>Note what Apache answers for every website and the panel</li>
            <li>Stop Apache and start Nginx</li>
            <li>Ask Nginx the same questions: if any answer differs, Apache is started again</li>
        <?php endif; ?>
        </ol>
        <?php if ($canManage): ?>
            <form method="post" action="<?= e($this->url('server.webserver.switch')) ?>" data-nim-busy data-nim-reconnect="/server/web-server#ws-tab-engines" data-nim-confirm="<?= $toApache ? 'Switch the web server to Apache? Each step is checked in turn and Nginx is only stopped at the end; if anything fails, Nginx keeps serving.' : 'Switch the web server back to Nginx? The panel may be unreachable for a few seconds.' ?>">
                <?= $this->csrfField() ?><input type="hidden" name="to" value="<?= $toApache ? 'apache' : 'nginx' ?>">
                <?php $unmanaged = $toApache ? array_values(array_filter((array) ($status['unmanaged_sites'] ?? []), 'is_array')) : []; ?>
                <?php if ($unmanaged !== []): ?>
                    <div class="alert alert-warning small" role="alert" id="ws-unmanaged">
                        <strong><?= count($unmanaged) ?> website<?= count($unmanaged) === 1 ? '' : 's' ?> will stop being served.</strong>
                        NimVor writes Apache's configuration only for the websites it manages. These are in Nginx's configuration but were not created by NimVor, so Apache will not serve them:
                        <ul class="mb-2 mt-1">
                            <?php foreach (array_slice($unmanaged, 0, 12) as $u): ?><li><code><?= e((string) ($u['domain'] ?? '')) ?></code> <span class="text-body-secondary"><?= e((string) ($u['config'] ?? '')) ?></span></li><?php endforeach; ?>
                            <?php if (count($unmanaged) > 12): ?><li>and <?= count($unmanaged) - 12 ?> more</li><?php endif; ?>
                        </ul>
                        Import them first (Websites → <em>Import existing</em>), or switch back to Nginx later to serve them again.
                    </div>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="accept_unmanaged" value="1" id="accept-unmanaged" required>
                        <label class="form-check-label small" for="accept-unmanaged">I understand that <?= count($unmanaged) === 1 ? 'this website stops' : 'these websites stop' ?> being served while Apache is the web server.</label>
                    </div>
                <?php endif; ?>
                <button class="btn btn-primary" type="submit"><span class="spinner-border spinner-border-sm d-none me-1" aria-hidden="true"></span><i class="bi bi-arrow-left-right me-1"></i><?= $toApache ? 'Switch to Apache' : 'Switch to Nginx' ?></button>
            </form>
        <?php else: ?>
            <span class="small text-body-secondary">Only an administrator can switch the web server.</span>
        <?php endif; ?>
    </div></div>
    <div class="row g-3">
    <?php foreach ($engines as $id => $e): ?>
        <div class="col-md-4"><div class="card h-100"><div class="card-body">
            <div class="fw-semibold fs-5 mb-2"><?= e((string) $e['name']) ?></div>
            <div class="mb-2">
                <?php if (empty($e['installed'])): ?><span class="badge text-bg-secondary">Not installed</span>
                <?php else: ?><span class="badge <?= !empty($e['running']) ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= !empty($e['running']) ? 'Running' : 'Installed, not running' ?></span><?php endif; ?>
                <?php if ($id === $activeId): ?><span class="badge text-bg-primary">Active</span><?php endif; ?>
            </div>
            <dl class="row small mb-2">
                <dt class="col-5">Version</dt><dd class="col-7"><?= ($e['version'] ?? '') !== '' ? e((string) $e['version']) : '<span class="text-body-secondary">—</span>' ?></dd>
                <dt class="col-5">Service</dt><dd class="col-7"><code><?= e((string) $e['unit']) ?></code></dd>
                <dt class="col-5">Memory</dt><dd class="col-7"><?= isset($e['memory_bytes']) ? e(format_bytes((int) $e['memory_bytes'])) : '<span class="text-body-secondary">—</span>' ?></dd>
                <dt class="col-5">Managed by NimVor</dt><dd class="col-7"><?php if (!empty($e['managed'])): ?>Yes: websites, SSL and PHP-FPM<?php elseif ($id === 'apache'): ?><?= $id === $activeId ? 'Yes: NimVor\'s own Apache instance' : 'When you switch to it: NimVor\'s own instance' ?><?php else: ?>Not yet: detected only<?php endif; ?></dd>
            </dl>
            <?php if ($id === 'apache'): ?><p class="small text-body-secondary mb-0">NimVor runs its own Apache instance (<code>nimvor-apache.service</code>, configuration in <code>/etc/nimvor-apache-live</code>) once you switch to it. The distribution's <code>apache2</code> or <code>httpd</code> service is never started by NimVor.</p>
            <?php elseif (empty($e['managed'])): ?><p class="small text-body-secondary mb-0">NimVor does not install, configure or start <?= e((string) $e['name']) ?> in this version, and it never changes a website's configuration for it.</p><?php endif; ?>
        </div></div></div>
    <?php endforeach; ?>
    </div>
    <?php $caps = (array) ($status['capabilities'] ?? []);
    $sup = ['native' => ['success', 'Native'], 'translated' => ['success', 'Translated'], 'not_translated' => ['warning', 'Not translated yet'], 'not_integrated' => ['secondary', 'Not integrated'], 'not_available' => ['secondary', 'Not available']]; ?>
    <?php if ($caps !== []): ?>
    <div class="card mt-3"><div class="card-header fw-semibold">What each engine does with each feature</div>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0">
        <thead><tr><th>Feature</th><th>Nginx</th><th>Apache</th><th>OpenLiteSpeed</th></tr></thead>
        <tbody>
        <?php foreach ($caps as $c): $c = (array) $c; ?>
            <tr><td><?= e((string) $c['name']) ?><?php if (($c['note'] ?? '') !== ''): ?><div class="small text-body-secondary"><?= e((string) $c['note']) ?></div><?php endif; ?></td>
            <?php foreach (['nginx', 'apache', 'openlitespeed'] as $eng): [$cls, $lbl] = $sup[$c[$eng]] ?? ['secondary', (string) $c[$eng]]; ?><td><span class="badge text-bg-<?= e($cls) ?>"><?= e($lbl) ?></span></td><?php endforeach; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <div class="card-footer small text-body-secondary">Each engine keeps its own syntax and modules: a feature is only listed as translated where NimVor writes the equivalent configuration and tests it. Anything else is reported per website in the migration preview, never dropped silently.</div></div>
    <?php endif; ?>
</div>

<div class="tab-pane fade" id="ws-tab-websites" role="tabpanel">
    <div class="card"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
        <thead><tr><th>Website</th><th>Web server</th><th>Runtime</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($runtimes as $r): ?>
            <tr><td><?= e($r['domain']) ?></td><td>Nginx</td><td><?= e($r['runtime']) ?></td><td class="small text-body-secondary"><?= e($r['detail']) ?></td></tr>
        <?php endforeach; ?>
        <?php if ($runtimes === []): ?><tr><td colspan="4" class="text-center text-body-secondary py-4">No websites yet.</td></tr><?php endif; ?>
        </tbody>
    </table></div></div>
    <p class="small text-body-secondary mt-2 mb-0">Every website is served by the active web server. PHP websites run on PHP-FPM through a Unix socket, one pool per website; reverse-proxy websites forward to the address shown.</p>
</div>

<div class="tab-pane fade <?= $migrationOpen ? 'show active' : '' ?>" id="ws-tab-migration" role="tabpanel">
    <div class="alert alert-info small"><i class="bi bi-info-circle me-1"></i>This shows what each website's configuration would look like on <strong>Apache HTTP Server</strong> (Event MPM, PHP through PHP-FPM with <code>proxy_fcgi</code>) and which Nginx settings cannot be carried over. The preview itself only renders text: nothing is written, installed or switched, and your websites keep running on Nginx. The staging instance below checks the translation on this server, and the switch is on the Engines tab.</div>
    <?php if ($canManage): ?>
        <form method="post" action="<?= e($this->url('server.webserver.preview')) ?>" data-nim-busy class="mb-3"><?= $this->csrfField() ?><button class="btn btn-primary btn-sm" type="submit"><i class="bi bi-eye me-1"></i><?= $preview === null ? 'Preview the Apache translation' : 'Preview again' ?></button></form>
    <?php endif; ?>
    <?php if ($preview !== null): $list = (array) $preview['sites']; $bad = 0; foreach ($list as $p) { foreach ((array) $p['findings'] as $f) { if (in_array($f['level'], ['unsupported', 'invalid'], true)) { $bad++; } } } ?>
        <p class="small mb-2"><strong><?= count($list) ?></strong> website<?= count($list) === 1 ? '' : 's' ?> previewed<?= $bad > 0 ? ', <strong class="text-danger">' . $bad . '</strong> setting' . ($bad === 1 ? '' : 's') . ' that would be lost' : ', nothing that would be lost' ?>.</p>
        <?php foreach ($list as $p): $fs = (array) $p['findings']; ?>
            <div class="card mb-3"><div class="card-header d-flex flex-wrap gap-2 align-items-center"><span class="fw-semibold"><?= e((string) $p['domain']) ?></span>
                <?php if ($p['conf'] === ''): ?><span class="badge text-bg-danger">Cannot be translated</span><?php endif; ?></div>
            <div class="card-body">
                <?php if ($fs === []): ?><p class="small text-body-secondary mb-2">Everything this website uses can be translated.</p><?php endif; ?>
                <?php foreach ($fs as $f): [$cls, $label] = $levels[$f['level']] ?? ['secondary', (string) $f['level']]; ?>
                    <div class="small mb-1"><span class="badge text-bg-<?= e($cls) ?> me-1"><?= e($label) ?></span><strong><?= e((string) $f['feature']) ?>:</strong> <?= e((string) $f['message']) ?></div>
                <?php endforeach; ?>
                <?php if ($p['conf'] !== ''): ?>
                    <details class="mt-2"><summary class="small">Apache virtual host and modules</summary>
                        <p class="small text-body-secondary mt-2 mb-1">Modules needed: <code><?= e(implode(', ', array_map('strval', (array) $p['modules']))) ?></code></p>
                        <pre class="nim-pre small mb-0"><?= e((string) $p['conf']) ?></pre>
                    </details>
                <?php endif; ?>
            </div></div>
        <?php endforeach; ?>
        <?php if ($list === []): ?><p class="text-body-secondary">There are no websites to preview.</p><?php endif; ?>
    <?php endif; ?>
</div>

<div class="tab-pane fade" id="ws-tab-java" role="tabpanel">
    <?php if ($tomcat === null): ?>
        <div class="alert alert-warning small"><i class="bi bi-exclamation-triangle me-1"></i>Tomcat's state is not available: the agent did not answer, or it is older than this page expects.</div>
    <?php else: ?>
    <?php if (!empty($tomcat['exposed'])): ?>
        <div class="alert alert-danger small"><i class="bi bi-shield-exclamation me-1"></i>Tomcat is reachable from other hosts on port <?= e(implode(', ', array_map('intval', (array) $tomcat['exposed_ports']))) ?>. Behind a web server it should listen on 127.0.0.1 only.
            <?php if ($canManage): ?><form method="post" action="<?= e($this->url('server.webserver.tomcat.restrict')) ?>" class="d-inline ms-2" data-nim-busy data-nim-confirm="Change Tomcat's server.xml so every connector listens on 127.0.0.1 and restart Tomcat? If it does not start, the old file is put back."><?= $this->csrfField() ?><button class="btn btn-danger btn-sm" type="submit"><i class="bi bi-shield-lock me-1"></i>Listen on 127.0.0.1 only</button></form><?php endif; ?></div>
    <?php endif; ?>
    <div class="card mb-3"><div class="card-body">
        <div class="d-flex flex-wrap align-items-center gap-3">
            <div class="fs-5 fw-semibold"><i class="bi bi-cup-hot me-2"></i>Apache Tomcat</div>
            <?php if (empty($tomcat['installed'])): ?><span class="badge text-bg-secondary">Not installed</span>
            <?php else: ?><span class="badge <?= !empty($tomcat['running']) ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= !empty($tomcat['running']) ? 'Running' : 'Installed, not running' ?></span>
                <span class="small text-body-secondary">Service <code><?= e((string) $tomcat['unit']) ?></code></span>
                <?php if ($this->can(\NimVor\Security\Permissions::PACKAGES_MANAGE)): ?><a class="btn btn-sm btn-outline-danger ms-2" href="<?= e($this->url('components.remove.show', ['id' => 'tomcat'])) ?>"><i class="bi bi-trash3 me-1" aria-hidden="true"></i>Remove…</a><?php endif; ?>
                <?php if (isset($tomcat['memory_bytes'])): ?><span class="small text-body-secondary">Memory <?= e(format_bytes((int) $tomcat['memory_bytes'])) ?></span><?php endif; ?>
            <?php endif; ?>
        </div>
        <p class="small text-body-secondary mt-3 mb-1">Tomcat is a Java application runtime of its own, separate from the web server. A web server reaches it as a reverse proxy: create a website of the <em>reverse proxy</em> kind and point it at Tomcat's connector.</p>
        <?php if (!empty($tomcat['proxy_target'])): ?><p class="small mb-1">Connector found: <code><?= e((string) $tomcat['proxy_target']) ?></code></p>
        <?php elseif (!empty($tomcat['installed'])): ?><p class="small mb-1 text-body-secondary">No Java listener was found on port 8080 or 8081<?= empty($tomcat['listeners_known']) ? ' (the listening sockets could not be read)' : '' ?>.</p><?php endif; ?>
        <?php if (empty($tomcat['installed'])): ?>
            <p class="small text-body-secondary mb-2">NimVor installs Tomcat from your distribution's packages and sets its connectors to listen on 127.0.0.1 only, so it is reachable through the web server and nowhere else.</p>
            <?php if ($canManage): ?><form method="post" action="<?= e($this->url('server.webserver.tomcat.install')) ?>" data-nim-busy><?= $this->csrfField() ?><button class="btn btn-primary btn-sm" type="submit"><i class="bi bi-download me-1"></i>Install Tomcat</button></form><?php endif; ?>
        <?php else: ?>
            <p class="small text-body-secondary mb-0">Start and stop it on <a href="<?= e($this->url('services')) ?>">Services</a>. NimVor only changes the connector addresses in <code>server.xml</code>; the rest of Tomcat's configuration is yours.</p>
        <?php endif; ?>
    </div></div>
    <?php endif; ?>
</div>

<div class="tab-pane fade" id="ws-tab-logs" role="tabpanel">
    <div class="card"><div class="card-body">
        <p>The web server's logs are in the log viewer, with filtering and live follow.</p>
        <a class="btn btn-outline-primary btn-sm me-2" href="<?= e($this->url('logs')) ?>?source=nginx:access"><i class="bi bi-journal-text me-1"></i>Nginx access log</a>
        <a class="btn btn-outline-primary btn-sm" href="<?= e($this->url('logs')) ?>?source=nginx:error"><i class="bi bi-journal-x me-1"></i>Nginx error log</a>
    </div></div>
</div>

</div>
</div>
<?php endif; ?>
