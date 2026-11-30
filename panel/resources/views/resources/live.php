<?php
/**
 * Current usage: what every website uses right now, refreshed in the page (public/assets/js/resources-live.js).
 *
 * @var \NimVor\View\View $this
 * @var bool $admin
 */
?>
<?php $this->start(); ?>Resource usage<?php $this->end('title'); ?>
<?php $this->start(); ?>What each website uses right now<?php $this->end('subtitle'); ?>
<?= $this->partial('resources/_tabs', ['active' => 'live']) ?>

<p class="small nim-muted">A fresh sample every few seconds while this page is open; nothing is stored. CPU, memory, disk and PHP workers are those of the website's own PHP-FPM workers; requests come from its access log. <strong>Account</strong> columns (memory against its limit, IOPS, processes) are the kernel's counters for the hosting account and are shared by all of the account's websites. A dash means it is not measured, not zero. The first sample after opening only starts the counters.</p>

<div class="card mb-3" data-res-live data-url="<?= e($this->url('resources.live.data')) ?>">
    <div class="card-body">
        <div class="d-flex flex-wrap gap-3 align-items-end">
            <div><label class="form-label small mb-0" for="live-every">Auto-refresh</label>
                <select class="form-select form-select-sm" id="live-every" data-res-every><?php foreach ([5, 10, 30, 60] as $n): ?><option value="<?= $n ?>"<?= $n === 10 ? ' selected' : '' ?>><?= $n ?> sec</option><?php endforeach; ?></select></div>
            <div><button type="button" class="btn btn-sm btn-outline-secondary" data-res-refresh><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>Refresh now</button></div>
            <div><button type="button" class="btn btn-sm btn-outline-secondary" data-res-pause aria-pressed="false"><i class="bi bi-pause-fill me-1" aria-hidden="true"></i><span>Pause</span></button></div>
            <div class="small">Until next refresh <strong data-res-count>–</strong></div>
            <div class="ms-auto d-flex flex-wrap gap-2 align-items-end">
                <div><label class="form-label small mb-0" for="live-top">Show top</label>
                    <select class="form-select form-select-sm" id="live-top" data-res-top><?php foreach ([10, 25, 50, 100, 0] as $n): ?><option value="<?= $n ?>"<?= $n === 25 ? ' selected' : '' ?>><?= $n === 0 ? 'All' : $n ?></option><?php endforeach; ?></select></div>
                <div><label class="form-label small mb-0" for="live-q">Search</label>
                    <input class="form-control form-control-sm" id="live-q" data-res-search placeholder="website or owner"></div>
                <div><label class="form-label small mb-0" for="live-f">Show</label>
                    <select class="form-select form-select-sm" id="live-f" data-res-filter><option value="all">All websites</option><option value="problems">At or near a limit</option><option value="limit">At a limit</option></select></div>
            </div>
        </div>
        <div class="small mt-2" data-res-note role="status" aria-live="polite"></div>
    </div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0 nim-table" data-res-table>
            <thead><tr>
                <th data-sort="domain" class="nim-sortable">Website</th>
                <th data-sort="cpu" class="text-end nim-sortable" title="CPU time of the website's PHP workers, 100% = one core">CPU</th>
                <th data-sort="mem" class="text-end nim-sortable" title="Memory of the website's PHP workers">Memory</th>
                <th data-sort="acct_mem_pct" class="text-end nim-sortable" title="The account's memory against its limit">Account memory</th>
                <th data-sort="io" class="text-end nim-sortable" title="Bytes the website's PHP workers read and wrote on disk">Disk I/O</th>
                <th data-sort="iops" class="text-end nim-sortable" title="Disk operations per second of the account">IOPS</th>
                <th data-sort="io_wait" class="text-end nim-sortable" title="Share of the last interval in which a process of the account waited for the disk">Disk wait</th>
                <th data-sort="tasks" class="text-end nim-sortable" title="Processes of the account against its limit">Processes</th>
                <th data-sort="workers" class="text-end nim-sortable" title="PHP workers: busy / all, against the website's limit (busy needs PHP-FPM status)">PHP workers</th>
                <th data-sort="rpm" class="text-end nim-sortable">Req/min</th>
                <th data-sort="status" class="nim-sortable">Status</th>
            </tr></thead>
            <tbody data-res-body><tr><td colspan="11" class="text-body-secondary">Loading…</td></tr></tbody>
        </table>
    </div>
</div>
<script src="<?= e($this->asset('assets/js/resources-live.js')) ?>" defer></script>
