<?php
/** @var \NimVorSite\Core\View $v */
/** @var array<string, array<string, mixed>> $services */
$v->layout('layouts/site');
$v->set('title', 'Supported services');
$v->set('description', 'The software NimVor works with: web server, PHP, databases, caches, mail, DNS, streaming and more, and how far NimVor goes for each one.');
$status = ['integrated' => ['Fully integrated', 'badge-ok'], 'optional' => ['Optional integration', 'badge-new'], 'host' => ['Host technology', 'badge-off']];
$groups = [];
foreach ($services as $s) {
    $groups[$s['group']][] = $s;
}
?>
<?= $v->partial('partials/page-head', ['title' => 'Supported services', 'intro' => 'The software NimVor installs, configures and watches, and how far it goes for each.', 'crumbs' => [['Supported services', '']]]) ?>
<section class="section">
    <div class="container">
        <ul class="legend legend-row">
            <li><span class="badge badge-ok">Fully integrated</span> installed or detected and managed from the panel</li>
            <li><span class="badge badge-new">Optional integration</span> managed, installed only when asked</li>
            <li><span class="badge badge-off">Host technology</span> used on the server, not managed</li>
        </ul>
        <?= $v->partial('partials/filter-bar', ['label' => 'Find a service', 'groups' => array_keys($groups)]) ?>
        <?php foreach ($groups as $name => $list): ?>
            <div class="filter-group" data-filter-group="<?= e($name) ?>">
                <h2><?= e($name) ?></h2>
                <div class="tile-grid">
                    <?php foreach ($list as $s): [$sl, $sb] = $status[$s['status']]; ?>
                        <a class="tile" href="/services/<?= e($s['slug']) ?>" data-filter-item data-name="<?= e(strtolower($s['name'] . ' ' . $s['tagline'])) ?>">
                            <span class="tile-top"><?= $v->partial('partials/service-mark', ['svc' => $s, 'size' => 40]) ?><span class="badge <?= e($sb) ?>"><?= e($sl) ?></span></span>
                            <strong><?= e($s['name']) ?></strong>
                            <span class="muted"><?= e($s['tagline']) ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
        <p class="muted" data-filter-empty hidden>No service matches. Try another word.</p>
    </div>
</section>
<section class="section section-soft">
    <div class="container grid grid-3">
        <a class="card card-link" href="/apps"><div class="card-icon"><?= $v->icon('bolt') ?></div><h3>Applications</h3><p class="muted">WordPress, Joomla, Nextcloud, Gitea, Laravel and dozens more, installed in a few clicks.</p></a>
        <a class="card card-link" href="/addons"><div class="card-icon"><?= $v->icon('tool') ?></div><h3>Add-ons</h3><p class="muted">ModSecurity, ionCube, phpMyAdmin, Roundcube and others that NimVor adds on request.</p></a>
        <a class="card card-link" href="/resources/community"><div class="card-icon"><?= $v->icon('chat') ?></div><h3>Questions and answers</h3><p class="muted">Short answers to what people ask before they install.</p></a>
    </div>
    <div class="container"><p class="muted mt-2 mb-0">Software not listed here is not managed by NimVor. The names and marks belong to their projects and owners; see <a href="/credits">Credits</a>.</p></div>
</section>
