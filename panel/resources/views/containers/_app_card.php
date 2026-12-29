<?php
/**
 * One application as a card, on the administrator's dashboard and on My Containers.
 *
 * @var \NimVor\View\View $this
 * @var string $name
 * @var string $href the application's page
 * @var string $kind what it is, e.g. "Nextcloud 31"
 * @var string $state running|stopped|unhealthy|failed|deploying|suspended|removing
 * @var list<array{0: string, 1: string, 2?: string}> $facts label, HTML already escaped, attribute of the value cell
 * @var string $error
 * @var string|null $open address of the application
 * @var array<string, string> $actions verb => form address, only those allowed now
 * @var string $back where the control forms return to
 * @var bool|null $removable offers Remove, which opens the window on the application's page
 */
$badge = ['running' => 'success', 'stopped' => 'secondary', 'unhealthy' => 'danger', 'failed' => 'danger', 'deploying' => 'info', 'removing' => 'info', 'suspended' => 'warning'];
$buttons = ['start' => ['play-fill', 'Start', ''], 'restart' => ['arrow-repeat', 'Restart', ''], 'stop' => ['stop-fill', 'Stop', 'Stop all services of ' . $name . '?']];
?>
<article class="nim-panel nim-app" data-app="<?= e($name) ?>">
    <div class="d-flex align-items-start gap-2 mb-2">
        <span class="nim-app-icon" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($name, 0, 1))) ?></span>
        <div class="min-w-0 flex-grow-1">
            <a class="nim-app-name" href="<?= e($href) ?>"><?= e($name) ?></a>
            <div class="small nim-muted"><?= e($kind) ?></div>
        </div>
        <span class="badge text-bg-<?= e($badge[$state] ?? 'secondary') ?>"><?= e(ucfirst($state)) ?></span>
    </div>
    <dl class="nim-app-facts"><?php foreach ($facts as $f): ?><dt><?= e($f[0]) ?></dt><dd<?= isset($f[2]) ? ' ' . e($f[2]) : '' ?>><?= $f[1] ?></dd><?php endforeach; ?></dl>
    <?php if ($error !== ''): ?><p class="small text-danger mb-2"><?= e($error) ?></p><?php endif; ?>
    <div class="d-flex flex-wrap gap-2 mt-auto">
        <?php if ($open !== null): ?><a class="btn btn-sm btn-outline-primary" href="<?= e($open) ?>" target="_blank" rel="noopener noreferrer">Open</a><?php endif; ?>
        <a class="btn btn-sm btn-primary" href="<?= e($href) ?>">Manage</a>
        <?php foreach ($actions as $verb => $url): [$icon, $label, $confirm] = $buttons[$verb]; ?>
            <form method="post" action="<?= e($url) ?>" data-nim-busy<?= $confirm !== '' ? ' data-nim-confirm="' . e($confirm) . '"' : '' ?>><?= $this->csrfField() ?><input type="hidden" name="back" value="<?= e($back) ?>"><button class="btn btn-sm btn-outline-secondary" title="<?= e($label) ?>" aria-label="<?= e($label . ' ' . $name) ?>"><i class="bi bi-<?= e($icon) ?>" aria-hidden="true"></i></button></form>
        <?php endforeach; ?>
        <div class="dropdown"><button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?= e('More for ' . $name) ?>">More</button>
            <ul class="dropdown-menu"><?php foreach (['logs' => 'Logs', 'domains' => 'Domains', 'resources' => 'Resources', 'backups' => 'Backups'] as $hash => $label): if ($hash === 'backups' && !($backups ?? true)) { continue; } ?><li><a class="dropdown-item" href="<?= e($href . '#' . $hash) ?>"><?= e($label) ?></a></li><?php endforeach; ?><?php if ($removable ?? false): ?><li><hr class="dropdown-divider"></li><li><a class="dropdown-item text-danger" href="<?= e($href . '#remove-app') ?>">Remove…</a></li><?php endif; ?></ul></div>
    </div>
</article>
