<?php
/**
 * @var \NimVor\View\View $this
 * @var array{state: string, plugins: list<array<string, mixed>>, message: string} $catalog
 * @var list<array<string, mixed>> $cards the catalog's plugins with what is known about each on this server
 * @var int $keys
 * @var string $open the plugin whose details open at once
 */
use NimVor\Services\PluginCatalogService as Catalog;

$money = static fn (float $v): string => '$' . number_format($v, 2) . ' USD';
$payload = array_map(static fn (array $c): array => $c, $cards);
?>
<?php $this->start(); ?>Plugin store<?php $this->end('title'); ?>
<?php $this->start(); ?>Plugins signed by a publisher this server trusts<?php $this->end('subtitle'); ?>
<?php $this->start(); ?><a class="btn btn-sm btn-outline-secondary" href="<?= e($this->url('plugins.store')) ?>?refresh=1"><i class="bi bi-arrow-repeat me-1"></i>Refresh</a> <a class="btn btn-sm btn-outline-secondary" href="<?= e($this->url('plugins')) ?>">Installed plugins</a><?php $this->end('actions'); ?>
<?php $this->start(); ?><script src="<?= e($this->asset('assets/js/pluginstore.js')) ?>" defer></script><?php $this->end('scripts'); ?>
<?php if ($catalog['state'] !== 'ok'): ?>
    <div class="alert alert-<?= in_array($catalog['state'], ['closed', 'empty'], true) ? 'secondary' : 'danger' ?>"><?= e($catalog['message']) ?></div>
<?php elseif ($cards === []): ?>
    <div class="card"><div class="card-body text-body-secondary">The catalog has no plugins yet.</div></div>
<?php else: ?>
<div data-nim-store data-open="<?= e($open) ?>" data-plugins="<?= e((string) json_encode($payload, JSON_UNESCAPED_SLASHES)) ?>">
    <template data-nim-store-csrf><?= $this->csrfField() ?></template>

    <div class="nim-store-toolbar">
        <div class="nim-store-search">
            <i class="bi bi-search" aria-hidden="true"></i>
            <input type="search" class="form-control form-control-lg" placeholder="Search plugins by name, description, author or tag…" aria-label="Search plugins" autocomplete="off" data-store-search>
        </div>
        <div class="nim-store-filters">
            <select class="form-select" aria-label="Category" data-store-filter="category">
                <option value="">All categories</option>
                <?php foreach (Catalog::CATEGORIES as $slug => $label): if (!in_array($slug, array_column($cards, 'category'), true)) { continue; } ?>
                    <option value="<?= e($slug) ?>"><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <select class="form-select" aria-label="Price" data-store-filter="price">
                <option value="">Free and paid</option>
                <option value="free">Free</option>
                <option value="paid">Paid</option>
            </select>
            <select class="form-select" aria-label="Status" data-store-filter="status">
                <option value="">Any status</option>
                <option value="installed">Installed</option>
                <option value="update">Update available</option>
                <option value="available">Not installed</option>
            </select>
            <select class="form-select" aria-label="Sort by" data-store-sort>
                <option value="updated">Recently updated</option>
                <option value="name">Name A–Z</option>
                <option value="price-asc">Price: low to high</option>
                <option value="price-desc">Price: high to low</option>
            </select>
            <button type="button" class="btn btn-outline-secondary" data-store-reset hidden><i class="bi bi-x-circle me-1"></i>Clear</button>
        </div>
        <div class="small text-body-secondary" data-store-count aria-live="polite"><?= count($cards) ?> plugin<?= count($cards) === 1 ? '' : 's' ?></div>
    </div>

    <div class="nim-store-grid">
        <?php foreach ($cards as $p):
            $status = $p['update'] ? 'update' : ($p['installed'] !== null ? 'installed' : 'available');
            $search = mb_strtolower($p['title'] . ' ' . $p['name'] . ' ' . $p['description'] . ' ' . $p['author'] . ' ' . implode(' ', $p['tags']) . ' ' . $p['category_label']);
            ?>
            <article class="nim-plugin-card" data-store-card="<?= e($p['name']) ?>" data-search="<?= e($search) ?>" data-category="<?= e($p['category']) ?>" data-price="<?= e((string) $p['price_usd']) ?>" data-status="<?= e($status) ?>" data-updated="<?= e($p['updated']) ?>" data-title="<?= e(mb_strtolower($p['title'])) ?>">
                <?php if ($p['installed'] !== null): ?><span class="nim-ribbon" title="Installed (<?= e($p['installed']) ?>)"><span>Installed</span></span><?php endif; ?>
                <?php if ($p['price_usd'] > 0): ?><span class="nim-price-badge"><?= e($money((float) $p['price_usd'])) ?></span><?php elseif ($p['paid']): ?><span class="nim-price-badge">Licence</span><?php else: ?><span class="nim-price-badge is-free">Free</span><?php endif; ?>
                <div class="nim-plugin-icon nim-hue-<?= (int) (crc32($p['name']) % 12) ?>">
                    <?php if ($p['icon'] !== ''): ?><img src="<?= e($p['icon']) ?>" alt="" width="64" height="64" loading="lazy" referrerpolicy="no-referrer"><?php else: ?><span><?= e(mb_strtoupper(mb_substr($p['title'], 0, 1))) ?></span><?php endif; ?>
                </div>
                <h2 class="nim-plugin-title"><?= e($p['title']) ?> <small><?= e($p['version']) ?></small></h2>
                <p class="nim-plugin-desc"><?= e($p['description']) ?></p>
                <div class="nim-plugin-meta">
                    <?php if ($p['category_label'] !== ''): ?><span class="badge text-bg-light"><?= e($p['category_label']) ?></span><?php endif; ?>
                    <?php if ($p['update']): ?><span class="badge text-bg-warning">Update <?= e($p['version']) ?></span><?php endif; ?>
                    <?php if ($p['paid'] && $p['installed'] !== null && !$p['authenticated']): ?><span class="badge text-bg-info">Needs authentication</span><?php endif; ?>
                    <span class="text-body-secondary small"><?= e($p['author']) ?></span>
                </div>
                <div class="nim-plugin-hover"><button type="button" class="btn btn-primary" data-store-open="<?= e($p['name']) ?>"><i class="bi bi-eye me-1"></i>View details</button></div>
            </article>
        <?php endforeach; ?>
    </div>
    <div class="card d-none" data-store-empty><div class="card-body text-body-secondary text-center py-5"><i class="bi bi-search fs-2 d-block mb-2"></i>No plugin matches your search and filters.</div></div>

    <div class="modal fade" id="nim-store-modal" tabindex="-1" aria-labelledby="nim-store-title" aria-hidden="true" data-store-modal>
        <div class="modal-dialog modal-lg modal-dialog-scrollable modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header border-0 pb-0">
                    <div class="d-flex align-items-center gap-3 min-w-0">
                        <div class="nim-plugin-icon is-small" data-store-m-icon></div>
                        <div class="min-w-0"><h2 class="modal-title h5 mb-0" id="nim-store-title" data-store-m-title></h2><div class="small text-body-secondary" data-store-m-sub></div></div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="nim-store-slider" data-store-m-slider hidden></div>
                    <div class="d-flex flex-wrap gap-2 align-items-center mb-3" data-store-m-badges></div>
                    <p data-store-m-desc></p>
                    <div data-store-m-changelog></div>
                    <dl class="nim-store-facts" data-store-m-facts></dl>
                    <div data-store-m-auth></div>
                </div>
                <div class="modal-footer" data-store-m-actions></div>
            </div>
        </div>
    </div>
    <p class="small text-body-secondary mt-3"><i class="bi bi-shield-exclamation me-1"></i>A plugin is PHP code that runs inside the panel with the same power as an administrator. Every plugin here comes from a catalog signed by one of <?= (int) $keys ?> publisher key<?= $keys === 1 ? '' : 's' ?> this server trusts, and its file is checked against the catalog's checksum before and after download. An installed plugin stays <strong>off</strong> until you enable it on the Plugins page: read what it does and who made it first.</p>
</div>
<?php endif; ?>
