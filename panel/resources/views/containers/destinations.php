<?php
/**
 * @var \NimVor\View\View $this
 * @var list<array<string, mixed>> $storages
 * @var array<int, int> $chosen storage id => copies kept
 * @var array{download: bool, delete: bool} $policy
 * @var array<string, mixed>|null $key the backup key's state
 */
?>
<?php $this->start(); ?>Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>Backup destinations<?php $this->end('title'); ?>
<?= $this->partial('containers/_settings_tabs', ['tab' => 'containers.destinations']) ?>

<p class="small nim-muted">A backup kept only on this server is lost with it. Every backup of an application is also copied to the storages chosen here, encrypted before it leaves and read back to check it. <a href="/backups">Add and test storages</a> under Backups → Remote storage.</p>
<div class="alert alert-warning small" role="alert"><strong>Keep a copy of the backup key.</strong> Without it the copies cannot be read, by you or anyone. Export it, with a passphrase, under <a href="/backups">Backups</a>, and keep it somewhere other than this server<?= !empty($key['key_id']) ? ' (key ' . e((string) $key['key_id']) . ')' : '' ?>.</div>

<form method="post" action="<?= e($this->url('containers.destinations.save')) ?>" data-nim-busy><?= $this->csrfField() ?>
<div class="nim-panel table-responsive mb-3"><table class="table table-sm align-middle small mb-0">
    <thead><tr><th scope="col">Copy to</th><th scope="col">Storage</th><th scope="col">Copies kept per application (0: all)</th></tr></thead>
    <tbody>
    <?php if ($storages === []): ?><tr><td colspan="3" class="nim-muted">No remote storage has been added yet.</td></tr><?php endif; ?>
    <?php foreach ($storages as $s): $sid = (int) $s['id']; ?>
        <tr><td><input class="form-check-input" type="checkbox" name="use[<?= $sid ?>]" value="1" id="use<?= $sid ?>"<?= isset($chosen[$sid]) ? ' checked' : '' ?>></td>
            <td><label for="use<?= $sid ?>"><?= e((string) $s['name']) ?></label><div class="nim-muted"><?= e((string) $s['where']) ?><?= $s['active'] ? '' : ' (turned off: nothing is sent to it)' ?></div></td>
            <td><label class="visually-hidden" for="keep<?= $sid ?>">Copies kept in <?= e((string) $s['name']) ?></label><input class="form-control form-control-sm" style="max-width:8rem" type="number" id="keep<?= $sid ?>" name="keep[<?= $sid ?>]" min="0" max="365" value="<?= (int) ($chosen[$sid] ?? 14) ?>"></td></tr>
    <?php endforeach; ?>
    </tbody>
</table></div>
<div class="form-check small"><input class="form-check-input" type="checkbox" name="delete" value="1" id="delete"<?= $policy['delete'] ? ' checked' : '' ?>><label class="form-check-label" for="delete">Accounts may delete their own backups (the copies go too)</label></div>
<div class="form-check small mb-3"><input class="form-check-input" type="checkbox" name="download" value="1" id="download"<?= $policy['download'] ? ' checked' : '' ?>><label class="form-check-label" for="download">Accounts may download their own backups</label></div>
<button class="btn btn-sm btn-primary">Save</button>
</form>
