<?php
/**
 * The own icon of a service, application or add-on: a PNG tile in assets/img/<kind>/<slug>.png (the project's mark where its
 * licence allows one, otherwise the site's own tile), or the site's generic icon when there is none.
 * @var \NimVorSite\Core\View $v
 * @var array<string, mixed> $svc
 * @var int $size
 * @var string $kind services (default), apps or addons
 */
$size = $size ?? 40;
$src = $v->catalogIcon($kind ?? 'services', (string) ($svc['slug'] ?? ''));
?>
<?php if ($src !== null): ?>
    <img class="svc-logo" src="<?= e($src) ?>" width="<?= (int) $size ?>" height="<?= (int) $size ?>" alt="" loading="lazy" decoding="async">
<?php else: ?>
    <span class="svc-icon"><?= $v->icon((string) ($svc['icon'] ?? 'bolt'), (int) round($size * .6)) ?></span>
<?php endif; ?>
