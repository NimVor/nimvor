<?php
/**
 * A screenshot of the NimVor panel.
 * @var \NimVorSite\Core\View $v
 * @var string $shot the file name without panel- and .jpg
 * @var string $alt
 */
$captions = ['websites' => 'The Websites page', 'php' => 'The PHP page', 'security' => 'The Security page'];
?>
<figure class="shot">
    <img src="<?= e($v->asset('img/screens/panel-' . $shot . '.jpg')) ?>" width="1360" height="820" alt="<?= e($alt) ?>" loading="lazy">
    <figcaption><?= e($captions[$shot] ?? 'The panel') ?> in NimVor 2.13.0, on a read-only demonstration server. The names and figures shown belong to that demonstration.</figcaption>
</figure>
