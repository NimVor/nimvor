<?php
/**
 * A service's logo (where its licence allows one) or the site's own icon.
 * @var \NimVorSite\Core\View $v
 * @var array<string, mixed> $svc
 * @var int $size
 */
$size = $size ?? 40;
?>
<?php if (!empty($svc['logo'])): ?>
    <img class="svc-logo" src="<?= e($v->asset('img/services/' . $svc['logo'] . '.png')) ?>" width="<?= (int) $size ?>" height="<?= (int) $size ?>" alt="" loading="lazy">
<?php else: ?>
    <span class="svc-icon"><?= $v->icon((string) $svc['icon'], (int) round($size * .6)) ?></span>
<?php endif; ?>
