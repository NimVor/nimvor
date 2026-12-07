<?php
/** @var \NimVorSite\Core\View $v */
/** @var array<string, mixed> $p */
/** @var array<string, mixed> $feature */
$v->layout('layouts/site');
$v->set('title', $feature['title'] . ' feature');
$v->set('description', $feature['blurb'] . ' ' . ($feature['items'][0] ?? ''));
?>
<?= $v->partial('partials/product-page', ['p' => $p]) ?>
