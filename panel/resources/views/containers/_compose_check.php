<?php
/**
 * The result of checking a compose file.
 *
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $check compose.validate
 */
$errors = (array) ($check['errors'] ?? []);
?>
<?php if ($errors === []): ?><div class="alert alert-success small py-2 mb-2" role="status">The file is valid and safe to deploy.</div>
<?php else: ?><div class="alert alert-danger small py-2 mb-2" role="alert"><strong>It cannot be deployed:</strong><ul class="mb-0"><?php foreach ($errors as $m): ?><li><?= e((string) $m) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<?php foreach ((array) ($check['warnings'] ?? []) as $m): ?><div class="alert alert-warning small py-2 mb-2"><?= e((string) $m) ?></div><?php endforeach; ?>
<?php if ($errors === []): ?>
<div class="small mb-2"><strong>Services:</strong> <?= e(implode(', ', array_map('strval', (array) ($check['services'] ?? [])))) ?>
<?php foreach ((array) ($check['ports'] ?? []) as $p): ?><div class="font-monospace"><?= e((string) $p) ?></div><?php endforeach; ?></div>
<?php endif; ?>
