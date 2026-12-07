<?php
/**
 * One product page, the same shape for a service, an app, an add-on and a feature: a hero with the key points beside
 * it, a strip of facts, what it does, how it works, how NimVor stays safe with it, who it suits, what to know, the
 * questions people ask, and what to read next. A section with nothing to show is left out.
 *
 * @var \NimVorSite\Core\View $v
 * @var array<string, mixed> $p {
 *   kind: string (label above the title), crumbs: list<array{0:string,1:string}>, name: string, tagline: string,
 *   mark: ?array (a service-mark argument), icon: string, badge: ?array{0:string,1:string},
 *   overview: string, shot: string, stats: list<array{0:string,1:string}>, features_title: string,
 *   features: list<string>, steps: list<string>, safe_title: string, safe: string, why: string, audience_title: string,
 *   audience: list<string>, pros: list<string>, cons: list<string>, options: list<string>,
 *   faq: list<array{0:string,1:string}>, related_title: string, related: list<array{href:string,name:string,tagline:string,icon:string}>,
 *   cta_title: string, cta_text: string, notes: string }
 */
$code = static fn (string $t): string => preg_replace('/`([^`]+)`/', '<code>$1</code>', e($t)) ?? e($t);
?>
<section class="pp-hero">
    <div class="container pp-hero-grid">
        <div>
            <div class="crumbs"><a href="/">Home</a><?php foreach ($p['crumbs'] as [$label, $href]): ?> / <?= $href === '' ? e($label) : '<a href="' . e($href) . '">' . e($label) . '</a>' ?><?php endforeach; ?></div>
            <span class="eyebrow"><?= e($p['kind']) ?></span>
            <h1><?= e($p['name']) ?></h1>
            <p class="lead"><?= e($p['tagline']) ?></p>
            <?php if (!empty($p['badge'])): ?><p><span class="badge <?= e($p['badge'][1]) ?>"><?= e($p['badge'][0]) ?></span></p><?php endif; ?>
            <div class="pp-actions">
                <a class="btn btn-primary btn-lg" href="/get-started">Install NimVor free</a>
                <a class="btn btn-outline btn-lg" href="/resources/community">Questions and answers</a>
            </div>
        </div>
        <div class="pp-hero-card">
            <div class="pp-mark">
                <?php if (!empty($p['mark'])): ?><?= $v->partial('partials/service-mark', ['svc' => $p['mark'], 'kind' => $p['mark_kind'] ?? 'services', 'size' => 72]) ?>
                <?php else: ?><span class="svc-icon"><?= $v->icon((string) $p['icon'], 44) ?></span><?php endif; ?>
            </div>
            <p class="mb-0"><?= $code((string) $p['overview']) ?></p>
        </div>
    </div>
</section>
<?php if ($p['stats'] !== []): ?>
<section class="pp-stats">
    <div class="container pp-stats-grid">
        <?php foreach ($p['stats'] as [$label, $value]): ?>
            <div><strong><?= e($value) ?></strong><span><?= e($label) ?></span></div>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>
<?php if ($p['features'] !== []): ?>
<section class="section">
    <div class="container">
        <div class="section-head"><span class="eyebrow">What you get</span><h2><?= e($p['features_title']) ?></h2></div>
        <div class="pp-feature-grid">
            <?php foreach ($p['features'] as $f): ?>
                <div class="pp-feature"><span class="pp-tick"><?= $v->icon('check', 18) ?></span><p class="mb-0"><?= $code($f) ?></p></div>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>
<?php if (!empty($p['shot'])): ?>
<section class="section section-soft">
    <div class="container"><?= $v->partial('partials/panel-shot', ['shot' => $p['shot'], 'alt' => 'The page of the NimVor panel that manages ' . $p['name']]) ?></div>
</section>
<?php endif; ?>
<?php if ($p['steps'] !== []): ?>
<section class="section<?= empty($p['shot']) ? ' section-soft' : '' ?>">
    <div class="container">
        <div class="section-head"><span class="eyebrow">How it works</span><h2>From nothing to working in three steps</h2></div>
        <div class="pp-steps">
            <?php foreach (array_slice($p['steps'], 0, 4) as $i => $s): ?>
                <div class="pp-step"><span class="pp-step-n"><?= (int) $i + 1 ?></span><p class="mb-0"><?= $code($s) ?></p></div>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>
<?php if ($p['safe'] !== ''): ?>
<section class="section section-dark">
    <div class="container pp-safe">
        <div>
            <span class="eyebrow"><?= e($p['safe_title']) ?></span>
            <h2>Every change is checked before it is kept</h2>
            <p class="lead"><?= $code((string) $p['safe']) ?></p>
        </div>
        <div class="pp-safe-list">
            <div><?= $v->icon('shield', 22) ?><span>Detect, back up, validate, apply, verify</span></div>
            <div><?= $v->icon('check', 22) ?><span>Rolled back when a check fails</span></div>
            <div><?= $v->icon('book', 22) ?><span>Recorded in the audit log</span></div>
        </div>
    </div>
</section>
<?php endif; ?>
<?php if ($p['audience'] !== [] || $p['why'] !== ''): ?>
<section class="section">
    <div class="container">
        <div class="section-head"><span class="eyebrow"><?= e($p['audience_title']) ?></span><h2>Who it is for</h2><?php if ($p['why'] !== ''): ?><p><?= $code((string) $p['why']) ?></p><?php endif; ?></div>
        <div class="grid grid-3">
            <?php foreach ($p['audience'] as $a): ?>
                <div class="card"><div class="card-icon"><?= $v->icon('users') ?></div><p class="mb-0"><?= e(ucfirst($a)) ?></p></div>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>
<?php if ($p['options'] !== []): ?>
<section class="section section-soft">
    <div class="container">
        <span class="eyebrow">Configuration options</span>
        <div class="pills mt-2"><?php foreach ($p['options'] as $o): ?><span class="pill"><?= $code($o) ?></span><?php endforeach; ?></div>
    </div>
</section>
<?php endif; ?>
<?php if ($p['pros'] !== [] || $p['cons'] !== []): ?>
<section class="section">
    <div class="container grid grid-2">
        <div class="card"><h3>Advantages</h3><ul class="checks mt-0"><?php foreach ($p['pros'] as $x): ?><li><?= $v->icon('check', 18) ?><span><?= $code($x) ?></span></li><?php endforeach; ?></ul></div>
        <div class="card"><h3>Things to know</h3><ul class="checks mt-0"><?php foreach ($p['cons'] as $x): ?><li><?= $v->icon('info', 18) ?><span><?= $code($x) ?></span></li><?php endforeach; ?></ul></div>
    </div>
</section>
<?php endif; ?>
<?php if ($p['faq'] !== []): ?>
<section class="section section-soft">
    <div class="container narrow">
        <div class="section-head"><span class="eyebrow">Questions</span><h2>Frequently asked questions</h2></div>
        <div class="faq">
            <?php foreach ($p['faq'] as [$q, $a]): ?>
                <details><summary><?= e($q) ?></summary><p><?= $code($a) ?></p></details>
            <?php endforeach; ?>
        </div>
        <p class="muted">More answers: <a href="/resources/community">Questions and answers</a>.</p>
    </div>
</section>
<script type="application/ld+json"><?= json_encode(['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => array_map(static fn (array $f): array => ['@type' => 'Question', 'name' => $f[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $f[1]]], $p['faq'])], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
<?php endif; ?>
<?php if ($p['related'] !== []): ?>
<section class="section">
    <div class="container">
        <span class="eyebrow"><?= e($p['related_title']) ?></span>
        <div class="grid grid-3 mt-2">
            <?php foreach ($p['related'] as $r): ?>
                <a class="card card-link" href="<?= e($r['href']) ?>"><?php if (!empty($r['slug']) && $v->catalogIcon((string) $r['kind'], (string) $r['slug']) !== null): ?><?= $v->partial('partials/service-mark', ['svc' => $r, 'kind' => $r['kind'], 'size' => 44]) ?><?php else: ?><div class="card-icon"><?= $v->icon($r['icon']) ?></div><?php endif; ?><h3><?= e($r['name']) ?></h3><p class="muted"><?= e($r['tagline']) ?></p></a>
            <?php endforeach; ?>
        </div>
        <?php if ($p['notes'] !== ''): ?><p class="muted mt-2 mb-0"><?= e($p['notes']) ?></p><?php endif; ?>
    </div>
</section>
<?php endif; ?>
<section class="section">
    <div class="container"><div class="cta-band"><h2><?= e($p['cta_title']) ?></h2><p><?= e($p['cta_text']) ?></p><a class="btn btn-primary btn-lg" href="/get-started">Install NimVor</a></div></div>
</section>
