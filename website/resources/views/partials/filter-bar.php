<?php
/**
 * A search box and category chips that narrow the tiles below them (site.js, data-filter).
 * @var string $label
 * @var list<string> $groups
 */
?>
<div class="filter-bar" data-filter>
    <label class="sr-only" for="filter-q"><?= e($label) ?></label>
    <input id="filter-q" class="filter-q" type="search" placeholder="<?= e($label) ?>…" autocomplete="off" data-filter-input>
    <div class="chips" role="group" aria-label="Category">
        <button type="button" class="chip is-on" data-filter-chip="">All</button>
        <?php foreach ($groups as $g): ?><button type="button" class="chip" data-filter-chip="<?= e($g) ?>"><?= e($g) ?></button><?php endforeach; ?>
    </div>
</div>
