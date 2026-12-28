<?php
/**
 * The latest backups of an application, on its overview.
 *
 * @var \NimVor\View\View $this
 * @var list<array<string, mixed>> $backups
 * @var string|null $error
 */
?>
<?php if ($error !== null): ?><p class="small nim-muted mb-1"><?= e($error) ?></p>
<?php elseif ($backups === []): ?><p class="small mb-1">No backup yet.</p>
<?php else: ?><ul class="list-unstyled small mb-1"><?php foreach ($backups as $b): ?><li><?= e((string) $b['at']) ?> · <?= e((string) round((int) $b['bytes'] / 1048576, 1)) ?> MB</li><?php endforeach; ?></ul><?php endif; ?>
