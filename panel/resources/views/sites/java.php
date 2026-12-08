<?php
/**
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $site
 * @var array<string, mixed>|null $tomcat
 * @var string $context
 */

$id = (int) $site['id'];
$running = !empty($tomcat['installed']) && !empty($tomcat['running']);
?>
<?= $this->partial('sites/header', ['site' => $site, 'tab' => 'java']) ?>

<p class="small text-body-secondary"><strong><?= e($site['domain']) ?></strong> is a Java website: Apache Tomcat runs the application and the web server passes visitors to it. The website serves the Tomcat application <strong><code><?= e($context) ?></code></strong><?= $context === 'ROOT' ? ' (at the website\'s root)' : ' (shown at the website\'s root; the name is not part of the address)' ?>. All Java websites on this server share one Tomcat.</p>

<div class="row g-3">
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 m-0"><i class="bi bi-cup-hot me-1"></i>Tomcat</h2></div>
            <div class="card-body">
                <?php if ($tomcat === null): ?>
                    <p class="small text-body-secondary mb-0">Tomcat's state is not available: the agent did not answer.</p>
                <?php elseif (empty($tomcat['installed'])): ?>
                    <p class="mb-1"><span class="nim-state is-error">Not installed</span></p>
                    <p class="small mb-0">Tomcat is not installed on this server. An administrator installs it under <em>Server → Web server → Java (Tomcat)</em>.</p>
                <?php else: ?>
                    <p class="mb-2"><span class="nim-state <?= $running ? 'is-ok' : 'is-error' ?>"><?= $running ? 'Running' : 'Installed, not running' ?></span>
                        <?php if (!empty($tomcat['proxy_target'])): ?><span class="small text-body-secondary ms-1">connector <code><?= e((string) $tomcat['proxy_target']) ?></code></span><?php endif; ?></p>
                    <?php if (!$running): ?><p class="small mb-0">The website answers with an error until an administrator starts Tomcat.</p><?php endif; ?>
                <?php endif; ?>
                <p class="small text-body-secondary mt-3 mb-0">Visitors reach <code><?= e((string) $site['proxy_pass']) ?></code> through <?= e($site['domain']) ?>; Tomcat itself listens on this server only.</p>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 m-0"><i class="bi bi-box-arrow-in-down me-1"></i>Deploy a web archive</h2></div>
            <div class="card-body">
                <p class="small">Upload your <code>.war</code> file to this website's folder (File manager or SFTP), then give its path below. NimVor copies it to Tomcat as <code><?= e($context) ?>.war</code> and Tomcat starts it; deploying again replaces the running version.</p>
                <form method="post" action="<?= e($this->url('sites.java.deploy', ['id' => $id])) ?>" data-nim-busy novalidate>
                    <?= $this->csrfField() ?>
                    <div class="mb-3">
                        <label class="form-label" for="jv-war">Archive (path inside the website folder)</label>
                        <input class="form-control font-monospace" id="jv-war" name="war" maxlength="200" placeholder="public_html/app.war" spellcheck="false" required>
                    </div>
                    <button class="btn btn-primary" type="submit"<?= $running ? '' : ' disabled' ?>><i class="bi bi-rocket-takeoff me-1"></i>Deploy</button>
                </form>
                <form method="post" action="<?= e($this->url('sites.java.undeploy', ['id' => $id])) ?>" class="mt-3" data-nim-busy data-nim-confirm="Remove the application “<?= e($context) ?>” from Tomcat? Your archive in the website folder stays.">
                    <?= $this->csrfField() ?>
                    <button class="btn btn-outline-danger btn-sm" type="submit"<?= $running ? '' : ' disabled' ?>><i class="bi bi-trash3 me-1"></i>Remove the application from Tomcat</button>
                </form>
            </div>
        </div>
    </div>
</div>
