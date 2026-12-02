<?php
/** @var \NimVorSite\Core\View $v */
$v->layout('layouts/site');
$v->set('title', 'Features');
$v->set('description', 'Everything NimVor manages: websites and their protection, PHP versions, WordPress and apps, email, DNS and DNSSEC, SSL, MySQL, PostgreSQL and MongoDB, files, backups, moving from another panel, security, monitoring, hosting plans, customer themes, automation and an API.');
$groups = require dirname(__DIR__, 3) . '/content/features.php';
?>
<?= $v->partial('partials/page-head', ['title' => 'Features', 'intro' => 'What NimVor manages today, and how it keeps each change safe.', 'crumbs' => [['Features', '']]]) ?>

<?php if (!empty($latest)): ?>
<section class="section feature-new">
    <div class="container">
        <a class="rel-banner" href="/resources/releases/<?= e(rawurlencode($latest['version'])) ?>">
            <span class="badge badge-ok">New in <?= e($latest['version']) ?></span>
            <span class="rel-banner-text"><?= $latest['summary'] !== '' ? strip_tags($inline($latest['summary'])) : e(count($latest['sections']) > 0 ? $latest['count'] . ' changes in this release.' : 'The latest release.') ?></span>
            <span class="link-arrow">Release notes <?= $v->icon('arrow', 16) ?></span>
        </a>
    </div>
</section>
<?php endif; ?>
<section class="section">
    <div class="container">
        <div class="grid grid-2">
            <?php foreach ($groups as [$id, $icon, $title, $blurb, $items]): ?>
                <article class="card" id="<?= e($id) ?>">
                    <div class="card-icon"><?= $v->icon($icon) ?></div>
                    <h2 class="h-card"><a href="/features/<?= e($id) ?>"><?= e($title) ?></a></h2>
                    <p class="muted"><?= e($blurb) ?></p>
                    <ul class="checks">
                        <?php foreach ($items as $item): ?>
                            <li><?= $v->icon('check', 18) ?><span><?= preg_replace('/`([^`]+)`/', '<code>$1</code>', e($item)) ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                    <a class="link-arrow" href="/features/<?= e($id) ?>">Details: <?= e($title) ?> <?= $v->icon('arrow', 16) ?></a>
                </article>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<section class="section section-soft">
    <div class="container split">
        <div>
            <span class="eyebrow">Under the hood</span>
            <h2>Two parts, with a hard line between them</h2>
            <p class="lead">The panel is a PHP web application. It never runs shell commands. The agent is a small Go service on the server that performs a fixed list of named actions.</p>
        </div>
        <div class="card">
            <ul class="checks mt-0">
                <li><?= $v->icon('check', 18) ?><span>The panel talks to the agent over a Unix socket (token and peer check) or, for remote servers, pinned TLS 1.3.</span></li>
                <li><?= $v->icon('check', 18) ?><span>The agent starts only allowlisted programs with fixed argument shapes, never through a shell.</span></li>
                <li><?= $v->icon('check', 18) ?><span>A write gate keeps every changing action off until you enable write mode.</span></li>
                <li><?= $v->icon('check', 18) ?><span>Long jobs run in the background, one at a time per target.</span></li>
            </ul>
        </div>
    </div>
</section>

<section class="section">
    <div class="container">
        <div class="cta-band">
            <h2>See it on your own server</h2>
            <p>Install in read-only mode first and look at what NimVor finds.</p>
            <a class="btn btn-primary btn-lg" href="/get-started">Install NimVor</a>
        </div>
    </div>
</section>
