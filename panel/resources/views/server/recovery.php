<?php
/**
 * Server → Sleep and recovery.
 *
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $status recovery.status
 * @var \NimVor\Agent\AgentException|null $agentError
 */
$s = (array) $status;
$canManage = $this->routeAllowed('server.recovery.settings');
$last = (array) ($s['last_resume'] ?? []);
$failed = (array) ($s['failed'] ?? []);
$events = (array) ($s['events'] ?? []);
$kindLabel = ['resume' => 'Woke up', 'restarted' => 'Restarted', 'gave_up' => 'Gave up', 'skipped' => 'Not restarted', 'address' => 'Address updated'];
?>
<?php $this->start(); ?>Sleep and recovery<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>Sleep and recovery<?php $this->end('title'); ?>

<?php if ($agentError !== null): ?><?= $this->partial('partials/agent_error', ['error' => $agentError]) ?><?php return; endif; ?>

<div class="row g-3 mb-3">
    <div class="col-lg-7"><div class="nim-panel h-100 p-3">
        <div class="fw-semibold mb-2"><i class="bi bi-moon-stars me-1" aria-hidden="true"></i>Automatic recovery</div>
        <p class="small mb-2">Status: <?= !empty($s['enabled']) ? '<span class="text-success">on</span>' : '<span class="text-body-secondary">off</span>' ?>. The computer has woken from sleep <strong><?= (int) ($s['resumes'] ?? 0) ?></strong> time<?= (int) ($s['resumes'] ?? 0) === 1 ? '' : 's' ?> since this was first seen<?= $last !== [] ? ' (last: ' . e(substr(str_replace('T', ' ', (string) $last['at']), 0, 19)) . ' UTC)' : '' ?>.</p>
        <p class="small nim-muted mb-2">Waking is noticed from the clock and is always recorded. When recovery is on, after waking NimVor follows the panel's address if the network gave a new one, and once a minute restarts managed services that <em>failed</em>. It is deliberately narrow:</p>
        <ul class="small nim-muted mb-2">
            <li>only the web server, PHP-FPM, databases and caches, never SSH, the panel or a website's own programs;</li>
            <li>only services in the failed state that start at boot: one you stopped yourself stays stopped;</li>
            <li>at most three restarts an hour for each, then it gives up and says so;</li>
            <li>the web server only if its configuration passes its test.</li>
        </ul>
        <?php if ($canManage): ?>
        <div class="d-flex flex-wrap gap-2">
            <form method="post" action="<?= e($this->url('server.recovery.settings')) ?>"><?= $this->csrfField() ?><input type="hidden" name="enabled" value="<?= !empty($s['enabled']) ? '0' : '1' ?>"><button class="btn btn-sm <?= !empty($s['enabled']) ? 'btn-outline-secondary' : 'btn-primary' ?>"><?= !empty($s['enabled']) ? 'Turn off' : 'Turn on automatic recovery' ?></button></form>
            <form method="post" action="<?= e($this->url('server.recovery.run')) ?>" data-nim-busy data-nim-confirm="Restart the failed managed services that qualify now?"><?= $this->csrfField() ?><button class="btn btn-sm btn-outline-primary"><span class="spinner-border spinner-border-sm d-none me-1" aria-hidden="true"></span>Check and recover now</button></form>
        </div>
        <?php endif; ?>
    </div></div>
    <div class="col-lg-5"><div class="nim-panel h-100 p-3">
        <div class="fw-semibold mb-2"><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>Failed services now</div>
        <?php if ($failed === []): ?>
            <p class="small nim-muted mb-0">No managed service is in the failed state.</p>
        <?php else: ?>
            <ul class="small mb-0"><?php foreach ($failed as $f): $f = (array) $f; ?>
                <li><span class="font-monospace"><?= e((string) $f['unit']) ?></span> <span class="text-body-secondary">—
                    <?= !empty($f['will_restart']) ? (!empty($s['enabled']) ? 'will be restarted' : 'would be restarted if recovery were on') : e((string) ($f['why_not'] ?? '')) ?></span></li>
            <?php endforeach; ?></ul>
        <?php endif; ?>
    </div></div>
</div>

<div class="nim-panel p-3">
    <div class="fw-semibold mb-2"><i class="bi bi-clock-history me-1" aria-hidden="true"></i>What happened</div>
    <?php if ($events === []): ?>
        <p class="small nim-muted mb-0">Nothing yet. Waking from sleep and every restart are listed here.</p>
    <?php else: ?>
        <div class="table-responsive"><table class="table table-sm small align-middle mb-0"><thead><tr><th>When (UTC)</th><th>What</th><th>Details</th></tr></thead><tbody>
        <?php foreach (array_slice($events, 0, 50) as $e): $e = (array) $e; ?>
            <tr><td class="text-nowrap"><?= e(substr(str_replace('T', ' ', (string) $e['at']), 0, 19)) ?></td><td><?= e($kindLabel[$e['kind']] ?? (string) $e['kind']) ?></td><td><?= e((string) $e['detail']) ?></td></tr>
        <?php endforeach; ?></tbody></table></div>
    <?php endif; ?>
</div>
