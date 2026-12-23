<?php
/**
 * Site → Runtime: the runtime version and app for a Node.js/Python website.
 *
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $site
 * @var string $appType
 * @var array<string, mixed>|null $app
 * @var list<string> $versions
 * @var string $project
 * @var array<string, mixed>|null $venv
 * @var list<array<string, mixed>> $interpreters
 * @var string|null $venvError
 */
$id = (int) $site['id'];
$current = (string) ($site['app_runtime'] ?? '');
$prefix = $appType === 'python' ? 'python' : 'node';
$label = $appType === 'python' ? 'Python' : 'Node.js';
$route = $appType === 'python' ? 'sites.python.update' : 'sites.nodejs.update';
$workersUrl = \NimVor\View\SiteMenu::url($this, $site, 'workers');
$port = preg_match('/:(\d+)/', (string) ($site['proxy_pass'] ?? ''), $m) ? $m[1] : '';
?>
<?= $this->partial('sites/header', ['site' => $site, 'tab' => $appType === 'python' ? 'python' : 'nodejs']) ?>
<p class="small text-body-secondary">Your <strong><?= e($label) ?></strong> app runs as a background service on a NimVor-managed runtime, and <?= e($site['domain']) ?> is served in front of it<?= $port !== '' ? ' (it must listen on port <code>' . e($port) . '</code>)' : '' ?>.</p>

<div class="row g-3">
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><i class="bi bi-<?= $appType === 'python' ? 'filetype-py' : 'hexagon' ?> me-1" aria-hidden="true"></i><?= e($label) ?> version</div>
            <form class="card-body" method="post" action="<?= e($this->url($route, ['id' => $id])) ?>" data-nim-busy>
                <?= $this->csrfField() ?>
                <label class="form-label small" for="rt-ver">Runtime</label>
                <div class="input-group">
                    <select class="form-select" id="rt-ver" name="app_runtime">
                        <?php if ($versions === []): ?><option value="<?= e($current) ?>"><?= e($current !== '' ? $current : 'None installed') ?></option><?php endif; ?>
                        <?php foreach ($versions as $r): ?><option value="<?= e($r) ?>"<?= $r === $current ? ' selected' : '' ?>><?= e($label) ?> <?= e(substr($r, strlen($prefix) + 1)) ?></option><?php endforeach; ?>
                    </select>
                    <button class="btn btn-primary" type="submit">Change</button>
                </div>
                <div class="form-text">Changing the version restarts your app on it. More versions are installed by your provider under Runtimes.</div>
            </form>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><i class="bi bi-gear-wide-connected me-1" aria-hidden="true"></i>Your app</div>
            <div class="card-body">
                <?php if ($app !== null): ?>
                    <dl class="row small mb-2">
                        <dt class="col-4">Command</dt><dd class="col-8 font-monospace text-truncate"><?= e((string) ($app['command'] ?? '')) ?></dd>
                        <dt class="col-4">Runtime</dt><dd class="col-8"><?= e((string) ($app['runtime'] ?? 'system')) ?></dd>
                        <dt class="col-4">State</dt><dd class="col-8"><?= !empty($app['enabled']) ? '<span class="nim-state is-ok">enabled</span>' : '<span class="nim-state is-off">disabled</span>' ?></dd>
                    </dl>
                    <?php if ($workersUrl !== null): ?><a class="btn btn-sm btn-outline-primary" href="<?= e($workersUrl) ?>">Edit command, env &amp; restart</a><?php endif; ?>
                <?php else: ?>
                    <p class="small text-body-secondary">Your app isn't running yet. Start it as a background process with your start command — <code>PORT</code><?= $port !== '' ? ' is <code>' . e($port) . '</code>' : '' ?> and the <?= e($label) ?> runtime are already set.</p>
                    <?php if ($workersUrl !== null): ?><a class="btn btn-sm btn-primary" href="<?= e($workersUrl) ?>">Start your app (Workers)</a><?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php if ($appType === 'python'): $e = (array) ($venv ?? []); ?>
<div class="card mt-3" id="environment">
    <div class="card-header d-flex align-items-center"><i class="bi bi-box-seam me-1" aria-hidden="true"></i>Python environment
        <form class="ms-auto d-flex gap-2" method="get" action="<?= e($this->url('sites.python', ['id' => $id])) ?>">
            <label class="small text-body-secondary align-self-center" for="py-project">Project folder</label>
            <input class="form-control form-control-sm font-monospace" id="py-project" name="project" value="<?= e($project) ?>" placeholder="(the website folder)">
            <button class="btn btn-sm btn-outline-secondary">Open</button>
        </form>
    </div>
    <div class="card-body">
    <?php if ($venv === null): ?>
        <p class="small text-body-secondary mb-0"><?= e((string) ($venvError ?? 'The environment could not be read.')) ?></p>
    <?php elseif (empty($e['exists'])): ?>
        <p class="small mb-2">This project has no virtual environment yet (<code><?= e(($project !== '' ? $project . '/' : '') . '.venv') ?></code>). It keeps this project's packages apart from the server's.</p>
        <form class="row g-2" method="post" action="<?= e($this->url('sites.python.venv', ['id' => $id])) ?>" data-nim-busy>
            <?= $this->csrfField() ?><input type="hidden" name="project" value="<?= e($project) ?>">
            <div class="col-md-6"><label class="form-label small" for="py-interp">Python</label>
                <select class="form-select form-select-sm" id="py-interp" name="python"><?php foreach ($interpreters as $i): $i = (array) $i; ?><option value="<?= e((string) $i['selection']) ?>"><?= e((string) $i['label']) ?></option><?php endforeach; ?></select></div>
            <div class="col-md-6 d-flex align-items-end"><button class="btn btn-primary btn-sm" <?= $interpreters === [] ? 'disabled' : '' ?>>Create the environment</button></div>
            <?php if ($interpreters === []): ?><div class="col-12 small text-warning">No Python 3 is installed on this server.</div><?php endif; ?>
        </form>
    <?php else: ?>
        <p class="small mb-2">Python <strong><?= e((string) $e['python']) ?></strong>, pip <?= e((string) $e['pip']) ?>, in <code><?= e((string) $e['path']) ?></code>. Programs started from Workers can use <code><?= e(rtrim((string) $e['path'], '/')) ?>/bin/python</code>.</p>
        <form class="row g-2 mb-3" method="post" action="<?= e($this->url('sites.python.install', ['id' => $id])) ?>" data-nim-busy>
            <?= $this->csrfField() ?><input type="hidden" name="project" value="<?= e($project) ?>">
            <div class="col-md-5"><label class="form-label small" for="py-pk">Packages</label><input class="form-control form-control-sm font-monospace" id="py-pk" name="packages" placeholder="flask==3.0.0 requests"></div>
            <div class="col-md-4"><label class="form-label small" for="py-req">or a requirements file</label>
                <select class="form-select form-select-sm" id="py-req" name="requirements"><option value="">(none)</option><?php foreach ((array) $e['requirements_files'] as $rf): ?><option><?= e((string) $rf) ?></option><?php endforeach; ?></select></div>
            <div class="col-md-3 d-flex align-items-end gap-2"><div class="form-check"><input class="form-check-input" type="checkbox" name="upgrade" value="1" id="py-up"><label class="form-check-label small" for="py-up">Upgrade</label></div><button class="btn btn-primary btn-sm">Install</button></div>
            <div class="form-text">Names with an optional version only. A requirements file is read from inside this project.</div>
        </form>
        <div class="table-responsive"><table class="table table-sm small align-middle mb-2"><thead><tr><th>Package</th><th>Version</th><th></th></tr></thead><tbody>
        <?php foreach ((array) $e['packages'] as $p): $p = (array) $p; $core = in_array(strtolower((string) $p['name']), ['pip', 'setuptools', 'wheel'], true); ?>
            <tr><td><code><?= e((string) $p['name']) ?></code></td><td><?= e((string) $p['version']) ?></td>
                <td class="text-end"><?php if (!$core): ?><form method="post" action="<?= e($this->url('sites.python.uninstall', ['id' => $id])) ?>" data-nim-busy data-nim-confirm="Remove <?= e((string) $p['name']) ?> from this environment?"><?= $this->csrfField() ?><input type="hidden" name="project" value="<?= e($project) ?>"><input type="hidden" name="package" value="<?= e((string) $p['name']) ?>"><button class="btn btn-sm btn-outline-danger py-0">Remove</button></form><?php endif; ?></td></tr>
        <?php endforeach; ?></tbody></table></div>
        <form method="post" action="<?= e($this->url('sites.python.venv.remove', ['id' => $id])) ?>" data-nim-busy data-nim-confirm="Delete this project's Python environment? Your project files are not touched; packages must be installed again."><?= $this->csrfField() ?><input type="hidden" name="project" value="<?= e($project) ?>"><button class="btn btn-sm btn-outline-danger">Delete the environment</button></form>
    <?php endif; ?>
    </div>
</div>
<?php endif; ?>
