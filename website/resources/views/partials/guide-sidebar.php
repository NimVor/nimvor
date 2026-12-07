<?php
/**
 * The sidebar of a guide: search, the four kinds, and the entries of the current kind by group.
 * @var \NimVorSite\Core\View $v
 * @var string $kind
 * @var string $slug
 * @var array<string, list<array{slug: string, name: string, url: string, guide: bool}>> $groups
 */
?>
<details class="doc-menu" open>
    <summary><?= $v->icon('menu', 18) ?> Guides menu</summary>
    <form class="doc-search" method="get" action="/docs/search" role="search">
        <label class="sr-only" for="doc-q">Search the guides and documentation</label>
        <input class="input" id="doc-q" name="q" type="search" placeholder="Search guides and docs" minlength="2" maxlength="80">
    </form>
    <nav class="kind-tabs" aria-label="Kinds of guide">
        <?php foreach (\NimVorSite\Services\Catalog::KINDS as $k => [$label, , $prefix]): ?>
            <a href="<?= e($prefix) ?>"<?= $k === $kind ? ' aria-current="true"' : '' ?>><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <nav aria-label="<?= e(\NimVorSite\Services\Catalog::KINDS[$kind][0]) ?>">
        <?php foreach ($groups as $group => $items): ?>
            <h2 class="doc-group"><?= e($group) ?></h2>
            <ul>
                <?php foreach ($items as $i): ?>
                    <li><a href="<?= e($i['url']) ?>"<?= $i['slug'] === $slug ? ' aria-current="page"' : '' ?>><?= e($i['name']) ?><?= $i['guide'] ? '' : '<span class="soon" title="Overview only: the full guide is being written"> ·</span>' ?></a></li>
                <?php endforeach; ?>
            </ul>
        <?php endforeach; ?>
    </nav>
</details>
