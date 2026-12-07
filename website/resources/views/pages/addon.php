<?php
/** @var \NimVorSite\Core\View $v */
/** @var array<string, mixed> $p */
/** @var array<string, mixed> $addon */
$v->layout('layouts/site');
$v->set('title', $addon['name'] . ' add-on for NimVor');
$v->set('description', $addon['tagline'] . ' ' . $addon['overview']);
?>
<?= $v->partial('partials/product-page', ['p' => $p]) ?>
