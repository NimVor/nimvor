<?php
/** @var \NimVorSite\Core\View $v */
/** @var array<string, list<array{0:string,1:string,2:string}>> $qa */
$v->layout('layouts/site');
$v->set('title', 'Questions and answers');
$v->set('description', 'Short, plain answers about installing NimVor, web servers, websites, databases, email, security, backups and troubleshooting, and where to find the source and the community.');
$gh = 'https://github.com/NimVor/nimvor';
$code = static fn (string $t): string => preg_replace('/`([^`]+)`/', '<code>$1</code>', e($t)) ?? e($t);
$total = array_sum(array_map('count', $qa));
$faq = [];
foreach ($qa as $rows) {
    foreach ($rows as $r) {
        $faq[] = ['@type' => 'Question', 'name' => $r[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $r[1]]];
    }
}
?>
<?= $v->partial('partials/page-head', ['title' => 'Questions and answers', 'intro' => $total . ' short answers about installing, running and securing NimVor, and where to get help.', 'crumbs' => [['Resources', '/resources'], ['Questions and answers', '']]]) ?>
<section class="section">
    <div class="container">
        <?= $v->partial('partials/filter-bar', ['label' => 'Search the answers', 'groups' => array_keys($qa)]) ?>
        <?php foreach ($qa as $topic => $rows): ?>
            <div class="qa-block filter-group" data-filter-group="<?= e($topic) ?>" id="<?= e(preg_replace('/[^a-z0-9]+/', '-', strtolower($topic)) ?? '') ?>">
                <h2><?= e($topic) ?></h2>
                <div class="faq">
                    <?php foreach ($rows as [$q, $a, $more]): ?>
                        <details data-filter-item data-name="<?= e(strtolower($q . ' ' . $a)) ?>">
                            <summary><?= e($q) ?></summary>
                            <p><?= $code($a) ?><?php if ($more !== ''): ?> <a href="<?= e($more) ?>">Read more</a><?php endif; ?></p>
                        </details>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
        <p class="muted" data-filter-empty hidden>No answer matches. Try another word, or <a href="/support/contact">ask us</a>.</p>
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
