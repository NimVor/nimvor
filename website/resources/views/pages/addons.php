<?php
/** @var \NimVorSite\Core\View $v */
/** @var array<string, array<string, mixed>> $addons */
$v->layout('layouts/site');
$v->set('title', 'Add-ons');
$v->set('description', 'ModSecurity, ionCube Loader, phpMyAdmin, Adminer, Roundcube, WordPress Toolkit, page cache, web terminal and more: what NimVor adds on request.');
$groups = [];
foreach ($addons as $a) {
    $groups[$a['group']][] = $a;
}
?>
<?= $v->partial('partials/page-head', ['title' => 'Add-ons', 'intro' => 'Tools NimVor installs or switches on when you ask, each checked, reversible and recorded.', 'crumbs' => [['Add-ons', '']]]) ?>
<section class="section">
    <div class="container">
        <?= $v->partial('partials/filter-bar', ['label' => 'Find an add-on', 'groups' => array_keys($groups)]) ?>
        <?php foreach ($groups as $name => $list): ?>
            <div class="filter-group" data-filter-group="<?= e($name) ?>">
                <h2><?= e($name) ?></h2>
                <div class="tile-grid">
                    <?php foreach ($list as $a): ?>
                        <a class="tile" href="/addons/<?= e($a['slug']) ?>" data-filter-item data-name="<?= e(strtolower($a['name'] . ' ' . $a['tagline'])) ?>">
                            <?= $v->partial('partials/service-mark', ['svc' => $a, 'kind' => 'addons', 'size' => 48]) ?>
                            <strong><?= e($a['name']) ?></strong>
                            <span class="muted"><?= e($a['tagline']) ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
        <p class="muted" data-filter-empty hidden>No add-on matches. Try another word.</p>
    </div>
</section>
