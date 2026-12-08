<?php
/**
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $site
 * @var array<string, mixed> $s
 */

use NimVor\Services\SitemapService as S;

$id = (int) $site['id'];
$old ??= [];
$errors ??= [];
$val = static fn (string $k, mixed $d): mixed => $errors !== [] ? ($old[$k] ?? $d) : $d;
$on = static fn (string $k): bool => $errors !== [] ? !empty($old[$k]) : !empty($s[$k]);
$err = static fn (string $k): string => isset($errors[$k]) ? '<div class="invalid-feedback d-block">' . e((string) $errors[$k]) . '</div>' : '';
$scheme = !empty($site['https']) ? 'https://' : 'http://';
$url = $scheme . $site['domain'] . '/sitemap.xml';
?>
<?= $this->partial('sites/header', ['site' => $site, 'tab' => 'sitemap']) ?>

<p class="small text-body-secondary">A sitemap lists the pages of <strong><?= e($site['domain']) ?></strong> so search engines find them. NimVor builds it <strong>from the website's files</strong> (instant, nothing visits the website: traffic limits, country rules and the firewall cannot block it), or <strong>by visiting its pages</strong> from this server for websites whose pages a script makes (WordPress and most frameworks have no file per page). A discovery stays on this machine, goes one page at a time with a pause, and waits out a traffic limit instead of failing.</p>

<div class="row g-3">
    <div class="col-lg-5">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 m-0"><i class="bi bi-diagram-2 me-1"></i>Generate</h2></div>
            <div class="card-body">
                <?php if ($s['last_status'] === 'running'): ?>
                    <p class="mb-2"><span class="nim-state is-warn">Visiting the pages…</span> <span class="small text-body-secondary ms-1">started <?= e(str_replace('T', ' ', substr((string) $s['last_run_at'], 0, 16))) ?> UTC</span></p>
                    <p class="small mb-3">The server is opening the website's pages one by one. <a href="<?= e($this->url('jobs.show', ['id' => $s['last_job']])) ?>">Follow the progress</a>, then <a href="<?= e($this->url('sites.sitemap', ['id' => $id])) ?>">reload this page</a> for the result.</p>
                <?php elseif ($s['last_run_at'] !== null): ?>
                    <p class="mb-2">
                        <span class="nim-state <?= $s['last_status'] === 'ok' ? 'is-ok' : 'is-error' ?>"><?= $s['last_status'] === 'ok' ? 'Up to date' : 'Last run failed' ?></span>
                        <span class="small text-body-secondary ms-1"><?= e(str_replace('T', ' ', substr((string) $s['last_run_at'], 0, 16))) ?> UTC</span>
                    </p>
                    <p class="small mb-2"><?= e($s['last_message']) ?></p>
                    <?php if ($s['last_status'] === 'ok'): ?>
                        <p class="small mb-3">Your sitemap: <a href="<?= e($url) ?>" target="_blank" rel="noopener noreferrer" class="font-monospace text-break"><?= e($url) ?></a><?php if (count($s['last_files']) > 1): ?> <span class="text-body-secondary">(an index of <?= count($s['last_files']) - 1 ?> files, because there are more than 50,000 pages)</span><?php endif; ?></p>
                    <?php endif; ?>
                <?php else: ?>
                    <p class="small text-body-secondary mb-3">No sitemap has been generated yet.</p>
                <?php endif; ?>
                <form method="post" action="<?= e($this->url('sites.sitemap.generate', ['id' => $id])) ?>" data-nim-busy>
                    <?= $this->csrfField() ?>
                    <button class="btn btn-primary" type="submit"<?= $s['last_status'] === 'running' ? ' disabled' : '' ?>><i class="bi bi-arrow-repeat me-1"></i><?= $s['mode'] === 'discover' ? 'Discover and generate now' : 'Generate now' ?></button>
                </form>
                <p class="small text-body-secondary mt-3 mb-0">Pages left out: those with <code>noindex</code>, those <code>robots.txt</code> disallows, hidden folders and system folders (<code>wp-admin</code>, <code>wp-includes</code>, <code>vendor</code>, <code>node_modules</code> and similar), and the folders you list.</p>
            </div>
        </div>
    </div>
    <div class="col-lg-7">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 m-0"><i class="bi bi-sliders me-1"></i>Automatic generation and options</h2></div>
            <div class="card-body">
                <form method="post" action="<?= e($this->url('sites.sitemap.save', ['id' => $id])) ?>" data-nim-busy novalidate>
                    <?= $this->csrfField() ?>
                    <fieldset class="mb-3">
                        <legend class="form-label fs-6">How the list is built</legend>
                        <?php foreach (S::MODES as $k => [$label, $help]): ?>
                            <div class="form-check mb-1">
                                <input class="form-check-input" type="radio" name="mode" id="sm-mode-<?= e($k) ?>" value="<?= e($k) ?>"<?= (string) $val('mode', $s['mode']) === $k ? ' checked' : '' ?>>
                                <label class="form-check-label" for="sm-mode-<?= e($k) ?>"><strong><?= e($label) ?></strong><span class="d-block small text-body-secondary"><?= e($help) ?></span></label>
                            </div>
                        <?php endforeach; ?>
                        <?= $err('mode') ?>
                    </fieldset>
                    <div class="mb-3">
                        <label class="form-label" for="sm-max">Most pages to visit (discovery)</label>
                        <input class="form-control w-auto<?= isset($errors['max_pages']) ? ' is-invalid' : '' ?>" type="number" id="sm-max" name="max_pages" min="100" max="<?= S::MAX_PAGES ?>" value="<?= (int) $val('max_pages', $s['max_pages']) ?>">
                        <?= $err('max_pages') ?>
                    </div>
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" role="switch" id="sm-auto" name="auto" value="1"<?= $on('auto') ? ' checked' : '' ?>>
                        <label class="form-check-label" for="sm-auto">Generate the sitemap automatically</label>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="sm-freq">How often</label>
                        <select class="form-select" id="sm-freq" name="frequency">
                            <?php foreach (S::FREQUENCIES as $k => [$label]): ?>
                                <option value="<?= e($k) ?>"<?= (string) $val('frequency', $s['frequency']) === $k ? ' selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?= $err('frequency') ?>
                    </div>
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" role="switch" id="sm-php" name="include_php" value="1"<?= $on('include_php') ? ' checked' : '' ?>>
                        <label class="form-check-label" for="sm-php">List PHP scripts as pages</label><?= $this->hint('Off: only .html pages and folders with an index file are listed. Turn it on if your pages are separate .php files (for example about.php).', 'List PHP scripts as pages') ?>
                    </div>
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" role="switch" id="sm-robots" name="update_robots" value="1"<?= $on('update_robots') ? ' checked' : '' ?>>
                        <label class="form-check-label" for="sm-robots">Tell search engines where it is</label><?= $this->hint('Adds a Sitemap line to robots.txt (created if you have none). Nothing else in robots.txt is changed.', 'Tell search engines where it is') ?>
                    </div>
                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" role="switch" id="sm-foreign" name="replace_foreign" value="1"<?= $on('replace_foreign') ? ' checked' : '' ?>>
                        <label class="form-check-label" for="sm-foreign">Replace a sitemap.xml that NimVor did not create</label><?= $this->hint('Off keeps a sitemap made by a plugin or by hand, and generating then reports it instead of replacing it.', 'Replace a sitemap.xml') ?>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="sm-ex">Leave out (one address start per line)</label>
                        <textarea class="form-control font-monospace<?= isset($errors['exclude']) ? ' is-invalid' : '' ?>" id="sm-ex" name="exclude" rows="3" placeholder="/private/&#10;/drafts/" spellcheck="false"><?= e((string) $val('exclude', $s['exclude'])) ?></textarea>
                        <?= $err('exclude') ?>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="sm-extra">Add addresses that are not files (one per line)</label>
                        <textarea class="form-control font-monospace<?= isset($errors['extra']) ? ' is-invalid' : '' ?>" id="sm-extra" name="extra" rows="3" placeholder="/shop/offers&#10;/blog/latest" spellcheck="false"><?= e((string) $val('extra', $s['extra'])) ?></textarea>
                        <div class="form-text">For pages a script creates, such as a shop or a blog. Up to <?= S::MAX_LIST ?> lines each.</div>
                        <?= $err('extra') ?>
                    </div>
                    <button class="btn btn-outline-primary" type="submit"><i class="bi bi-check-lg me-1"></i>Save</button>
                </form>
            </div>
        </div>
    </div>
</div>
