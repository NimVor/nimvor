<?php
/** @var \NimVorSite\Core\View $v */
/** @var array<string, mixed> $feature */
/** @var array<string, array<string, mixed>> $all */
$f = $feature;
$v->layout('layouts/site');
$v->set('title', $f['title'] . ' feature');
$v->set('description', $f['blurb'] . ' ' . ($f['items'][0] ?? ''));
$code = static fn (string $t): string => preg_replace('/`([^`]+)`/', '<code>$1</code>', e($t)) ?? e($t);
?>
<?= $v->partial('partials/page-head', ['title' => $f['title'], 'intro' => $f['blurb'], 'crumbs' => [['Features', '/features'], [$f['title'], '']]]) ?>
<section class="section">
    <div class="container split">
        <div>
            <span class="eyebrow">Overview</span>
            <h2>What it does</h2>
            <p class="lead"><?= e($f['blurb']) ?></p>
            <h3 class="mt-2">Key capabilities</h3>
            <ul class="checks">
                <?php foreach ($f['items'] as $item): ?><li><?= $v->icon('check', 18) ?><span><?= $code($item) ?></span></li><?php endforeach; ?>
            </ul>
        </div>
        <div class="card">
            <div class="card-icon"><?= $v->icon($f['icon']) ?></div>
            <h3>Benefits</h3>
            <ul class="checks mt-0">
                <?php foreach ($f['benefits'] as $b): ?><li><?= $v->icon('check', 18) ?><span><?= $code($b) ?></span></li><?php endforeach; ?>
            </ul>
        </div>
    </div>
</section>
<?php if (!empty($f['shot'])): ?>
<section class="section">
    <div class="container"><?= $v->partial('partials/panel-shot', ['shot' => $f['shot'], 'alt' => 'The ' . $f['title'] . ' page of the NimVor panel']) ?></div>
</section>
<?php endif; ?>
<?php if ($f['how'] !== []): ?>
<section class="section section-soft">
    <div class="container">
        <span class="eyebrow">How it works</span>
        <div class="steps mt-2">
            <?php foreach ($f['how'] as $step): ?><div class="step"><p class="mb-0"><?= $code($step) ?></p></div><?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>
<?php if ($f['options'] !== []): ?>
<section class="section">
    <div class="container">
        <span class="eyebrow">Configuration options</span>
        <div class="pills mt-2">
            <?php foreach ($f['options'] as $o): ?><span class="pill"><?= $code($o) ?></span><?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>
<?php $rel = array_values(array_filter(array_map(static fn (string $s): ?array => $all[$s] ?? null, $f['related']))); ?>
<?php if ($rel !== []): ?>
<section class="section section-soft">
    <div class="container">
        <span class="eyebrow">Related features</span>
        <div class="grid grid-3">
            <?php foreach ($rel as $r): ?>
                <a class="card card-link" href="/features/<?= e($r['slug']) ?>">
                    <div class="card-icon"><?= $v->icon($r['icon']) ?></div>
                    <h3><?= e($r['title']) ?></h3>
                    <p class="muted"><?= e($r['blurb']) ?></p>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>
<section class="section">
    <div class="container"><div class="cta-band"><h2>See it on your own server</h2><p>Install in read-only mode first and look at what NimVor finds.</p><a class="btn btn-primary btn-lg" href="/get-started">Install NimVor</a></div></div>
</section>
