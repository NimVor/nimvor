<?php
/**
 * The window that chooses an image: downloaded ones and the registry's (administrators).
 *
 * @var \NimVor\View\View $this
 * @var string $target id of the field the chosen image goes into
 * @var string $runtimeField id of the form's runtime selector, or ''
 * @var string $runtime runtime when there is no selector
 */
if (!$this->routeAllowed('containers.images.lookup')) {
    return;
}
?>
<div class="modal fade" id="nim-image-picker" tabindex="-1" aria-labelledby="nim-image-picker-title" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content" data-nim-image-picker data-target="<?= e($target) ?>" data-runtime-field="<?= e($runtimeField) ?>" data-runtime="<?= e($runtime) ?>" data-lookup="<?= e($this->url('containers.images.lookup')) ?>" data-pull="<?= e($this->url('containers.images.pull')) ?>">
        <div class="modal-header"><h2 class="modal-title h5" id="nim-image-picker-title">Choose an image</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body">
            <div class="row g-2 mb-2">
                <div class="col-sm-7"><input class="form-control form-control-sm" type="search" data-picker-term placeholder="Search, e.g. wordpress" aria-label="Search images"></div>
                <div class="col-sm-3"><input class="form-control form-control-sm font-monospace" data-picker-tag placeholder="tag, e.g. 1.27" aria-label="Tag to use"></div>
                <div class="col-sm-2 d-grid"><button type="button" class="btn btn-sm btn-primary" data-picker-search>Search</button></div>
            </div>
            <p class="small nim-muted mb-2" data-picker-state role="status"></p>
            <h3 class="h6">On this server</h3><ul class="list-group mb-3" data-picker-local></ul>
            <h3 class="h6">Docker Hub</h3><ul class="list-group" data-picker-results></ul>
            <p class="small nim-muted mt-2 mb-0">Type a word to search. Anyone can publish an image: prefer official ones. Images that need a login are not supported.</p>
        </div>
    </div></div>
</div>
