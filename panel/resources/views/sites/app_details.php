<?php
/**
 * The installer's details window for one application.
 *
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $site
 * @var string $app
 * @var array<string, mixed> $entry catalog row
 * @var array<string, mixed> $curated
 * @var ?string $logo
 * @var list<string> $shots
 * @var array{php_min: string, php_max: string, extensions: list<string>, disk_mb: int, license: string} $req
 * @var bool $canInstall
 * @var string $needs
 */
$id = (int) $site['id'];
$php = $req['php_min'] !== '' || $req['php_max'] !== ''
    ? trim(($req['php_min'] !== '' ? $req['php_min'] . ' or newer' : '') . ($req['php_max'] !== '' ? ($req['php_min'] !== '' ? ', up to ' : 'up to ') . $req['php_max'] : ''))
    : 'Any PHP version installed on this server';
$license = (string) ($curated['license'] ?? '') !== '' ? (string) $curated['license'] : $req['license'];
$cid = 'app-shots-' . $app;
?>
<div class="modal-header">
    <?php if ($logo !== null): ?><img class="nim-app-logo me-2" src="<?= e($this->asset($logo)) ?>" width="40" height="40" alt=""><?php endif; ?>
    <h2 class="modal-title h5" id="nim-app-modal-title"><?= e((string) $entry['name']) ?></h2>
    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<div class="modal-body">
    <?php if ($shots !== []): ?>
        <div id="<?= e($cid) ?>" class="carousel slide mb-3 nim-app-slider" data-bs-ride="false">
            <?php if (count($shots) > 1): ?>
                <div class="carousel-indicators">
                    <?php foreach ($shots as $i => $_): ?><button type="button" data-bs-target="#<?= e($cid) ?>" data-bs-slide-to="<?= (int) $i ?>"<?= $i === 0 ? ' class="active" aria-current="true"' : '' ?> aria-label="Screenshot <?= (int) $i + 1 ?>"></button><?php endforeach; ?>
                </div>
            <?php endif; ?>
            <div class="carousel-inner rounded border">
                <?php foreach ($shots as $i => $shot): ?>
                    <div class="carousel-item<?= $i === 0 ? ' active' : '' ?>"><img class="d-block w-100" src="<?= e(str_starts_with($shot, '/') ? $shot : $this->asset($shot)) ?>" alt="<?= e((string) $entry['name']) ?> screenshot <?= (int) $i + 1 ?>" loading="lazy"></div>
                <?php endforeach; ?>
            </div>
            <?php if (count($shots) > 1): ?>
                <button class="carousel-control-prev" type="button" data-bs-target="#<?= e($cid) ?>" data-bs-slide="prev"><span class="carousel-control-prev-icon" aria-hidden="true"></span><span class="visually-hidden">Previous</span></button>
                <button class="carousel-control-next" type="button" data-bs-target="#<?= e($cid) ?>" data-bs-slide="next"><span class="carousel-control-next-icon" aria-hidden="true"></span><span class="visually-hidden">Next</span></button>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="nim-app-hero mb-3"><?php if ($logo !== null): ?><img src="<?= e($this->asset($logo)) ?>" width="96" height="96" alt=""><?php else: ?><i class="bi <?= e((string) $entry['icon']) ?>" aria-hidden="true"></i><?php endif; ?></div>
    <?php endif; ?>

    <p><?= e((string) $entry['description']) ?></p>

    <dl class="row small mb-3">
        <?php if (!empty($curated['author'])): ?><dt class="col-sm-4">Author</dt><dd class="col-sm-8"><?= e((string) $curated['author']) ?></dd><?php endif; ?>
        <?php if (!empty($curated['site']) && preg_match('#^https://#', (string) $curated['site']) === 1): ?><dt class="col-sm-4">Website</dt><dd class="col-sm-8"><a href="<?= e((string) $curated['site']) ?>" target="_blank" rel="noopener noreferrer"><?= e((string) preg_replace('#^https://#', '', rtrim((string) $curated['site'], '/'))) ?></a></dd><?php endif; ?>
        <dt class="col-sm-4">PHP versions</dt><dd class="col-sm-8"><?= e($php) ?></dd>
        <?php if ($req['extensions'] !== []): ?><dt class="col-sm-4">PHP extensions</dt><dd class="col-sm-8"><?= e(implode(', ', $req['extensions'])) ?></dd><?php endif; ?>
        <dt class="col-sm-4">Space required</dt><dd class="col-sm-8"><?= (int) $req['disk_mb'] ?> MB free</dd>
        <?php if (!empty($curated['since'])): ?><dt class="col-sm-4">First released</dt><dd class="col-sm-8"><?= e((string) $curated['since']) ?></dd><?php endif; ?>
        <?php if ($license !== ''): ?><dt class="col-sm-4">Licence</dt><dd class="col-sm-8"><?= e($license) ?></dd><?php endif; ?>
    </dl>

    <?php if (!empty($curated['features'])): ?>
        <h3 class="h6">Features</h3>
        <ul class="small mb-0"><?php foreach ((array) $curated['features'] as $f): ?><li><?= e((string) $f) ?></li><?php endforeach; ?></ul>
    <?php endif; ?>
    <?php if (!$canInstall): ?><div class="alert alert-warning small mt-3 mb-0">This website cannot take it: it needs <?= e($needs) ?>.</div><?php endif; ?>
</div>
<div class="modal-footer">
    <button type="button" class="btn btn-outline-secondary" data-app-plan="<?= e($this->url('sites.apps.plan_modal', ['id' => $id, 'app' => $app])) ?>"><i class="bi bi-list-check me-1"></i>Review what it will do</button>
    <button type="button" class="btn btn-primary" data-app-install="<?= e($app) ?>"<?= $canInstall ? '' : ' disabled' ?>><i class="bi bi-download me-1"></i>Install</button>
</div>
