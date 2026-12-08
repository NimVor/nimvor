<?php
/**
 * The questions and answers knowledge base (see Services\Qa and public/assets/js/qa.js).
 * @var \NimVorSite\Core\View $v
 * @var list<array<string, mixed>> $categories
 * @var list<array<string, mixed>> $popular
 */
$v->layout('layouts/site');
$v->set('title', 'Questions and answers: install, configure and fix NimVor');
$v->set('script', 'js/qa.js');
$total = 0;
$faq = [];
foreach ($categories as $c) {
    foreach ($c['items'] as $i) {
        $total++;
        if ($i['check'] === '') { // only answers that were checked against the code are offered as structured data
            $faq[] = ['@type' => 'Question', 'name' => $i['q'], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $i['text']]];
        }
    }
}
$v->set('description', $total . ' answers about installing NimVor, Nginx and Apache, PHP, SSL, email (SPF, DKIM, DMARC), databases, firewall, backups, migration and troubleshooting, checked against the source code.');
$gh = 'https://github.com/NimVor/nimvor';
?>
<?= $v->partial('partials/page-head', ['title' => 'Questions and answers', 'intro' => $total . ' answers about installing, running, securing and fixing NimVor: commands, file locations and steps, checked against the source.', 'crumbs' => [['Resources', '/resources'], ['Questions and answers', '']]]) ?>
<section class="section qa-top" data-qa>
    <div class="container">
        <form class="qa-search" role="search" action="/resources/community" method="get" data-qa-form>
            <label class="sr-only" for="qa-q">Search the questions and answers</label>
            <span class="qa-search-icon" aria-hidden="true"><?= $v->icon('search', 22) ?></span>
            <input id="qa-q" class="qa-input" name="q" type="search" placeholder="Search questions and commands" autocomplete="off" spellcheck="false" aria-controls="qa-results" data-qa-input>
            <button class="qa-clear" type="button" aria-label="Clear the search" hidden data-qa-clear>&times;</button>
            <kbd class="qa-key" aria-hidden="true">/</kbd>
        </form>
        <p class="qa-status muted" id="qa-status" role="status" aria-live="polite" data-qa-status><?= $total ?> answers in <?= count($categories) ?> categories</p>
        <noscript><p class="muted">Search, filtering and voting need JavaScript. Every answer is listed below.</p></noscript>

        <?php if ($popular !== []): ?>
            <div class="qa-popular" data-qa-popular>
                <h2 class="qa-h-small">Popular questions</h2>
                <ul class="qa-pop-grid">
                    <?php foreach ($popular as $p): ?>
                        <li><a class="qa-pop" href="#<?= e((string) $p['id']) ?>" data-qa-jump="<?= e((string) $p['id']) ?>"><span class="qa-pop-cat"><?= e((string) $p['category']) ?></span><span class="qa-pop-q"><?= e((string) $p['q']) ?></span></a></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>
    </div>
</section>
<section class="section qa-body-section" data-qa-root>
    <div class="container qa-layout">
        <nav class="qa-nav" aria-label="Question categories">
            <h2 class="qa-h-small">Categories</h2>
            <ul>
                <li><a href="#qa-all" class="is-on" aria-current="true" data-qa-cat="">All categories <span class="qa-count" data-qa-count="all"><?= $total ?></span></a></li>
                <?php foreach ($categories as $c): if ($c['items'] === []) { continue; } ?>
                    <li><a href="#<?= e((string) $c['slug']) ?>" data-qa-cat="<?= e((string) $c['slug']) ?>"><?= $v->icon((string) $c['icon'], 16) ?><span><?= e((string) $c['title']) ?></span> <span class="qa-count" data-qa-count="<?= e((string) $c['slug']) ?>"><?= count($c['items']) ?></span></a></li>
                <?php endforeach; ?>
            </ul>
        </nav>
        <div class="qa-main" id="qa-results">
            <span id="qa-all"></span>
            <p class="qa-empty" data-qa-empty hidden>No answer matches. Try another word, remove a filter, or <a href="/support/contact">ask us</a>.</p>
            <?php foreach ($categories as $c): if ($c['items'] === []) { continue; } ?>
                <section class="qa-block" id="<?= e((string) $c['slug']) ?>" data-qa-block="<?= e((string) $c['slug']) ?>" aria-labelledby="h-<?= e((string) $c['slug']) ?>">
                    <?php foreach ($c['aliases'] as $alias): ?><span id="<?= e((string) $alias) ?>" class="qa-alias"></span><?php endforeach; ?>
                    <header class="qa-block-head">
                        <span class="qa-block-icon"><?= $v->icon((string) $c['icon'], 22) ?></span>
                        <div><h2 id="h-<?= e((string) $c['slug']) ?>"><?= e((string) $c['title']) ?></h2><p class="muted"><?= e((string) $c['summary']) ?></p></div>
                    </header>
                    <div class="qa-list">
                        <?php foreach ($c['items'] as $i): ?>
                            <article class="qa-item" id="<?= e((string) $i['id']) ?>" data-qa-item data-keywords="<?= e((string) $i['keywords']) ?>" data-cat-title="<?= e((string) $c['title']) ?>">
                                <details>
                                    <summary><span class="qa-sum"><span class="qa-cat-tag"><?= e((string) $c['title']) ?></span><h3 class="qa-q"><?= e((string) $i['q']) ?></h3></span><span class="qa-chev" aria-hidden="true"></span></summary>
                                    <div class="qa-panel">
                                        <p class="qa-snippet" hidden data-qa-snippet></p>
                                        <div class="qa-answer prose"><?= $i['html'] ?></div>
                                        <?php if ($i['since'] !== '' || $i['min'] !== '' || $i['os'] !== '' || $i['limits'] !== ''): ?>
                                            <ul class="qa-meta" aria-label="Version and system notes">
                                                <?php if ($i['since'] !== ''): ?><li><span>Since</span> NimVor <?= e((string) $i['since']) ?></li><?php endif; ?>
                                                <?php if ($i['min'] !== ''): ?><li><span>Needs</span> NimVor <?= e((string) $i['min']) ?> or newer</li><?php endif; ?>
                                                <?php if ($i['os'] !== ''): ?><li><span>Systems</span> <?= e((string) $i['os']) ?></li><?php endif; ?>
                                                <?php if ($i['limits'] !== ''): ?><li class="is-limit"><span>Limitation</span> <?= e((string) $i['limits']) ?></li><?php endif; ?>
                                            </ul>
                                        <?php endif; ?>
                                        <?php if ($i['check'] !== ''): ?><p class="qa-check"><strong>Not fully checked:</strong> <?= e((string) $i['check']) ?></p><?php endif; ?>
                                        <?php if ($i['related'] !== []): ?>
                                            <p class="qa-related"><strong>Related</strong>
                                                <?php foreach ($i['related'] as [$label, $href]): ?><a href="<?= e((string) $href) ?>"><?= e((string) $label) ?></a><?php endforeach; ?>
                                            </p>
                                        <?php endif; ?>
                                        <div class="qa-foot">
                                            <div class="qa-vote" data-qa-vote="<?= e((string) $i['id']) ?>" hidden>
                                                <span class="qa-vote-q" id="vote-<?= e((string) $i['id']) ?>">Was this helpful?</span>
                                                <button type="button" class="qa-vote-btn" data-vote="1" aria-describedby="vote-<?= e((string) $i['id']) ?>">Yes</button>
                                                <button type="button" class="qa-vote-btn" data-vote="0" aria-describedby="vote-<?= e((string) $i['id']) ?>">No</button>
                                                <span class="qa-vote-msg" role="status" aria-live="polite"></span>
                                            </div>
                                            <a class="qa-link" href="#<?= e((string) $i['id']) ?>" data-qa-copy-link aria-label="Link to this answer">#</a>
                                        </div>
                                    </div>
                                </details>
                            </article>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<script type="application/ld+json"><?= json_encode(['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $faq], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
<section class="section section-soft" id="source">
    <div class="container">
        <div class="section-head"><span class="eyebrow">Still stuck?</span><h2>Community, source and help</h2></div>
        <div class="grid grid-3">
            <a class="card card-link" href="/support/contact"><div class="card-icon"><?= $v->icon('chat') ?></div><h3>Ask us</h3><p class="muted">Send a question or open a ticket. Include the NimVor version and what you expected.</p></a>
            <a class="card card-link" href="<?= e($gh) ?>" rel="noopener"><div class="card-icon"><?= $v->icon('git') ?></div><h3>Source code</h3><p class="muted">The panel (PHP), the agent (Go), the installer and the documentation, under the MIT licence.</p></a>
            <a class="card card-link" href="/resources/problems"><div class="card-icon"><?= $v->icon('bell') ?></div><h3>Known problems</h3><p class="muted">What has been reported and what is fixed, then open an issue on GitHub.</p></a>
            <a class="card card-link" href="/docs/contributing"><div class="card-icon"><?= $v->icon('code') ?></div><h3>Contribute</h3><p class="muted">Pull requests are welcome. Keep each change small, with a test, and describe how it is validated and rolled back.</p></a>
            <a class="card card-link" href="/docs/development"><div class="card-icon"><?= $v->icon('book') ?></div><h3>Developer guide</h3><p class="muted">How to build, test and run NimVor locally, and the rules every change follows.</p></a>
            <a class="card card-link" href="/docs/security-policy"><div class="card-icon"><?= $v->icon('shield') ?></div><h3>Security reports</h3><p class="muted">Do not open a public issue for a vulnerability. Read how to report it privately.</p></a>
        </div>
        <ul class="mt-2">
            <li>NimVor is original work. Do not copy code, interface or wording from other control panels.</li>
            <li>A new capability is a new named agent action, never a general way to run commands.</li>
            <li>Want help from the people who build NimVor? See <a href="/resources/build-services">Build services</a>. <a href="/docs/code-of-conduct">Code of conduct</a>.</li>
        </ul>
    </div>
</section>
