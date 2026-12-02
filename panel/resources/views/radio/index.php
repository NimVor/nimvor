<?php
/**
 * @var \NimVor\View\View $this
 * @var list<array<string, mixed>> $streams
 * @var array<string, int|string> $summary
 * @var bool $agentOk
 * @var bool $admin
 * @var array<string, bool> $can
 * @var array<string, string> $accounts
 * @var array<string, bool> $installed
 * @var int $streamLimit
 * @var int $streamCount
 * @var int $listenerCap
 * @var list<string> $domains
 */
$errors = (array) ($errors ?? []);
$unavailable = '<span class="text-body-secondary">Unavailable</span>';
?>
<?php $this->start(); ?>Radio services<?php $this->end('title'); ?>
<?php $this->start(); ?>Your internet radio streams, listeners and embeddable player<?php $this->end('subtitle'); ?>
<?php if (!$agentOk): ?><?= $this->partial('partials/agent_error', ['error' => null]) ?><?php return; endif; ?>


<?php if (!$admin && !empty($can['create'])): $left = $streamLimit > 0 ? max(0, $streamLimit - $streamCount) : null; ?>
<div class="card mb-3"><div class="card-body">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-2">
        <h2 class="h6 mb-0">Create a stream</h2>
        <span class="small text-body-secondary"><?= $streamLimit > 0 ? (int) $streamCount . ' of ' . (int) $streamLimit . ' streams used' : (int) $streamCount . ' streams, no limit in your plan' ?></span>
    </div>
    <?php if ($left === 0): ?>
        <p class="small text-body-secondary mb-0">Your plan allows <?= (int) $streamLimit ?> stream<?= $streamLimit === 1 ? '' : 's' ?>. Delete one or ask your hosting provider for a larger plan.</p>
    <?php elseif (!$installed['icecast'] && !$installed['shoutcast']): ?>
        <p class="small text-body-secondary mb-0">No streaming server is installed on this server yet. Ask your hosting provider to install one.</p>
    <?php elseif ($accounts === []): ?>
        <p class="small text-body-secondary mb-0">Create a website first: a stream runs as a website's account.</p>
    <?php else: ?>
    <form class="row g-2 align-items-end" method="post" action="<?= e($this->url('radio.create')) ?>" data-nim-busy novalidate>
        <?= $this->csrfField() ?>
        <div class="col-md-3"><label class="form-label small" for="rc-kind">Server</label>
            <select class="form-select form-select-sm<?= isset($errors['kind']) ? ' is-invalid' : '' ?>" id="rc-kind" name="kind"><?php foreach (['icecast' => 'Icecast', 'shoutcast' => 'SHOUTcast'] as $k => $label): if (empty($installed[$k])) { continue; } ?><option value="<?= e($k) ?>"><?= e($label) ?></option><?php endforeach; ?></select>
            <?php if (isset($errors['kind'])): ?><div class="invalid-feedback"><?= e($errors['kind']) ?></div><?php endif; ?></div>
        <div class="col-md-3"><label class="form-label small" for="rc-user">Account</label>
            <select class="form-select form-select-sm<?= isset($errors['user']) ? ' is-invalid' : '' ?>" id="rc-user" name="user"><?php foreach ($accounts as $u => $text): ?><option value="<?= e($u) ?>"><?= e($text) ?></option><?php endforeach; ?></select>
            <?php if (isset($errors['user'])): ?><div class="invalid-feedback"><?= e($errors['user']) ?></div><?php endif; ?></div>
        <div class="col-md-3"><label class="form-label small" for="rc-name">Station name</label>
            <input class="form-control form-control-sm<?= isset($errors['name']) ? ' is-invalid' : '' ?>" id="rc-name" name="name" maxlength="60" placeholder="My radio">
            <?php if (isset($errors['name'])): ?><div class="invalid-feedback"><?= e($errors['name']) ?></div><?php endif; ?></div>
        <div class="col-md-3"><label class="form-label small" for="rc-max">Max listeners<?= $listenerCap > 0 ? ' (up to ' . (int) $listenerCap . ')' : '' ?></label>
            <input class="form-control form-control-sm<?= isset($errors['max_listeners']) ? ' is-invalid' : '' ?>" id="rc-max" name="max_listeners" type="number" min="1" max="<?= $listenerCap > 0 ? (int) $listenerCap : 10000 ?>" value="<?= $listenerCap > 0 ? min(100, (int) $listenerCap) : 100 ?>">
            <?php if (isset($errors['max_listeners'])): ?><div class="invalid-feedback"><?= e($errors['max_listeners']) ?></div><?php endif; ?></div>
        <div class="col-md-2"><label class="form-label small" for="rc-fmt">Format</label>
            <select class="form-select form-select-sm" id="rc-fmt" name="format"><option value="mp3">MP3</option><option value="aac">AAC</option><option value="ogg">Ogg (Icecast)</option><option value="opus">Opus (Icecast)</option></select></div>
        <div class="col-md-2"><label class="form-label small" for="rc-br">Bitrate (kbps)</label>
            <input class="form-control form-control-sm" id="rc-br" name="bitrate_kbps" type="number" min="0" max="512" value="128"></div>
        <div class="col-md-3"><label class="form-label small" for="rc-host">Own domain (optional)</label>
            <input class="form-control form-control-sm<?= isset($errors['hostname']) ? ' is-invalid' : '' ?>" id="rc-host" name="hostname" maxlength="253" list="rc-domains" placeholder="radio.example.com">
            <datalist id="rc-domains"><?php foreach ($domains as $d): ?><option value="<?= e($d) ?>"><?php endforeach; ?></datalist>
            <?php if (isset($errors['hostname'])): ?><div class="invalid-feedback"><?= e($errors['hostname']) ?></div><?php endif; ?></div>
        <div class="col-auto"><button class="btn btn-sm btn-primary" type="submit">Create stream</button></div>
    </form>
    <div class="form-text mt-2">A domain of your own needs a DNS record (A) that points at this server; until it does, the server's address is used. The port is chosen for you and opened in the firewall.</div>
    <?php endif; ?>
</div></div>
<?php endif; ?>

<?php if ($streams === []): ?>
    <div class="nim-panel"><div class="nim-empty-state"><i class="bi bi-broadcast" aria-hidden="true"></i>
        <div>You have no radio service yet.<?= $admin ? ' Create one under <a href="' . e($this->url('streaming')) . '">Streaming</a>.' : ' Ask your hosting provider to set one up for your account.' ?></div></div></div>
<?php else: ?>
<div class="row g-3 mb-3">
    <?php foreach ([
        ['broadcast', 'Radio services', number_format((int) $summary['total'])],
        ['record-circle', 'On air now', number_format((int) $summary['broadcasting'])],
        ['people', 'Listeners now', (int) $summary['listeners_known'] > 0 ? number_format((int) $summary['listeners']) : 'Unavailable'],
        ['cloud-arrow-down', 'Traffic this month', (int) $summary['traffic'] > 0 ? format_bytes((int) $summary['traffic']) : 'Unavailable'],
    ] as [$icon, $label, $value]): ?>
    <div class="col-6 col-xl-3"><div class="nim-stat-card"><i class="bi bi-<?= e($icon) ?>" aria-hidden="true"></i><div><div class="nim-stat-label"><?= e($label) ?></div><div class="nim-stat-value"><?= e((string) $value) ?></div></div></div></div>
    <?php endforeach; ?>
</div>
<div class="row g-3">
    <?php foreach ($streams as $s): $sid = (string) $s['id']; ?>
    <div class="col-lg-6"><div class="card h-100"><div class="card-body">
        <div class="d-flex justify-content-between align-items-start mb-2">
            <div>
                <h2 class="h5 mb-1"><a class="text-reset" href="<?= e($this->url('radio.show', ['id' => $sid])) ?>"><?= e((string) $s['name']) ?></a></h2>
                <span class="badge <?= $s['kind'] === 'icecast' ? 'text-bg-info' : 'text-bg-warning' ?>"><?= $s['kind'] === 'icecast' ? 'Icecast' : 'SHOUTcast' ?></span>
                <span class="small text-body-secondary ms-1"><?= e(strtoupper((string) $s['format'])) ?><?= (int) $s['bitrate_kbps'] > 0 ? ' · ' . (int) $s['bitrate_kbps'] . ' kbps' : '' ?></span>
            </div>
            <?= empty($s['active']) ? $this->statusBadge('inactive', 'Stopped') : (!empty($s['online']) ? $this->statusBadge('active', 'On air') : $this->statusBadge('warning', 'Waiting for the source')) ?>
        </div>
        <dl class="row small mb-3">
            <dt class="col-5">Listeners</dt><dd class="col-7"><?= $s['listeners'] !== null ? number_format((int) $s['listeners']) . ' of ' . number_format((int) $s['max_listeners']) : $unavailable ?></dd>
            <dt class="col-5">Traffic this month</dt><dd class="col-7"><?= $s['month_bytes'] !== null ? e(format_bytes((int) $s['month_bytes'])) : $unavailable ?></dd>
        </dl>
        <a class="btn btn-sm btn-primary" href="<?= e($this->url('radio.show', ['id' => $sid])) ?>">Manage</a>
    </div></div></div>
    <?php endforeach; ?>
</div>
<?php endif; ?>
