<?php
/**
 * Page links and the page size of a container table.
 *
 * @var \NimVor\View\View $this
 * @var \NimVor\Support\TableView $t
 * @var string $route
 * @var array<string, string> $keep filters kept in the address
 * @var string $noun e.g. "images"
 */
if ($t->total <= min(\NimVor\Support\TableView::SIZES)) {
    return;
}
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3">
    <nav aria-label="Pages"><ul class="pagination pagination-sm mb-0">
        <li class="page-item<?= $t->page <= 1 ? ' disabled' : '' ?>"><a class="page-link" data-nim-nav-link href="<?= e($this->url($route, [], $t->query($keep, $t->page - 1))) ?>">Previous</a></li>
        <li class="page-item disabled"><span class="page-link">Page <?= $t->page ?> of <?= $t->pages ?> (<?= $t->total ?> <?= e($noun) ?>)</span></li>
        <li class="page-item<?= $t->page >= $t->pages ? ' disabled' : '' ?>"><a class="page-link" data-nim-nav-link href="<?= e($this->url($route, [], $t->query($keep, $t->page + 1))) ?>">Next</a></li>
    </ul></nav>
    <form method="get" action="<?= e($this->url($route)) ?>" class="d-flex align-items-center gap-2 small" data-nim-nav-form>
        <?php foreach (array_diff_key($t->query($keep, 1), ['per' => 1, 'page' => 1]) as $k => $v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e((string) $v) ?>"><?php endforeach; ?>
        <label class="nim-muted" for="per-page">Rows</label>
        <select class="form-select form-select-sm w-auto" id="per-page" name="per" data-nim-autosubmit><?php foreach (\NimVor\Support\TableView::SIZES as $n): ?><option value="<?= $n ?>"<?= $t->per === $n ? ' selected' : '' ?>><?= $n ?></option><?php endforeach; ?></select>
    </form>
</div>
