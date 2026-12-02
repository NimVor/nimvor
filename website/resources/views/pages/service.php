<?php
/** @var \NimVorSite\Core\View $v */
/** @var array<string, mixed> $service */
/** @var array<string, array<string, mixed>> $all */
$s = $service;
$status = ['integrated' => ['Fully integrated', 'badge-ok', 'NimVor installs or detects it and manages it from the panel.'], 'optional' => ['Optional integration', 'badge-new', 'Managed by NimVor, but only installed when an administrator asks for it.'], 'host' => ['Host technology', 'badge-off', 'Runs on the server and NimVor uses it, without managing it.']];
[$sl, $sb, $sd] = $status[$s['status']];
$v->layout('layouts/site');
$v->set('title', $s['name'] . ' with NimVor');
$v->set('description', $s['tagline'] . ' ' . $s['overview']);
$code = static fn (string $t): string => preg_replace('/`([^`]+)`/', '<code>$1</code>', e($t)) ?? e($t);
?>
<?= $v->partial('partials/page-head', ['title' => $s['name'], 'intro' => $s['tagline'], 'crumbs' => [['Supported services', '/services'], [$s['name'], '']]]) ?>
<section class="section">
    <div class="container split">
        <div>
            <div class="svc-head"><?= $v->partial('partials/service-mark', ['svc' => $s, 'size' => 64]) ?><span class="badge <?= e($sb) ?>"><?= e($sl) ?></span></div>
            <p class="muted"><?= e($sd) ?></p>
            <span class="eyebrow">Overview</span>
            <p class="lead"><?= $code($s['overview']) ?></p>
            <h3>Why it is used</h3>
            <p><?= $code($s['why']) ?></p>
            <h3>How NimVor works with it</h3>
            <p><?= $code($s['integration']) ?></p>
        </div>
        <div class="card">
            <h3>What you can do</h3>
            <ul class="checks mt-0">
                <?php foreach ($s['features'] as $f): ?><li><?= $v->icon('check', 18) ?><span><?= $code($f) ?></span></li><?php endforeach; ?>
            </ul>
            <h3 class="mt-2">Supported versions</h3>
            <p class="mb-0"><?= $code($s['versions']) ?></p>
        </div>
    </div>
</section>
<?php if (!empty($s['shot'])): ?>
<section class="section">
    <div class="container"><?= $v->partial('partials/panel-shot', ['shot' => $s['shot'], 'alt' => 'The page of the NimVor panel that manages ' . $s['name']]) ?></div>
</section>
<?php endif; ?>
<section class="section section-soft">
    <div class="container grid grid-2">
        <div class="card"><h3>Advantages</h3><ul class="checks mt-0"><?php foreach ($s['pros'] as $p): ?><li><?= $v->icon('check', 18) ?><span><?= $code($p) ?></span></li><?php endforeach; ?></ul></div>
        <div class="card"><h3>Things to know</h3><ul class="checks mt-0"><?php foreach ($s['cons'] as $c): ?><li><?= $v->icon('info', 18) ?><span><?= $code($c) ?></span></li><?php endforeach; ?></ul></div>
    </div>
</section>
<?php $rel = array_values(array_filter(array_map(static fn (string $k): ?array => $all[$k] ?? null, $s['related']))); ?>
<?php if ($rel !== []): ?>
<section class="section">
    <div class="container">
        <span class="eyebrow">Related services</span>
        <div class="grid grid-3">
            <?php foreach ($rel as $r): ?>
                <a class="card card-link" href="/services/<?= e($r['slug']) ?>"><?= $v->partial('partials/service-mark', ['svc' => $r, 'size' => 40]) ?><h3><?= e($r['name']) ?></h3><p class="muted"><?= e($r['tagline']) ?></p></a>
            <?php endforeach; ?>
        </div>
        <p class="muted mt-2 mb-0">The mark of <?= e($s['name']) ?> belongs to its owner and is shown to name the software; see <a href="/credits">Credits</a>.</p>
    </div>
</section>
<?php endif; ?>
