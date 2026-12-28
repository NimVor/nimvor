<?php
/**
 * A column heading that sorts the table.
 *
 * @var \NimVor\View\View $this
 * @var \NimVor\Support\TableView $t
 * @var string $route
 * @var array<string, string> $keep filters kept in the address
 * @var string $key
 * @var string $label
 */
$on = $t->sort === $key;
?>
<th<?= $on ? ' aria-sort="' . ($t->dir === 'asc' ? 'ascending' : 'descending') . '"' : '' ?>><a class="text-reset text-decoration-none" data-nim-nav-link href="<?= e($this->url($route, [], $t->query($keep, null, $key))) ?>"><?= e($label) ?><?php if ($on): ?> <i class="bi bi-caret-<?= $t->dir === 'asc' ? 'up' : 'down' ?>-fill small" aria-hidden="true"></i><?php endif; ?></a></th>
