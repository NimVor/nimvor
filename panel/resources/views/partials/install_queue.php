<?php
/**
 * The installation queue window (server administrators): the tasks waiting or running on the left, the output of the selected one on the right.
 * Opened from the count beside the logo and from the Packages page; filled by the script in nimvor.js.
 *
 * @var \NimVor\View\View $this
 * @var string $statusUrl
 * @var string $clearUrl
 */
?>
<div class="modal fade" id="nim-queue" tabindex="-1" aria-labelledby="nim-queue-title" aria-hidden="true" data-nim-queue-url="<?= e($statusUrl) ?>" data-nim-queue-clear="<?= e($clearUrl) ?>">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title h6" id="nim-queue-title"><i class="bi bi-hourglass-split me-1"></i>Installation queue</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="small text-body-secondary mb-2">Installs and updates run one after another. You can close this window; they continue on the server.</p>
                <div class="row g-3">
                    <div class="col-lg-4">
                        <div class="d-flex align-items-center mb-1">
                            <span class="fw-semibold small">Queue</span>
                            <button type="button" class="btn btn-link btn-sm p-0 ms-auto" data-nim-queue-clearbtn hidden>Clear finished</button>
                        </div>
                        <ul class="list-group mb-2 nim-pkg-items" data-nim-queue-items aria-label="Installation queue"></ul>
                        <p class="small text-body-secondary mb-0" data-nim-queue-empty>Nothing is waiting. Installs you start (components, PHP extensions, updates) appear here.</p>
                    </div>
                    <div class="col-lg-8">
                        <div class="small fw-semibold mb-1" data-nim-queue-logname>Output</div>
                        <pre class="nim-pre nim-joblog nim-pkg-out mb-0" data-nim-queue-log aria-live="polite">Select a task in the queue to see its output.</pre>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
