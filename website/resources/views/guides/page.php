<?php
/**
 * A guide in the documentation layout (see Guides and Support\Markdown).
 * @var \NimVorSite\Core\View $v
 * @var string $kind
 * @var string $slug
 * @var array<string, mixed> $entry
 * @var array{meta: array<string, mixed>, html: string, toc: list<array{level: int, id: string, text: string}>, text: string} $guide
 * @var array<string, list<array{slug: string, name: string, url: string, guide: bool}>> $groups
 * @var ?array{name: string, url: string} $prev
 * @var ?array{name: string, url: string} $next
 * @var list<array{name: string, url: string, tagline: string, kind: string}> $related
 */
[$kindLabel, $kindOne, $prefix] = \NimVorSite\Services\Catalog::KINDS[$kind];
$meta = $guide['meta'];
$name = (string) ($entry['name'] ?? $entry['title']);
$title = $meta['title'] !== '' ? (string) $meta['title'] : $name;
$status = ['integrated' => ['Fully integrated', 'badge-ok'], 'optional' => ['Optional integration', 'badge-new'], 'host' => ['Host technology', 'badge-off']];
$v->layout('layouts/site');
$v->set('title', $title . ' · ' . $kindOne . ' guide');
$v->set('description', $meta['summary'] !== '' ? (string) $meta['summary'] : (string) ($entry['tagline'] ?? ''));
$v->set('ogtype', 'article');
$crumbs = [['Home', '/'], [$kindLabel, $prefix], [$name, '']];
$toc = $guide['toc'];
$edit = 'https://github.com/NimVor/nimvor/edit/main/website/content/guides/' . $kind . '/' . $slug . '.md';
?>
<div class="container doc-wrap">
    <aside class="doc-side"><?= $v->partial('partials/guide-sidebar', ['kind' => $kind, 'slug' => $slug, 'groups' => $groups]) ?></aside>
    <article class="doc">
        <nav class="crumbs" aria-label="Breadcrumb"><a href="/">Home</a> / <a href="<?= e($prefix) ?>"><?= e($kindLabel) ?></a> / <?= e($name) ?></nav>
        <header class="guide-head">
            <?php $icon = $v->catalogIcon($kind, $slug); ?>
            <?php if ($icon !== null): ?><img class="svc-logo guide-logo" src="<?= e($icon) ?>" width="64" height="64" alt="" decoding="async"><?php endif; ?>
            <p class="eyebrow"><?= e($kindOne) ?><?= !empty($entry['group']) && $kind !== 'features' ? ' · ' . e((string) $entry['group']) : '' ?></p>
            <h1 class="doc-h1"><?= e($title) ?></h1>
            <?php if ($meta['summary'] !== ''): ?><p class="lead"><?= e((string) $meta['summary']) ?></p><?php endif; ?>
            <div class="guide-facts">
                <?php if ($kind === 'services' && isset($status[$entry['status'] ?? ''])): [$sl, $sb] = $status[$entry['status']]; ?><span class="badge <?= e($sb) ?>"><?= e($sl) ?></span><?php endif; ?>
                <?php if ($meta['applies'] !== ''): ?><span class="fact"><?= $v->icon('check', 14) ?> <?= e((string) $meta['applies']) ?></span><?php endif; ?>
                <?php if ($meta['updated'] !== ''): ?><span class="fact muted">Reviewed against NimVor <?= e((string) $meta['updated']) ?></span><?php endif; ?>
            </div>
        </header>
        <?php if ($meta['status'] === 'partial' && $meta['review'] !== []): ?>
            <div class="callout callout-warning" role="note"><p class="callout-title">Parts of this guide still need review</p>
                <ul><?php foreach ($meta['review'] as $r): ?><li><?= e((string) $r) ?></li><?php endforeach; ?></ul>
            </div>
        <?php endif; ?>
        <div class="prose doc-body" data-doc-body><?= $guide['html'] ?></div>
        <?php if ($related !== []): ?>
            <section class="guide-related" aria-label="Related guides">
                <h2>Related guides</h2>
                <div class="grid grid-3">
                    <?php foreach ($related as $r): ?>
                        <a class="card card-link" href="<?= e($r['url']) ?>"><p class="eyebrow"><?= e($r['kind']) ?></p><h3><?= e($r['name']) ?></h3><p class="muted"><?= e($r['tagline']) ?></p></a>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>
        <div class="doc-foot">
            <a href="<?= e($edit) ?>" rel="noopener">Improve this guide on GitHub</a>
            <a href="/support/contact">Something wrong or missing? Tell us</a>
        </div>
        <nav class="doc-pager" aria-label="Previous and next guide">
            <?php if ($prev !== null): ?><a href="<?= e($prev['url']) ?>"><small>Previous</small><?= e($prev['name']) ?></a><?php else: ?><span></span><?php endif; ?>
            <?php if ($next !== null): ?><a class="right" href="<?= e($next['url']) ?>"><small>Next</small><?= e($next['name']) ?></a><?php endif; ?>
        </nav>
    </article>
    <?php if (count($toc) > 1): ?>
        <aside class="doc-toc" aria-label="On this page">
            <h2>On this page</h2>
            <ul><?php foreach ($toc as $t): ?><li class="l<?= (int) $t['level'] ?>"><a href="#<?= e($t['id']) ?>"><?= e($t['text']) ?></a></li><?php endforeach; ?></ul>
        </aside>
    <?php endif; ?>
</div>
<script type="application/ld+json"><?= json_encode(['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => array_map(static fn (array $c, int $i): array => ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $c[0]] + ($c[1] !== '' ? ['item' => $siteUrl . $c[1]] : []), $crumbs, array_keys($crumbs))], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
<?php if (!empty($guide['faq'])): ?>
<script type="application/ld+json"><?= json_encode(['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => array_map(static fn (array $f): array => ['@type' => 'Question', 'name' => $f[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => mb_substr($f[1], 0, 600)]], array_slice($guide['faq'], 0, 12))], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
<?php endif; ?>
