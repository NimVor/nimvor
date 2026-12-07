<?php
/**
 * Resource usage → Settings (administrators): the three opt-in recorders and where the retention is set.
 *
 * @var \NimVor\View\View $this
 * @var array<string, mixed>|null $fpm
 * @var array<string, mixed>|null $timing
 * @var array<string, mixed>|null $dbstats
 * @var int $rawDays
 * @var int $hourlyDays
 * @var bool $collecting
 */
?>
<?php $this->start(); ?>Resource usage<?php $this->end('title'); ?>
<?php $this->start(); ?>What is recorded, and for how long<?php $this->end('subtitle'); ?>
<?= $this->partial('resources/_tabs', ['active' => 'settings']) ?>

<p class="small nim-muted">The three recorders below add detail that is not in the kernel's or Nginx's standard output. They are on after a new server setup and can be switched off or on here at any time; each change is checked first and put back if the server refuses it. None of them changes a website's limits.</p>

<div class="card mb-3"><div class="card-body d-flex flex-wrap gap-3 align-items-center">
    <div class="flex-grow-1">
        <div class="fw-semibold">Resource recording<?= $this->hint('Whether the monitoring pass records what each website uses. Off: nothing new is recorded; what was recorded stays until its retention ends.', 'Resource recording') ?>
            <?= $collecting ? '<span class="badge text-bg-success fw-normal">On</span>' : '<span class="badge text-bg-secondary fw-normal">Off</span>' ?></div>
        <div class="small nim-muted">Detailed samples are kept <?= (int) $rawDays ?> days and hourly roll-ups <?= (int) $hourlyDays ?> days. Change recording and retention under <a href="<?= e($this->url('settings')) ?>">Settings → Monitoring</a>.</div>
    </div>
</div></div>

<?php if ($fpm !== null): ?>
<div class="card mb-3"><div class="card-body d-flex flex-wrap gap-3 align-items-center">
    <div class="flex-grow-1">
        <div class="fw-semibold">PHP-FPM status<?= $this->hint('Adds one line, pm.status_path, to each website\'s PHP pool so the monitor can read busy and idle workers, the request queue and how often a pool hit its worker limit. It is answered by PHP-FPM itself on the pool\'s socket: it runs no PHP file, shows only counters, and is not reachable from the web. NimVor checks the configuration (php-fpm -t) before reloading PHP-FPM, leaves pools you edited by hand alone, and puts everything back if a step fails. No limit changes.', 'PHP-FPM status') ?>
            <?= $fpm['enabled'] ? '<span class="badge text-bg-success fw-normal">On</span>' : '<span class="badge text-bg-secondary fw-normal">Off</span>' ?></div>
        <div class="small nim-muted"><?= $fpm['enabled'] ? 'Switched on for ' . (int) $fpm['with_status'] . ' of ' . (int) $fpm['php_sites'] . ' PHP websites. Busy workers, the request queue and worker-limit faults are recorded.' : 'Off: the pools publish nothing, so busy/idle workers, the queue and worker-limit faults are not recorded. Switching it on reloads PHP-FPM once.' ?></div>
    </div>
    <form method="post" action="<?= e($this->url('resources.fpm')) ?>" data-nim-busy<?= $fpm['enabled'] ? '' : ' data-nim-confirm="Add the PHP-FPM status page to the pools of your PHP websites? NimVor checks the configuration and reloads PHP-FPM once; no limit changes."' ?>>
        <?= $this->csrfField() ?>
        <input type="hidden" name="enabled" value="<?= $fpm['enabled'] ? '0' : '1' ?>">
        <button class="btn btn-sm <?= $fpm['enabled'] ? 'btn-outline-secondary' : 'btn-primary' ?>"><?= $fpm['enabled'] ? 'Switch off' : 'Switch on' ?></button>
    </form>
</div></div>
<?php endif; ?>
<?php if ($timing !== null): ?>
<div class="card mb-3"><div class="card-body d-flex flex-wrap gap-3 align-items-center">
    <div class="flex-grow-1">
        <div class="fw-semibold">Response times<?= $this->hint('Writes one more small log per website (about 30 bytes a request, buffered) with how long the web server took to answer, which only the monitor reads. The access logs and their format, which the statistics read, are not changed. NimVor adds one access_log line to each website\'s Nginx file and a logrotate rule that keeps the logs small, checks the configuration (nginx -t) before reloading Nginx, leaves files you edited by hand alone and puts everything back if a step fails.', 'Response times') ?>
            <?= $timing['enabled'] ? '<span class="badge text-bg-success fw-normal">On</span>' : '<span class="badge text-bg-secondary fw-normal">Off</span>' ?></div>
        <div class="small nim-muted"><?= $timing['enabled'] ? 'Logged for ' . (int) $timing['with_log'] . ' of ' . (int) $timing['sites'] . ' websites. Average and slow responses are recorded.' : 'Off: the access log has no request time, so no response times are recorded. Switching it on reloads Nginx once.' ?></div>
    </div>
    <form method="post" action="<?= e($this->url('resources.timing')) ?>" data-nim-busy<?= $timing['enabled'] ? '' : ' data-nim-confirm="Log response times for your websites? NimVor adds one access_log line to each website\'s Nginx file plus a logrotate rule, checks the configuration and reloads Nginx once. The access logs do not change."' ?>>
        <?= $this->csrfField() ?>
        <input type="hidden" name="enabled" value="<?= $timing['enabled'] ? '0' : '1' ?>">
        <button class="btn btn-sm <?= $timing['enabled'] ? 'btn-outline-secondary' : 'btn-primary' ?>"><?= $timing['enabled'] ? 'Switch off' : 'Switch on' ?></button>
    </form>
</div></div>
<?php endif; ?>

<?php if ($dbstats !== null && $dbstats["available"]): ?>
<div class="card mb-3"><div class="card-body d-flex flex-wrap gap-3 align-items-center">
    <div class="flex-grow-1">
        <div class="fw-semibold">Database activity per website<?= $this->hint('Switches on MariaDB\'s per-user statistics (the userstat setting). Every database user belongs to one website, so the statements, the time they ran and the rows they read are that website\'s own. It costs a little per statement. NimVor changes it through the database server settings: checked, applied at once, and put back if the server refuses it.', 'Database activity') ?>
            <?= $dbstats['enabled'] ? '<span class="badge text-bg-success fw-normal">On</span>' : '<span class="badge text-bg-secondary fw-normal">Off</span>' ?></div>
        <div class="small nim-muted"><?= $dbstats['enabled'] ? 'Statements and query time are recorded per website.' : 'Off: database activity is not recorded.' ?></div>
    </div>
    <form method="post" action="<?= e($this->url('resources.dbstats')) ?>" data-nim-busy>
        <?= $this->csrfField() ?>
        <input type="hidden" name="enabled" value="<?= $dbstats['enabled'] ? '0' : '1' ?>">
        <button class="btn btn-sm <?= $dbstats['enabled'] ? 'btn-outline-secondary' : 'btn-primary' ?>"><?= $dbstats['enabled'] ? 'Switch off' : 'Switch on' ?></button>
    </form>
</div></div>
<?php endif; ?>

