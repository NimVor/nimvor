<?php
/**
 * A notice on a page that configures Nginx itself, shown while Apache is the web server: what is changed here applies when Nginx serves.
 *
 * @var \NimVor\View\View $this
 * @var string $what what the page is about ("The Nginx settings", "The TLS policy"): a plural subject, the sentence continues "… configure Nginx"
 */
$we = $this->webEngine();
if ($we['id'] === 'nginx') {
    return;
}
$what ??= 'These Nginx settings';
?>
<div class="alert alert-warning small" role="note"><i class="bi bi-info-circle me-1" aria-hidden="true"></i><strong><?= e($we['short']) ?> is the web server now.</strong>
    <?= e($what) ?> configure Nginx, which is not serving. Only what NimVor translates for <?= e($we['short']) ?> reaches your websites; the Engines tab lists what is translated.
    <?php if ($this->hasRoute('server.webserver') && $this->can(\NimVor\Security\Permissions::SERVER_VIEW)): ?><a href="<?= e($this->url('server.webserver')) ?>#ws-tab-engines">Server → Web Server</a><?php endif; ?></div>
