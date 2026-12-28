<?php
/**
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $app
 * @var list<array<string, mixed>> $backups
 * @var string|null $error
 * @var list<array{0: int, 1: list<int>}> $caps empty: the plan keeps no backups
 * @var bool $admin     shown to an administrator under Containers
 * @var bool $copying  backups are also kept in a storage
 * @var array{copies: list<array<string, mixed>>, errors: list<string>}|null $remote copies no longer on this server
 * @var array{download: bool, delete: bool} $may
 */
$admin ??= false;
$id = (string) $app['id'];
?>
<?php $this->start(); ?><?= $admin ? 'Containers' : 'My Containers' ?><?php $this->end('subtitle'); ?>
<?php $this->start(); ?>Backups of <?= e((string) $app['name']) ?><?php $this->end('title'); ?>

<?php if ($admin): ?><p class="small"><a href="<?= e($this->url('containers.backups')) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> Account backups</a> · owned by <?= e((string) ($app['owner_name'] ?? $app['owner_user_id'])) ?></p>
<?php else: ?><p class="small"><a href="<?= e($this->url('mycontainers.show', ['id' => $id])) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> <?= e((string) $app['name']) ?></a></p><?php endif; ?>
<?= $this->partial('containers/_backups', ['app' => $app, 'backups' => $backups, 'error' => $error, 'caps' => $caps, 'admin' => $admin, 'copying' => $copying, 'remote' => $remote, 'may' => $may]) ?>
