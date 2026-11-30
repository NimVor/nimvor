<?php
/**
 * The three views of website resource usage.
 *
 * @var \NimVor\View\View $this
 * @var string $active ranking, live or faults
 */
$tabs = ['ranking' => ['resources', 'Ranking'], 'live' => ['resources.live', 'Current usage'], 'faults' => ['resources.faults', 'Faults']];
?>
<ul class="nav nav-tabs mb-3">
    <?php foreach ($tabs as $key => [$route, $label]): ?>
        <li class="nav-item"><a class="nav-link<?= $active === $key ? ' active' : '' ?>" href="<?= e($this->url($route)) ?>"<?= $active === $key ? ' aria-current="page"' : '' ?>><?= e($label) ?></a></li>
    <?php endforeach; ?>
</ul>
