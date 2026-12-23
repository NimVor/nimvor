<?php
/** @var \NimVor\View\View $this */
/** @var array<string, mixed> $site */
/** @var array<string, mixed>|null $cfg */
/** @var list<array<string, mixed>> $history */
/** @var array<string, mixed>|null $repo */
/** @var string|null $repoError */
$id = (int) $site['id'];
$form = $old !== [] ? $old : ($cfg ?? ['branch' => 'main', 'path' => 'app']);
$hooks = $form['hooks'] ?? '';
if (is_array($hooks)) {
    $hooks = implode("\n", $hooks);
}
?>
<?= $this->partial('sites/header', ['site' => $site, 'tab' => 'git']) ?>
<div class="row g-3">
    <div class="col-xl-7">
        <?php if ($cfg !== null): ?>
            <div class="card mb-3">
                <div class="card-header d-flex align-items-center"><i class="bi bi-git me-1"></i>Deployment
                    <form class="ms-auto" method="post" action="<?= e($this->url('sites.git.deploy', ['id' => $id])) ?>" data-nim-busy><?= $this->csrfField() ?><button class="btn btn-sm btn-primary"><span class="spinner-border spinner-border-sm d-none me-1" aria-hidden="true"></span><i class="bi bi-rocket-takeoff me-1"></i>Deploy now</button></form>
                </div>
                <div class="card-body">
                    <dl class="nim-dl mb-0">
                        <dt>Repository</dt><dd><code class="text-break"><?= e($cfg['repo']) ?></code></dd>
                        <dt>Branch</dt><dd><code><?= e($cfg['branch']) ?></code></dd>
                        <dt>Deployed to</dt><dd><code><?= e(rtrim((string) $site['root'], '/') . '/' . $cfg['path']) ?></code></dd>
                        <dt>On push</dt><dd><?= $cfg['auto_deploy'] ? $this->statusBadge('active', 'deploys automatically') : '<span class="text-body-secondary">manual only</span>' ?></dd>
                    </dl>
                    <?php if ($cfg['path'] !== '' && !str_starts_with((string) $site['document_root'], rtrim((string) $site['root'], '/') . '/' . $cfg['path'])): ?>
                        <div class="alert alert-info small mt-3 mb-0"><i class="bi bi-info-circle me-1"></i>The website is served from <code><?= e($site['document_root']) ?></code>. To serve the deployed code, set the document root to e.g. <code><?= e($cfg['path']) ?>/public</code> in <a href="<?= e($this->url('sites.edit', ['id' => $id])) ?>">Settings</a>.</div>
                    <?php endif; ?>
                </div>
            </div>
            <div class="card mb-3" id="checkout">
                <div class="card-header d-flex align-items-center"><i class="bi bi-diagram-2 me-1"></i>Checkout
                    <?php if ($repo !== null): ?>
                    <span class="ms-auto d-flex gap-2">
                        <form method="post" action="<?= e($this->url('sites.git.fetch', ['id' => $id])) ?>" data-nim-busy><?= $this->csrfField() ?><button class="btn btn-sm btn-outline-secondary"><span class="spinner-border spinner-border-sm d-none me-1" aria-hidden="true"></span>Fetch</button></form>
                        <form method="post" action="<?= e($this->url('sites.git.pull', ['id' => $id])) ?>" data-nim-busy data-nim-confirm="Fast-forward <?= e((string) ($repo['branch'] ?? '')) ?> to its upstream? Nothing is merged or rebased; it is refused if the files have uncommitted changes."><?= $this->csrfField() ?><button class="btn btn-sm btn-outline-primary" <?= empty($repo['upstream']) || (int) ($repo['behind'] ?? 0) === 0 ? 'disabled' : '' ?>><span class="spinner-border spinner-border-sm d-none me-1" aria-hidden="true"></span>Pull</button></form>
                    </span>
                    <?php endif; ?>
                </div>
                <div class="card-body">
                <?php if ($repo === null): ?>
                    <p class="small text-body-secondary mb-0"><?= e((string) ($repoError ?? 'The checkout could not be read.')) ?></p>
                <?php else: ?>
                    <dl class="nim-dl mb-2">
                        <dt>Branch</dt><dd><code><?= e((string) $repo['branch']) ?></code><?php if (!empty($repo['detached'])): ?> <span class="nim-state is-warn">detached</span><?php endif; ?>
                            <?php if (!empty($repo['upstream'])): ?> <span class="small text-body-secondary">tracking <code><?= e((string) $repo['upstream']) ?></code>: <?= (int) $repo['ahead'] ?> ahead, <?= (int) $repo['behind'] ?> behind</span><?php endif; ?></dd>
                        <dt>Files</dt><dd><?= !empty($repo['clean']) ? '<span class="nim-state is-ok">no changes</span>' : '<span class="nim-state is-warn">' . count((array) $repo['changes']) . ((int) ($repo['more_changes'] ?? 0) > 0 ? '+' : '') . ' changed</span>' ?></dd>
                        <?php foreach ((array) $repo['remotes'] as $rm): ?><dt>Remote</dt><dd class="small"><code class="text-break"><?= e((string) $rm) ?></code></dd><?php endforeach; ?>
                    </dl>
                    <?php if (!empty($repo['changes'])): ?>
                    <details class="mb-2"><summary class="small">Changed files</summary><ul class="small font-monospace mb-0 mt-1"><?php foreach ((array) $repo['changes'] as $c): $c = (array) $c; ?><li><span class="text-body-secondary"><?= e((string) $c['status']) ?></span> <?= e((string) $c['path']) ?></li><?php endforeach; ?></ul>
                    <?php if ((int) ($repo['more_changes'] ?? 0) > 0): ?><div class="small text-body-secondary">…and <?= (int) $repo['more_changes'] ?> more.</div><?php endif; ?></details>
                    <?php endif; ?>
                    <div class="table-responsive"><table class="table table-sm small align-middle mb-2"><thead><tr><th>Branch</th><th>Last commit</th><th></th></tr></thead><tbody>
                    <?php foreach (array_slice((array) $repo['branches'], 0, 30) as $b): $b = (array) $b; ?>
                        <tr>
                            <td><code><?= e((string) $b['name']) ?></code> <?= !empty($b['remote']) ? '<span class="text-body-secondary">remote</span>' : '' ?><?= !empty($b['current']) ? ' <span class="nim-state is-ok">current</span>' : '' ?></td>
                            <td class="text-break"><code><?= e((string) $b['hash']) ?></code> <?= e((string) $b['subject']) ?></td>
                            <td class="text-end"><?php if (empty($b['current'])): ?>
                                <form method="post" action="<?= e($this->url('sites.git.checkout', ['id' => $id])) ?>" data-nim-busy data-nim-confirm="Switch the files to <?= e((string) $b['name']) ?>? <?= empty($repo['clean']) ? 'There are uncommitted changes, so this is refused unless you tick Discard changes. ' : '' ?>The next deployment returns to <?= e((string) $cfg['branch']) ?>."><?= $this->csrfField() ?><input type="hidden" name="branch" value="<?= e(!empty($b['remote']) ? (string) preg_replace('#^[^/]+/#', '', (string) $b['name']) : (string) $b['name']) ?>">
                                    <?php if (empty($repo['clean'])): ?><label class="small me-2"><input type="checkbox" name="force" value="1"> Discard changes</label><?php endif; ?>
                                    <button class="btn btn-sm btn-outline-secondary">Switch</button></form><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?></tbody></table></div>
                    <?php if (!empty($repo['log'])): ?><details><summary class="small">Recent commits</summary><ul class="small mb-0 mt-1"><?php foreach ((array) $repo['log'] as $l): $l = (array) $l; ?><li><code><?= e(substr((string) $l['hash'], 0, 8)) ?></code> <?= e((string) $l['subject']) ?> <span class="text-body-secondary">— <?= e((string) $l['author']) ?>, <?= e(substr((string) $l['date'], 0, 10)) ?></span></li><?php endforeach; ?></ul></details><?php endif; ?>
                    <p class="small text-body-secondary mt-2 mb-0">Switching branches is for trying something on the server; a deployment always puts the website back on <code><?= e((string) $cfg['branch']) ?></code>.</p>
                <?php endif; ?>
                </div>
            </div>
            <div class="card mb-3">
                <div class="card-header"><i class="bi bi-clock-history me-1"></i>History</div>
                <?php if ($history === []): ?>
                    <div class="card-body text-body-secondary">No deployments yet.</div>
                <?php else: ?>
                    <div class="table-responsive"><table class="table table-sm align-middle mb-0">
                        <thead><tr><th>When</th><th>Commit</th><th>By</th><th>Status</th><th></th></tr></thead>
                        <tbody>
                        <?php $currentCommit = ''; foreach ($history as $h0) { if ($h0['status'] === 'succeeded' && $h0['commit_hash'] !== '') { $currentCommit = (string) $h0['commit_hash']; break; } } ?>
                        <?php foreach ($history as $d): ?>
                            <tr>
                                <td class="text-nowrap small"><?= e(gmdate('Y-m-d H:i', (int) strtotime((string) $d['created_at']))) ?> UTC</td>
                                <td class="small"><?php if ($d['commit_hash'] !== ''): ?><code><?= e(substr((string) $d['commit_hash'], 0, 10)) ?></code> <?= e($d['message']) ?><?php else: ?><span class="text-body-secondary"><?= e($d['error']) ?></span><?php endif; ?></td>
                                <td class="small"><?= $d['trigger'] === 'webhook' ? 'webhook' : e((string) ($d['username'] ?? '')) ?></td>
                                <td><?= $this->statusBadge((string) $d['status']) ?></td>
                                <td class="text-end"><?php if ($d['job_id'] !== ''): ?><button type="button" class="btn btn-sm btn-outline-secondary" data-nim-job-open="<?= e($d['job_id']) ?>" title="Log"><i class="bi bi-terminal"></i></button><?php endif; ?>
                                    <?php if ($cfg !== null && $d['status'] === 'succeeded' && $d['commit_hash'] !== '' && $d['commit_hash'] !== $currentCommit): ?>
                                        <form class="d-inline" method="post" action="<?= e($this->url('sites.git.rollback', ['id' => $id, 'deployment' => (int) $d['id']])) ?>" data-nim-busy data-nim-confirm="Put the website back on this earlier version? The post-deploy commands run again. The next deployment returns to the latest commit."><?= $this->csrfField() ?><button class="btn btn-sm btn-outline-warning" title="Roll back to this version"><i class="bi bi-arrow-counterclockwise me-1"></i>Roll back</button></form>
                                    <?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table></div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <div class="card">
            <div class="card-header"><i class="bi bi-sliders me-1"></i><?= $cfg === null ? 'Connect a repository' : 'Repository settings' ?></div>
            <div class="card-body">
                <form method="post" action="<?= e($this->url('sites.git.configure', ['id' => $id])) ?>" data-nim-busy>
                    <?= $this->csrfField() ?>
                    <?= $this->partial('partials/field', ['name' => 'repo', 'label' => 'Repository URL', 'value' => (string) ($form['repo'] ?? ''), 'help' => 'https:// for public repositories, or an SSH address (git@github.com:owner/repo.git) with the deploy key below.', 'attrs' => ['required' => 'required', 'placeholder' => 'git@github.com:owner/repo.git']]) ?>
                    <div class="row g-2">
                        <div class="col-sm-6"><?= $this->partial('partials/field', ['name' => 'branch', 'label' => 'Branch', 'value' => (string) ($form['branch'] ?? 'main'), 'attrs' => ['required' => 'required']]) ?></div>
                        <div class="col-sm-6"><?= $this->partial('partials/field', ['name' => 'path', 'label' => 'Folder in the website', 'value' => (string) ($form['path'] ?? 'app'), 'help' => 'Cloned here; must be empty on first deploy.', 'attrs' => ['required' => 'required']]) ?></div>
                    </div>
                    <label class="form-label" for="g-hooks">Commands after each deployment (optional)</label><?= $this->hint('One command per line, run in order as ' . (string) ($site['system_user']) . ' inside the deployed folder. The deployment stops at the first failing command.', 'Commands after each deployment (optional)') ?>
                    <textarea class="form-control font-monospace mb-1<?= isset($errors['hooks']) ? ' is-invalid' : '' ?>" id="g-hooks" name="hooks" rows="4" placeholder="composer install --no-dev --optimize-autoloader&#10;php artisan migrate --force"><?= e((string) $hooks) ?></textarea>
                    <?php if (isset($errors['hooks'])): ?><div class="invalid-feedback"><?= e($errors['hooks']) ?></div><?php endif; ?>
                    <div class="form-check form-switch mb-3"><input type="hidden" name="auto_deploy" value="0"><input class="form-check-input" type="checkbox" role="switch" id="g-auto" name="auto_deploy" value="1"<?= !empty($form['auto_deploy']) ? ' checked' : '' ?>><label class="form-check-label" for="g-auto">Deploy automatically when the webhook receives a push to this branch</label></div>
                    <button class="btn btn-sm btn-primary" type="submit">Save</button>
                </form>
            </div>
            <?php if ($cfg !== null): ?>
                <div class="card-footer"><form method="post" action="<?= e($this->url('sites.git.remove', ['id' => $id])) ?>" data-nim-confirm="Disconnect the repository? Deployed files stay in place."><?= $this->csrfField() ?><button class="btn btn-sm btn-outline-danger">Disconnect repository</button></form></div>
            <?php endif; ?>
        </div>
    </div>
    <?php if ($cfg !== null): ?>
        <div class="col-xl-5">
            <div class="card mb-3">
                <div class="card-header"><i class="bi bi-key me-1"></i>Deploy key</div>
                <div class="card-body">
                    <?php if ($keyError !== null): ?>
                        <p class="text-warning small mb-0">The deploy key could not be created: <?= e($keyError) ?></p>
                    <?php else: ?>
                        <p class="small">Add this public key as a read-only <strong>deploy key</strong> in your repository settings (GitHub: Settings → Deploy keys; GitLab: Settings → Repository → Deploy keys).</p>
                        <textarea class="form-control form-control-sm font-monospace mb-2" rows="3" readonly data-nim-deploy-key><?= e($cfg['public_key']) ?></textarea>
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-nim-copy="[data-nim-deploy-key]"><i class="bi bi-clipboard"></i> Copy</button>
                    <?php endif; ?>
                </div>
            </div>
            <div class="card">
                <div class="card-header"><i class="bi bi-broadcast me-1"></i>Webhook</div>
                <div class="card-body small">
                    <p>Add a <em>push</em> webhook with content type <code>application/json</code>:</p>
                    <label class="form-label" for="g-hook-url">Payload URL</label>
                    <div class="input-group input-group-sm mb-2"><input class="form-control font-monospace" id="g-hook-url" value="<?= e($webhookUrl) ?>" readonly data-nim-hook-url><button type="button" class="btn btn-outline-secondary" data-nim-copy="[data-nim-hook-url]"><i class="bi bi-clipboard"></i></button></div>
                    <label class="form-label" for="g-hook-secret">Secret (GitHub/Gitea) or secret token (GitLab)</label>
                    <div class="input-group input-group-sm mb-3"><input class="form-control font-monospace" id="g-hook-secret" value="<?= e($webhookSecret) ?>" readonly data-nim-hook-secret><button type="button" class="btn btn-outline-secondary" data-nim-copy="[data-nim-hook-secret]"><i class="bi bi-clipboard"></i></button></div>
                    <form method="post" action="<?= e($this->url('sites.git.rotate', ['id' => $id])) ?>" data-nim-confirm="Generate a new webhook URL and secret? The current webhook stops working."><?= $this->csrfField() ?><button class="btn btn-sm btn-outline-secondary">Regenerate</button></form>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>
