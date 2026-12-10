<?php
/**
 * @var \NimVor\View\View $this
 * @var array{state: string, plugins: list<array<string, mixed>>, message: string} $catalog
 * @var array<string, string> $installed name => installed version
 * @var int $keys
 */
?>
<?php $this->start(); ?>Plugin store<?php $this->end('title'); ?>
<?php $this->start(); ?>Plugins signed by a publisher this server trusts<?php $this->end('subtitle'); ?>
<?php $this->start(); ?><a class="btn btn-sm btn-outline-secondary" href="<?= e($this->url('plugins.store')) ?>?refresh=1"><i class="bi bi-arrow-repeat me-1"></i>Refresh</a> <a class="btn btn-sm btn-outline-secondary" href="<?= e($this->url('plugins')) ?>">Installed plugins</a><?php $this->end('actions'); ?>
<div class="alert alert-warning small"><i class="bi bi-shield-exclamation me-1"></i>A plugin is PHP code that runs inside the panel with the same power as an administrator. Every plugin here comes from a catalog signed by one of <?= (int) $keys ?> publisher key<?= $keys === 1 ? '' : 's' ?> this server trusts, and its file is checked against the catalog's checksum before and after download. An installed plugin stays <strong>off</strong> until you enable it on the Plugins page: read what it does and who made it first.</div>
<?php if ($catalog['state'] !== 'ok'): ?>
    <div class="alert alert-<?= in_array($catalog['state'], ['closed', 'empty'], true) ? 'secondary' : 'danger' ?>"><?= e($catalog['message']) ?></div>
<?php elseif ($catalog['plugins'] === []): ?>
    <div class="card"><div class="card-body text-body-secondary">The catalog has no plugins yet.</div></div>
<?php else: ?>
    <div class="row g-3">
        <?php foreach ($catalog['plugins'] as $p):
            $have = $installed[$p['name']] ?? null;
            $newer = $have !== null && version_compare($p['version'], $have, '>');
            ?>
            <div class="col-md-6 col-xl-4">
                <div class="card h-100">
                    <div class="card-body">
                        <div class="fw-semibold"><?= e($p['title']) ?> <span class="small text-body-secondary"><?= e($p['version']) ?></span></div>
                        <div class="small mb-2"><?= e($p['description']) ?></div>
                        <div class="small text-body-secondary"><code><?= e($p['name']) ?></code><?= $p['author'] !== '' ? ' · ' . e($p['author']) : '' ?><?= $p['license'] !== '' ? ' · ' . e($p['license']) : '' ?> · <?= e(format_bytes((int) $p['size'])) ?></div>
                        <?php if ($p['homepage'] !== ''): ?><div class="small"><a href="<?= e($p['homepage']) ?>" target="_blank" rel="noopener noreferrer">Read its code and notes</a></div><?php endif; ?>
                        <?php if ($p['min_nimvor'] !== ''): ?><div class="small text-body-secondary">Needs NimVor <?= e($p['min_nimvor']) ?> or newer</div><?php endif; ?>
                    </div>
                    <div class="card-footer d-flex align-items-center gap-2">
                        <?php if ($have === null || $newer): ?>
                            <form method="post" action="<?= e($this->url('plugins.store.install', ['name' => $p['name']])) ?>" data-nim-busy data-nim-confirm="<?= $newer ? 'Update' : 'Install' ?> <?= e($p['title']) ?> <?= e($p['version']) ?>? It is PHP code that will run inside the panel once you enable it.">
                                <?= $this->csrfField() ?><button class="btn btn-sm btn-primary"><?= $newer ? 'Update from ' . e($have) : 'Install' ?></button>
                            </form>
                        <?php else: ?>
                            <span class="small text-success"><i class="bi bi-check-circle me-1"></i>Installed (<?= e($have) ?>)</span>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
