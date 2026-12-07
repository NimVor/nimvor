<?php
/** @var \NimVorSite\Core\View $v */
/** @var array<string, mixed> $p */
/** @var array<string, mixed> $app */
$v->layout('layouts/site');
$v->set('title', 'Install ' . $app['name'] . ' with NimVor');
$v->set('description', $app['about'] . ' Install it on a website from the NimVor application installer, reviewed first and owned by the site\'s user.');
?>
<?= $v->partial('partials/product-page', ['p' => $p]) ?>
