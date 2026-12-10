<?php
/**
 * @var \NimVor\View\View $this
 * @var array<string, mixed>|null $status
 * @var string|null $ip
 * @var string $host
 * @var array<string, mixed>|null $result
 */
$badge = static fn (string $state): string => match ($state) {
    'ok' => '<span class="nim-state is-ok">OK</span>',
    'bad' => '<span class="nim-state is-bad">Problem</span>',
    'warn' => '<span class="nim-state is-warn">Check</span>',
    default => '<span class="nim-state">Unknown</span>',
};
?>
<?php $this->start(); ?>Sending reputation<?php $this->end('title'); ?>
<?php $this->start(); ?>Will other mail servers accept this server's mail<?php $this->end('subtitle'); ?>
<?php $this->start(); ?><a class="btn btn-sm btn-outline-secondary" href="<?= e($this->url('mail.reputation')) ?>"><i class="bi bi-arrow-repeat me-1"></i>Check again</a> <a class="btn btn-sm btn-outline-secondary" href="<?= e($this->url('mail')) ?>">Back to email</a><?php $this->end('actions'); ?>
<?php if ($result === null): ?>
    <div class="alert alert-warning">
        <?php if ($status === null): ?>The server agent is not reachable, so the mail server's host name is unknown.
        <?php elseif ($host === ''): ?>Email is not set up yet, so there is no mail host name to check. Set up email first.
        <?php else: ?>The server's public IPv4 address could not be found. Set it under <em>Settings</em> (default IPv4 address for DNS).<?php endif; ?>
    </div>
<?php else: ?>
    <div class="card mb-3">
        <div class="card-header">Address and name</div>
        <div class="card-body small">
            <p class="mb-2">Checked for <code><?= e($result['ip']) ?></code> and the mail host name <code><?= e($result['host']) ?></code>.</p>
            <table class="table table-sm align-middle mb-0">
                <tbody>
                <tr><td class="w-25">Reverse name of the address</td><td class="w-25"><?= $badge($result['ptr']['state']) ?></td><td><?= e($result['ptr']['detail']) ?></td></tr>
                <tr><td>Mail host name points here</td><td><?= $badge($result['forward']['state']) ?></td><td><?= e($result['forward']['detail']) ?></td></tr>
                </tbody>
            </table>
        </div>
    </div>
    <div class="card">
        <div class="card-header">Blocklists</div>
        <div class="card-body small">
            <table class="table table-sm align-middle mb-2">
                <tbody>
                <?php foreach ($result['lists'] as $l): ?>
                    <tr><td class="w-25"><code><?= e($l['list']) ?></code></td><td class="w-25"><?= $badge($l['state']) ?></td><td><?= e($l['detail']) ?> <a href="<?= e($l['url']) ?>" target="_blank" rel="noopener noreferrer">Look it up there</a></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <p class="nim-muted mb-0">These are looked up with DNS from this server. A list that does not answer is shown as Unknown, never as clean. Domain records (SPF, DKIM, DMARC) are checked per domain on its email page.</p>
        </div>
    </div>
<?php endif; ?>
