<?php
/**
 * Server → Web Server. Which web server serves the websites, who owns ports 80 and 443, each supported engine's state, and
 * what each website runs on. Nginx is the default and the only engine NimVor builds website configuration for; this page
 * changes nothing and does not offer a switch.
 *
 * @var \NimVor\View\View $this
 * @var array<string, mixed>|null $status
 * @var array<string, mixed>|null $tomcat
 * @var array{sites: list<array<string, mixed>>}|null $preview the Apache preview just asked for
 * @var array<string, mixed>|null $stage the Apache staging instance
 * @var array{results: list<array<string, mixed>>}|null $probe the comparison just asked for
 * @var list<array{domain: string, kind: string, runtime: string, detail: string}> $runtimes
 */
$status = is_array($status ?? null) ? $status : null;
$tomcat = is_array($tomcat ?? null) ? $tomcat : null;
$preview = is_array($preview ?? null) ? $preview : null;
$stage = is_array($stage ?? null) ? $stage : null;
$probe = is_array($probe ?? null) ? $probe : null;
$migrationOpen = $preview !== null || $probe !== null;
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
    <div class="alert alert-info small mb-0"><i class="bi bi-info-circle me-1"></i><?php if ($activeId === 'apache'): ?>Apache is the active web server (NimVor's own Apache instance). You can go back to Nginx from the Engines tab; Nginx's configuration is kept.<?php else: ?>Nginx is the active web server. Apache can take over from the Engines tab once every condition there is met, and the switch is undone automatically if Apache does not answer like Nginx. OpenLiteSpeed is only detected.<?php endif; ?></div>
</div>

<div class="tab-pane fade" id="ws-tab-engines" role="tabpanel">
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
    <?php $readiness = (array) ($status['readiness'] ?? []); $caps = (array) ($status['capabilities'] ?? []);
    $sup = ['native' => ['success', 'Native'], 'translated' => ['success', 'Translated'], 'not_translated' => ['warning', 'Not translated yet'], 'not_integrated' => ['secondary', 'Not integrated'], 'not_available' => ['secondary', 'Not available']]; ?>
    <?php if ($readiness !== []): $metN = count(array_filter($readiness, static fn ($c): bool => !empty(((array) $c)['met']))); ?>
    <div class="card mt-3"><div class="card-header fw-semibold">Before the web server can be switched: <?= $metN ?> of <?= count($readiness) ?> conditions met</div>
    <ul class="list-group list-group-flush">
        <?php foreach ($readiness as $c): $c = (array) $c; ?>
            <li class="list-group-item small"><i class="bi bi-<?= !empty($c['met']) ? 'check-circle-fill text-success' : 'circle text-body-secondary' ?> me-2"></i><?= e((string) $c['name']) ?><?php if (($c['detail'] ?? '') !== ''): ?> <span class="text-body-secondary">— <?= e((string) $c['detail']) ?></span><?php endif; ?></li>
        <?php endforeach; ?>
    </ul>
    <div class="card-footer">
        <?php $gate = !empty($status['switch_available']); ?>
        <?php if ($activeId === 'apache'): ?>
            <p class="small text-body-secondary mb-2">Apache is the web server. Nginx is still installed with its configuration, and you can go back to it: it is started, checked against Apache's answers, and Apache is started again if anything differs.</p>
            <?php if ($canManage): ?><form method="post" action="<?= e($this->url('server.webserver.switch')) ?>" data-nim-busy data-nim-confirm="Go back to Nginx? The panel may be unreachable for a few seconds."><?= $this->csrfField() ?><input type="hidden" name="to" value="nginx"><button class="btn btn-outline-primary btn-sm" type="submit"><i class="bi bi-arrow-counterclockwise me-1"></i>Go back to Nginx</button></form><?php endif; ?>
        <?php elseif ($gate): ?>
            <p class="small text-body-secondary mb-2">Every condition is met. The switch writes and tests Apache's configuration while Nginx serves, archives Nginx's configuration, stops Nginx, starts Apache, asks it the same questions about every website and the panel, and starts Nginx again if any answer differs or anything fails. The panel may be unreachable for a few seconds.</p>
            <?php if ($canManage): ?><form method="post" action="<?= e($this->url('server.webserver.switch')) ?>" data-nim-busy data-nim-confirm="Switch the web server to Apache? Nginx is stopped for a moment and started again if Apache does not answer like Nginx."><?= $this->csrfField() ?><input type="hidden" name="to" value="apache"><button class="btn btn-warning btn-sm" type="submit"><i class="bi bi-arrow-left-right me-1"></i>Switch to Apache</button></form><?php endif; ?>
        <?php else: ?>
            <span class="small text-body-secondary">Switching stays unavailable until every condition is met. Nginx keeps serving everything.</span>
        <?php endif; ?>
    </div></div>
    <?php endif; ?>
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
    <div class="card mb-3"><div class="card-header fw-semibold">Apache staging instance</div><div class="card-body">
        <?php if ($stage === null): ?>
            <p class="small text-body-secondary mb-0">The staging state is not available: the agent did not answer, or it is older than this page expects.</p>
        <?php else: ?>
            <p class="small text-body-secondary">A private Apache of NimVor's own that serves the translated websites on <code><?= e((string) $stage['address']) ?>:<?= e((string) $stage['http_port']) ?></code> and <code><?= e((string) $stage['address']) ?>:<?= e((string) $stage['https_port']) ?></code> only, so you can check them for real. It never uses port 80 or 443, is not reachable from outside, and does not replace Apache's own service. Nginx keeps serving every website.</p>
            <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                <span class="badge <?= !empty($stage['apache_installed']) ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= !empty($stage['apache_installed']) ? 'Apache installed' : 'Apache not installed' ?></span>
                <span class="badge <?= !empty($stage['staged']) ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= !empty($stage['staged']) ? count((array) $stage['sites']) . ' website(s) staged' : 'Nothing staged' ?></span>
                <span class="badge <?= !empty($stage['panel_staged']) ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= !empty($stage['panel_staged']) ? 'Panel site staged' : 'Panel site not staged' ?></span>
                <span class="badge <?= !empty($stage['running']) ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= !empty($stage['running']) ? 'Staging Apache running' : 'Staging Apache stopped' ?></span>
            </div>
            <?php if ($canManage): ?>
            <div class="d-flex flex-wrap gap-2">
                <?php if (empty($stage['apache_installed'])): ?>
                    <form method="post" action="<?= e($this->url('server.webserver.install')) ?>" data-nim-busy><?= $this->csrfField() ?><button class="btn btn-primary btn-sm" type="submit"><i class="bi bi-download me-1"></i>Install Apache (<?= e(implode(', ', array_map('strval', (array) $stage['packages']))) ?>)</button></form>
                <?php else: ?>
                    <form method="post" action="<?= e($this->url('server.webserver.stage')) ?>" data-nim-busy><?= $this->csrfField() ?><button class="btn btn-primary btn-sm" type="submit"><i class="bi bi-box-arrow-in-down me-1"></i><?= !empty($stage['staged']) ? 'Stage the websites again' : 'Stage the websites' ?></button></form>
                    <?php if (!empty($stage['staged'])): ?>
                        <?php if (empty($stage['running'])): ?>
                            <form method="post" action="<?= e($this->url('server.webserver.control')) ?>" data-nim-busy><?= $this->csrfField() ?><input type="hidden" name="op" value="start"><button class="btn btn-outline-primary btn-sm" type="submit"><i class="bi bi-play-fill me-1"></i>Start</button></form>
                        <?php else: ?>
                            <form method="post" action="<?= e($this->url('server.webserver.control')) ?>" data-nim-busy><?= $this->csrfField() ?><input type="hidden" name="op" value="stop"><button class="btn btn-outline-secondary btn-sm" type="submit"><i class="bi bi-stop-fill me-1"></i>Stop</button></form>
                            <form method="post" action="<?= e($this->url('server.webserver.probe')) ?>" data-nim-busy><?= $this->csrfField() ?><button class="btn btn-outline-primary btn-sm" type="submit"><i class="bi bi-check2-circle me-1"></i>Compare with Nginx</button></form>
                        <?php endif; ?>
                        <form method="post" action="<?= e($this->url('server.webserver.remove')) ?>" data-nim-busy data-nim-confirm="Stop the staging Apache and remove its configuration? Nginx and your websites are not touched."><?= $this->csrfField() ?><button class="btn btn-outline-danger btn-sm" type="submit"><i class="bi bi-trash me-1"></i>Remove staging</button></form>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        <?php endif; ?>
    </div></div>
    <?php if ($probe !== null): $rows = (array) $probe['results']; $all = array_merge($rows, !empty($probe['panel']) ? [(array) $probe['panel']] : []); $same = count(array_filter($all, static fn ($r): bool => !empty($r['same']))); ?>
        <div class="card mb-3"><div class="card-header fw-semibold">Apache (staging) against Nginx: <?= $same ?> of <?= count($all) ?> answer the same</div>
        <div class="table-responsive"><table class="table table-sm align-middle mb-0">
            <thead><tr><th>Website</th><th>Nginx</th><th>Apache</th><th></th></tr></thead>
            <tbody>
            <?php if (!empty($probe['panel'])): $pp = (array) $probe['panel']; $png = (array) $pp['nginx']; $pap = (array) $pp['apache']; ?>
                <tr>
                    <td><strong>NimVor panel</strong> <span class="text-body-secondary small">(HTTPS)</span></td>
                    <td><?= ($png['error'] ?? '') !== '' ? '<span class="text-body-secondary">' . e((string) $png['error']) . '</span>' : (int) $png['status'] . (($png['location'] ?? '') !== '' ? ' <span class="small text-body-secondary">→ ' . e((string) $png['location']) . '</span>' : '') ?></td>
                    <td><?= ($pap['error'] ?? '') !== '' ? '<span class="text-body-secondary">' . e((string) $pap['error']) . '</span>' : (int) $pap['status'] . (($pap['location'] ?? '') !== '' ? ' <span class="small text-body-secondary">→ ' . e((string) $pap['location']) . '</span>' : '') ?></td>
                    <td><?= !empty($pp['same']) ? '<span class="badge text-bg-success">Same</span>' : '<span class="badge text-bg-warning">Differs</span>' ?></td>
                </tr>
            <?php endif; ?>
            <?php foreach ($rows as $r): $ng = (array) $r['nginx']; $ap = (array) $r['apache']; ?>
                <tr>
                    <td><?= e((string) $r['domain']) ?></td>
                    <td><?= ($ng['error'] ?? '') !== '' ? '<span class="text-body-secondary">' . e((string) $ng['error']) . '</span>' : (int) $ng['status'] ?></td>
                    <td><?= ($ap['error'] ?? '') !== '' ? '<span class="text-body-secondary">' . e((string) $ap['error']) . '</span>' : (int) $ap['status'] ?></td>
                    <td><?= !empty($r['same']) ? '<span class="badge text-bg-success">Same</span>' : '<span class="badge text-bg-warning">Differs</span>' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <div class="card-footer small text-body-secondary">Each website's home page is requested over HTTP on the loopback address, without following redirects, so a website that forces HTTPS answers with its redirect on both. A difference is a reason to look, not proof of a fault.</div></div>
    <?php endif; ?>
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
