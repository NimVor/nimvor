<?php
/** @var \NimVorSite\Core\View $v */
/** @var list<array<string, string>> $credits */
$v->layout('layouts/site');
$v->set('title', 'Credits');
$v->set('description', 'Where the logos and icons on the NimVor website come from, and who made them.');
?>
<?= $v->partial('partials/page-head', ['title' => 'Credits', 'intro' => 'The logos and icons used on this site, and where they come from.', 'crumbs' => [['Credits', '']]]) ?>
<section class="section">
    <div class="container">
        <div class="card">
            <ul class="checks mt-0">
                <?php foreach ($credits as $c): ?>
                    <li><?= $v->icon('check', 18) ?><span><?= e($c['what']) ?>: <a href="<?= e($c['url']) ?>" rel="noopener"><?= e($c['source']) ?></a> by <?= e($c['by']) ?> (<?= e($c['licence']) ?>).</span></li>
                <?php endforeach; ?>
            </ul>
        </div>
        <p class="muted mt-2">The names and marks of the software shown on the <a href="/services">supported services</a> pages belong to their projects and owners. They are shown only to say which software NimVor works with, and say nothing about endorsement.</p>
    </div>
</section>
