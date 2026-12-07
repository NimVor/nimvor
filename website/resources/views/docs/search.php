<?php
/** @var \NimVorSite\Core\View $v */
/** @var string $q */
/** @var list<array<string, mixed>> $results documentation pages */
/** @var array<string, list<array<string, mixed>>> $guides guides and product pages by kind */
/** @var array<string, list<array<string, mixed>>> $groups */
$v->layout('layouts/site');
$v->set('title', $q !== '' ? 'Search: ' . $q : 'Search');
$v->set('description', 'Search the NimVor guides for services, features, applications and add-ons, and the documentation.');
$v->set('noindex', '1');
$total = count($results) + array_sum(array_map('count', $guides));
$kinds = \NimVorSite\Services\Catalog::KINDS;
?>
<div class="container doc-wrap doc-wrap-2">
    <aside class="doc-side"><?= $v->partial('partials/docs-sidebar', ['groups' => $groups, 'slug' => '', 'q' => $q]) ?></aside>
    <article class="doc">
        <div class="crumbs"><a href="/">Home</a> / <a href="/docs">Documentation</a> / Search</div>
        <h1 class="doc-h1">Search</h1>
        <form class="search-big" method="get" action="/docs/search" role="search">
            <label class="sr-only" for="search-q">Search guides and documentation</label>
            <input class="input" id="search-q" name="q" type="search" placeholder="Try nginx, ssl, backup, wordpress, 502…" minlength="2" maxlength="80" value="<?= e($q) ?>" autofocus>
            <button class="btn btn-primary" type="submit">Search</button>
        </form>
        <?php if (mb_strlen($q) < 2): ?>
            <p class="muted">Type at least two characters. Search covers every service, feature, application and add-on guide, their questions and commands, and the documentation.</p>
        <?php elseif ($total === 0): ?>
            <p>Nothing matches <strong><?= e($q) ?></strong>. Try a shorter word, or browse <a href="/services">services</a>, <a href="/features">features</a>, <a href="/apps">applications</a> and <a href="/addons">add-ons</a>.</p>
        <?php else: ?>
            <p class="muted"><?= (int) $total ?> result<?= $total === 1 ? '' : 's' ?> for <strong><?= e($q) ?></strong>.</p>
            <nav class="result-jump" aria-label="Result groups">
                <?php foreach ($kinds as $k => [$label]): if (!empty($guides[$k])): ?><a href="#res-<?= e($k) ?>"><?= e($label) ?> <span><?= count($guides[$k]) ?></span></a><?php endif; endforeach; ?>
                <?php if ($results !== []): ?><a href="#res-docs">Documentation <span><?= count($results) ?></span></a><?php endif; ?>
            </nav>
            <?php foreach ($kinds as $k => [$label]): if (empty($guides[$k])) { continue; } ?>
                <section id="res-<?= e($k) ?>" class="result-group">
                    <h2><?= e($label) ?></h2>
                    <ul class="doc-results">
                        <?php foreach ($guides[$k] as $r): ?>
                            <li><a href="<?= e($r['url']) ?>"><strong><?= e($r['name']) ?></strong><span class="badge"><?= e($r['group']) ?></span><?= $r['guide'] ? '' : '<span class="badge badge-off">overview</span>' ?></a><p class="muted mb-0"><?= e($r['snippet']) ?></p></li>
                        <?php endforeach; ?>
                    </ul>
                </section>
            <?php endforeach; ?>
            <?php if ($results !== []): ?>
                <section id="res-docs" class="result-group">
                    <h2>Documentation</h2>
                    <ul class="doc-results">
                        <?php foreach ($results as $r): ?>
                            <li><a href="<?= e(\NimVorSite\Services\DocsCatalog::url((string) $r['slug'])) ?>"><strong><?= e($r['title']) ?></strong><span class="badge"><?= e($r['group']) ?></span></a><p class="muted mb-0"><?= e($r['snippet']) ?></p></li>
                        <?php endforeach; ?>
                    </ul>
                </section>
            <?php endif; ?>
        <?php endif; ?>
    </article>
</div>
