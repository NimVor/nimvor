<?php
/**
 * The "Check for updates" window of the top bar: is NimVor up to date, or is a newer version out; an administrator can start the update from
 * here. Its footer opens the feedback form and the change log. Filled by the script from the update status address.
 *
 * @var \NimVor\View\View $this
 * @var string $statusUrl
 * @var string $startUrl
 * @var bool $canUpdate
 * @var string $undoUrl
 */
?>
<div class="modal fade" id="nim-update" tabindex="-1" aria-labelledby="nim-update-title" aria-hidden="true" data-nim-updm-modal data-status-url="<?= e($statusUrl) ?>" data-start-url="<?= e($startUrl) ?>" data-undo-url="<?= e($undoUrl ?? '') ?>" data-can-update="<?= $canUpdate ? '1' : '0' ?>">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title h5" id="nim-update-title"><i class="bi bi-cloud-arrow-down me-1" aria-hidden="true"></i>Check for updates</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body text-center py-4">
                <div class="nim-update-icon mx-auto mb-3" data-nim-updm-icon aria-hidden="true"><span class="spinner-border"></span></div>
                <h3 class="h5 mb-1" data-nim-updm-title>Checking for updates…</h3>
                <p class="text-body-secondary mb-3" data-nim-updm-sub></p>
                <div class="nim-update-versions d-none" data-nim-updm-versions>
                    <div><span class="small text-body-secondary d-block">Installed</span><code data-nim-updm-from></code></div>
                    <i class="bi bi-arrow-right fs-4 text-body-secondary" aria-hidden="true"></i>
                    <div><span class="small text-body-secondary d-block">Newest</span><code data-nim-updm-to></code></div>
                </div>
                <div class="alert alert-warning small text-start d-none mt-3" data-nim-updm-warn>The panel restarts during the update; websites keep running. The window follows its progress. Start the update?</div>
                <div class="alert alert-danger small text-start d-none mt-3" data-nim-updm-undo-warn>This puts back NimVor as it was before the last update (<span data-nim-updm-undo-what></span>): its files, settings and the panel's database. <strong>Changes made in the panel since then are lost from the panel</strong> (what was already done on the server stays). The panel restarts. Go back?</div>
                <pre class="nim-db-create small text-start nim-update-log d-none mt-3 mb-0" data-nim-updm-log aria-live="polite"></pre>
                <p class="small text-body-secondary mt-3 mb-0 d-none" data-nim-updm-hint></p>
                <div class="d-flex flex-wrap justify-content-center gap-2 mt-3">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-nim-updm-recheck><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>Check again</button>
                    <?php if ($canUpdate): ?>
                        <button type="button" class="btn btn-primary btn-sm d-none" data-nim-updm-start><i class="bi bi-cloud-arrow-down me-1" aria-hidden="true"></i>Update now</button>
                        <button type="button" class="btn btn-warning btn-sm d-none" data-nim-updm-confirm><i class="bi bi-check2 me-1" aria-hidden="true"></i>Yes, update now</button>
                        <button type="button" class="btn btn-outline-danger btn-sm d-none" data-nim-updm-undo><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Undo last update</button>
                        <button type="button" class="btn btn-danger btn-sm d-none" data-nim-updm-undo-confirm><i class="bi bi-check2 me-1" aria-hidden="true"></i>Yes, go back</button>
                    <?php endif; ?>
                    <button type="button" class="btn btn-success btn-sm d-none" data-nim-updm-reload><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>Reload the page</button>
                </div>
            </div>
            <div class="modal-footer justify-content-between">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-nim-modal-switch="#nim-feedback"><i class="bi bi-chat-square-text me-1" aria-hidden="true"></i>Submit feedback</button>
                <button type="button" class="btn btn-outline-secondary btn-sm" data-nim-modal-switch="#nim-changelog"><i class="bi bi-journal-text me-1" aria-hidden="true"></i>View change logs</button>
            </div>
        </div>
    </div>
</div>
