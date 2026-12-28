<?php
/**
 * @var \NimVor\View\View $this
 * @var list<array<string, mixed>> $storages the chosen destinations
 * @var int $storage
 * @var array{apps: array<string, list<array<string, mixed>>>, unreadable: int}|null $found
 * @var string|null $error
 * @var list<array{id: int, username: string}> $accounts
 */
?>
<?php $this->start(); ?>Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>Recovery<?php $this->end('title'); ?>
<?= $this->partial('containers/_settings_tabs', ['tab' => 'containers.recovery']) ?>

<p class="small nim-muted">Bring back applications that a storage holds and this server does not, for example after moving to a new server. A new server needs the old backup key first (Backups → import key). Websites and domains are not restored by this: publish each application again.</p>
<?php if ($storages === []): ?><p class="small">No storage receives application backups yet. Choose one under <a href="<?= e($this->url('containers.destinations')) ?>">Backup destinations</a>.</p>
<?php else: ?>
<form method="get" action="<?= e($this->url('containers.recovery')) ?>" class="row g-2 align-items-end mb-3">
    <div class="col-auto"><label class="form-label small" for="storage">Storage</label><select class="form-select form-select-sm" id="storage" name="storage"><?php foreach ($storages as $s): ?><option value="<?= (int) $s['id'] ?>"<?= (int) $s['id'] === $storage ? ' selected' : '' ?>><?= e((string) $s['name']) ?></option><?php endforeach; ?></select></div>
    <div class="col-auto"><button class="btn btn-sm btn-outline-primary">Look for applications</button></div>
</form>
<?php endif; ?>
<?php if ($error !== null): ?><div class="alert alert-warning small" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if ($found !== null): ?>
<?php if ($found['unreadable'] > 0): ?><div class="alert alert-warning small" role="alert"><?= (int) $found['unreadable'] ?> backup(s) there cannot be read with this server's backup key.</div><?php endif; ?>
<div class="nim-panel table-responsive"><table class="table table-sm align-middle small mb-0">
    <thead><tr><th scope="col">Application</th><th scope="col">Recover</th></tr></thead>
    <tbody>
    <?php if ($found['apps'] === []): ?><tr><td colspan="2" class="nim-muted">Every application in this storage is on this server.</td></tr><?php endif; ?>
    <?php $n = 0; foreach ($found['apps'] as $name => $copies): $n++; $meta = (array) ($copies[0]['meta'] ?? []); ?>
        <tr><td><?= e((string) $name) ?><div class="nim-muted"><?= e((string) ($meta['template'] ?? '')) ?> <?= e((string) ($meta['version'] ?? '')) ?></div></td>
            <td><form method="post" action="<?= e($this->url('containers.recovery.run')) ?>" class="row g-2 align-items-end" data-nim-busy><?= $this->csrfField() ?>
                <input type="hidden" name="storage" value="<?= (int) $storage ?>"><input type="hidden" name="app" value="<?= e((string) $name) ?>">
                <div class="col-auto"><label class="form-label" for="f<?= $n ?>">Backup</label><select class="form-select form-select-sm" id="f<?= $n ?>" name="file"><?php foreach ($copies as $c): ?><option value="<?= e((string) $c['file']) ?>"><?= e((string) $c['at']) ?> UTC, <?= e((string) round((int) $c['bytes'] / 1048576, 1)) ?> MB</option><?php endforeach; ?></select></div>
                <div class="col-auto"><label class="form-label" for="o<?= $n ?>">For account</label><select class="form-select form-select-sm" id="o<?= $n ?>" name="owner" required><option value="">Choose…</option><?php foreach ($accounts as $a): ?><option value="<?= (int) $a['id'] ?>"<?= (string) $a['id'] === (string) ($copies[0]['owner'] ?? '') ? ' selected' : '' ?>><?= e($a['username']) ?></option><?php endforeach; ?></select></div>
                <div class="col-auto"><button class="btn btn-sm btn-primary">Recover</button></div>
            </form></td></tr>
    <?php endforeach; ?>
    </tbody>
</table></div>
<?php endif; ?>
