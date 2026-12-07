<?php
/** @var \NimVorSite\Core\View $v */
/** @var array<string, mixed> $p */
/** @var array<string, mixed> $service */
$v->layout('layouts/site');
$v->set('title', $service['name'] . ' with NimVor');
$v->set('description', $service['tagline'] . ' ' . $service['overview']);
?>
<?= $v->partial('partials/product-page', ['p' => $p]) ?>
