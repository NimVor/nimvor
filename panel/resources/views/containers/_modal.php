<?php
/**
 * A button that opens a window, and the window. The body is markup the caller built (already escaped).
 *
 * @var \NimVor\View\View $this
 * @var string $id
 * @var string $title
 * @var string $body
 * @var string $button text of the opening button
 * @var string|null $icon
 * @var string|null $style button style
 */
?>
<button type="button" class="btn btn-sm <?= e($style ?? 'btn-outline-primary') ?>" data-bs-toggle="modal" data-bs-target="#<?= e($id) ?>"><?php if (!empty($icon)): ?><i class="bi bi-<?= e($icon) ?> me-1" aria-hidden="true"></i><?php endif; ?><?= e($button) ?></button>
<div class="modal fade" id="<?= e($id) ?>" tabindex="-1" aria-labelledby="<?= e($id) ?>-title" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
        <div class="modal-header"><h2 class="modal-title h6" id="<?= e($id) ?>-title"><?= e($title) ?></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body text-start"><?= $body ?></div>
    </div></div>
</div>
