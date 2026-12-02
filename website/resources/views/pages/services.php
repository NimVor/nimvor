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
        <div class="carousel" data-carousel aria-roledescription="carousel" aria-label="Supported services">
            <button class="carousel-btn" type="button" data-carousel-prev aria-label="Previous services"><span class="flip"><?= $v->icon('arrow', 18) ?></span></button>
            <ul class="carousel-track" data-carousel-track>
                <?php foreach ($services as $s): ?>
                    <li><a class="carousel-item" href="/services/<?= e($s['slug']) ?>"><?= $v->partial('partials/service-mark', ['svc' => $s, 'size' => 48]) ?><span><?= e($s['name']) ?></span></a></li>
                <?php endforeach; ?>
            </ul>
            <button class="carousel-btn" type="button" data-carousel-next aria-label="Next services"><?= $v->icon('arrow', 18) ?></button>
        </div>
        <ul class="legend">
            <li><span class="badge badge-ok">Fully integrated</span> NimVor installs or detects it and manages it from the panel.</li>
            <li><span class="badge badge-new">Optional integration</span> Managed by NimVor, but only installed when an administrator asks for it.</li>
            <li><span class="badge badge-off">Host technology</span> Runs on the server and NimVor uses it, without managing it.</li>
        </ul>
    </div>
</section>
<?php foreach ($groups as $name => $list): ?>
<section class="section section-soft">
    <div class="container">
        <h2><?= e($name) ?></h2>
        <div class="grid grid-3">
            <?php foreach ($list as $s): [$sl, $sb] = $status[$s['status']]; ?>
                <a class="card card-link" href="/services/<?= e($s['slug']) ?>">
                    <?= $v->partial('partials/service-mark', ['svc' => $s, 'size' => 44]) ?>
                    <h3><?= e($s['name']) ?></h3>
                    <p class="muted"><?= e($s['tagline']) ?></p>
                    <span class="badge <?= e($sb) ?>"><?= e($sl) ?></span>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endforeach; ?>
<section class="section">
    <div class="container">
        <p class="muted mb-0">Software not listed here, such as the Apache and OpenLiteSpeed web servers, is not managed by NimVor. The names and marks belong to their projects and owners; see <a href="/credits">Credits</a>.</p>
    </div>
</section>
