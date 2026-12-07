<?php
/** @var \NimVorSite\Core\View $v */
/** @var array<string, array<string, mixed>> $apps */
$v->layout('layouts/site');
$v->set('title', 'Applications you can install');
$v->set('description', 'WordPress, WooCommerce, Joomla, Nextcloud, Gitea, Laravel, Django and dozens more, installed on a website from the NimVor application installer.');
$groups = [];
foreach ($apps as $a) {
    $groups[$a['category']][] = $a;
}
?>
<?= $v->partial('partials/page-head', ['title' => 'Applications you can install', 'intro' => count($apps) . ' applications, installed on a website in a few clicks, reviewed first and owned by the site\'s user.', 'crumbs' => [['Applications', '']]]) ?>
<section class="section">
    <div class="container">
        <?= $v->partial('partials/filter-bar', ['label' => 'Find an application', 'groups' => array_keys($groups)]) ?>
        <?php foreach ($groups as $name => $list): ?>
            <div class="filter-group" data-filter-group="<?= e($name) ?>">
                <h2><?= e($name) ?></h2>
                <div class="tile-grid">
                    <?php foreach ($list as $a): ?>
                        <a class="tile" href="/apps/<?= e($a['slug']) ?>" data-filter-item data-name="<?= e(strtolower($a['name'] . ' ' . $a['about'])) ?>">
                            <?= $v->partial('partials/service-mark', ['svc' => $a, 'kind' => 'apps', 'size' => 48]) ?>
                            <strong><?= e($a['name']) ?></strong>
                            <span class="muted"><?= e($a['about']) ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
        <p class="muted" data-filter-empty hidden>No application matches. Try another word.</p>
    </div>
</section>
<section class="section section-soft">
    <div class="container narrow prose">
        <h2 class="mt-0">How an install works</h2>
        <p>Pick a website and an application. NimVor shows a plan first: the checks, the database it will create, the download and the files. Downloads are verified, files belong to the website's own user and the install can be repeated safely. An administrator chooses which applications customers may install.</p>
        <p>Names and marks belong to their projects and owners and are used only to name the software; see <a href="/credits">Credits</a>.</p>
    </div>
</section>
