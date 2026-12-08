<?php
/** @var \NimVorSite\Core\View $v */
$v->layout('layouts/site');
$v->set('title', 'Resources');
$v->set('description', 'Everything beyond the product pages: documentation, the blog, questions and answers, videos, releases, known problems and live usage statistics.');
$items = [
    ['/resources/documentation', 'book', 'Documentation', 'Install, administer and extend NimVor, with the commands you will actually use.'],
    ['/resources/videos', 'play', 'Videos', 'Walkthroughs of the panel: install, websites, email, DNS, SSL, backups, security and migrations.'],
    ['/resources/releases', 'bolt', 'Releases', 'Every version of NimVor with what was added, changed and fixed, and its downloads.'],
    ['/resources/blog', 'pen', 'Blog', 'News and how-tos from the project.'],
    ['/resources/community', 'chat', 'Questions & answers', 'Short answers about installing and running NimVor, plus the source, known problems and how to contribute.'],
    ['/resources/build-services', 'tool', 'Build services', 'Paid help: migrations, installs, reviews and custom features.'],
    ['/resources/sponsors', 'heart', 'Sponsors', 'The people and companies that keep NimVor free.'],
    ['/resources/about', 'info', 'About us', 'What NimVor is, why it exists and the rules it follows.'],
];
?>
<?= $v->partial('partials/page-head', ['title' => 'Resources', 'intro' => 'Everything for installing, running and contributing to NimVor.', 'crumbs' => [['Resources', '']]]) ?>
<section class="section">
    <div class="container grid grid-3">
        <?php foreach ($items as [$href, $icon, $title, $text]): ?>
            <a class="card card-link" href="<?= e($href) ?>"><div class="card-icon"><?= $v->icon($icon) ?></div><h3><?= e($title) ?></h3><p class="muted"><?= e($text) ?></p></a>
        <?php endforeach; ?>
    </div>
</section>
