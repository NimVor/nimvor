<?php
/**
 * A log that can follow itself: the last lines, a filter, live following, and a download.
 *
 * @var \NimVor\View\View $this
 * @var string $url JSON endpoint that answers with {data: {log}}
 * @var string $download the same log as a file
 * @var string $log the lines to start with
 * @var list<string> $services the services to choose from (Compose), empty for a single container
 */
$services = $services ?? [];
?>
<div class="nim-panel p-3 mb-3" data-nim-livelog data-url="<?= e($url) ?>" data-download="<?= e($download) ?>">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
        <div class="fw-semibold"><i class="bi bi-terminal me-1" aria-hidden="true"></i>Log</div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <?php if ($services !== []): ?><select class="form-select form-select-sm w-auto" data-nim-livelog-service aria-label="Service"><option value="">All services</option><?php foreach ($services as $s): ?><option><?= e($s) ?></option><?php endforeach; ?></select><?php endif; ?>
            <input class="form-control form-control-sm w-auto" type="search" placeholder="Filter lines" aria-label="Filter lines" data-nim-livelog-filter size="14">
            <select class="form-select form-select-sm w-auto" data-nim-livelog-level aria-label="Level"><option value="">All lines</option><option value="warning">Warnings and errors</option><option value="error">Errors</option></select>
            <select class="form-select form-select-sm w-auto" data-nim-livelog-lines aria-label="Number of lines"><?php foreach ([100, 200, 500, 1000, 2000] as $n): ?><option value="<?= $n ?>"<?= $n === 100 ? ' selected' : '' ?>>last <?= $n ?></option><?php endforeach; ?></select>
            <div class="form-check form-switch mb-0"><input class="form-check-input" type="checkbox" role="switch" id="live-log" data-nim-livelog-live><label class="form-check-label small" for="live-log">Live</label></div>
            <a class="btn btn-sm btn-outline-secondary" href="<?= e($download) ?>" data-nim-livelog-download><i class="bi bi-download" aria-hidden="true"></i> Download</a>
        </div>
    </div>
    <pre class="small mb-0 nim-livelog" tabindex="0" data-nim-livelog-out><?= e($log) ?></pre>
    <div class="small nim-muted mt-1" data-nim-livelog-status role="status"><?= trim($log) === '' ? 'Nothing written yet.' : '' ?></div>
</div>
