<?php /** @var \NimVorSite\Core\View $v */ ?>
<div class="announce" role="region" aria-label="News and links">
    <div class="container announce-bar">
        <div class="announce-news">
            <?php if (!empty($news)): ?><span class="tag">NEWS</span><a href="/resources/blog/<?= e(rawurlencode($news['slug'])) ?>"><?= e($news['title']) ?></a><time class="announce-date" datetime="<?= e($news['date']) ?>"><?= e($news['date']) ?></time>
            <?php else: ?><span class="tag">FREE</span>NimVor is free and open source under the MIT licence.<a href="https://github.com/NimVor/nimvor" rel="noopener">Read the code &rarr;</a><?php endif; ?>
        </div>
        <div class="announce-links">
            <a href="https://github.com/NimVor/nimvor" rel="noopener"><?= $v->icon('git', 15) ?><span>GitHub</span></a>
            <a class="announce-family" href="https://whasys.com" rel="noopener">A <strong>WhaSys</strong> family project</a>
            <a class="announce-sponsor" href="/resources/sponsors"><?= $v->icon('heart', 15) ?><span>Sponsor</span></a>
        </div>
    </div>
</div>
<header class="site-header">
    <div class="container bar">
        <a class="brand" href="/" aria-label="NimVor home"><img src="<?= e($v->asset('img/logo-light.png')) ?>" width="44" height="44" alt="">NimVor</a>
        <button class="nav-toggle" type="button" data-nav-toggle aria-expanded="false" aria-controls="site-nav" aria-label="Menu"><?= $v->icon('menu', 22) ?></button>
        <nav class="nav" id="site-nav" aria-label="Main">
            <a href="/"<?= $path === '/' ? ' aria-current="page"' : '' ?>>Home</a>
            <a href="/features"<?= $v->active('/features') ?>>Features</a>
            <div class="has-menu">
                <button class="nav-link" type="button" aria-expanded="false" aria-haspopup="true">Services <?= $v->icon('arrow', 12) ?></button>
                <div class="menu">
                    <a href="/services"><span class="ico"><?= $v->icon('server', 20) ?></span><span>Supported services<small>Web, PHP, databases, mail, DNS</small></span></a>
                    <a href="/apps"><span class="ico"><?= $v->icon('bolt', 20) ?></span><span>Applications<small>WordPress and 50 more, one click</small></span></a>
                    <a href="/addons"><span class="ico"><?= $v->icon('tool', 20) ?></span><span>Add-ons<small>ModSecurity, ionCube, webmail</small></span></a>
                </div>
            </div>
            <div class="has-menu">
                <button class="nav-link" type="button" aria-expanded="false" aria-haspopup="true">Resources <?= $v->icon('arrow', 12) ?></button>
                <div class="menu">
                    <a href="/docs"><span class="ico"><?= $v->icon('book', 20) ?></span><span>Documentation<small>Install, administer, extend</small></span></a>
                    <a href="/api-reference"><span class="ico"><?= $v->icon('code', 20) ?></span><span>API reference<small>Every panel endpoint</small></span></a>
                    <a href="/resources/videos"><span class="ico"><?= $v->icon('play', 20) ?></span><span>Videos<small>Walkthroughs of the panel</small></span></a>
                    <a href="/resources/blog"><span class="ico"><?= $v->icon('pen', 20) ?></span><span>Blog<small>News and how-tos</small></span></a>
                    <a href="/resources/build-services"><span class="ico"><?= $v->icon('tool', 20) ?></span><span>Build services<small>Migrations, installs, custom work</small></span></a>
                    <a href="/reviews"><span class="ico"><?= $v->icon('star', 20) ?></span><span>Reviews<small>What people say about NimVor</small></span></a>
                </div>
            </div>
            <div class="has-menu">
                <button class="nav-link" type="button" aria-expanded="false" aria-haspopup="true">Support <?= $v->icon('arrow', 12) ?></button>
                <div class="menu">
                    <a href="/support/contact"><span class="ico"><?= $v->icon('chat', 20) ?></span><span>Contact us<small>Write to the project</small></span></a>
                    <a href="/support/privacy"><span class="ico"><?= $v->icon('lock', 20) ?></span><span>Privacy policy<small>What this site stores</small></span></a>
                    <a href="/resources/community"><span class="ico"><?= $v->icon('git', 20) ?></span><span>Questions &amp; answers<small>Guides, help and the source</small></span></a>
                    <a href="/resources/sponsors"><span class="ico"><?= $v->icon('heart', 20) ?></span><span>Sponsors<small>Who keeps NimVor free</small></span></a>
                </div>
            </div>
            <a href="/resources/about"<?= $v->active('/resources/about') ?>>About us</a>
        </nav>
        <div class="header-cta">
            <a class="header-search" href="/docs/search" aria-label="Search guides and documentation" title="Search"><?= $v->icon('search', 20) ?></a>
            <?php if ($user !== null): ?>
                <a class="link-plain" href="<?= ($user['role'] ?? '') === 'admin' ? '/admin' : '/account' ?>">Dashboard</a>
                <form method="post" action="/logout" class="inline-form"><?= $v->csrf() ?><button class="btn btn-dark btn-sm" type="submit">Log out</button></form>
            <?php else: ?>
                <a class="link-plain" href="/login">Log in</a>
                <a class="btn btn-dark" href="/get-started">Get started</a>
            <?php endif; ?>
        </div>
    </div>
</header>
