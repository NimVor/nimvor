<?php
/**
 * Every application the installer put on the websites you can see.
 *
 * @var \NimVor\View\View $this
 * @var list<array<string, mixed>> $rows
 * @var string $q
 */
use NimVor\Services\AppInstallerService as A;
$updates ??= [];
?>
<?php $this->start(); ?>Installed applications<?php $this->end('title'); ?>
<?php $this->start(); ?>What the application installer put on your websites<?php $this->end('subtitle'); ?>

<form class="input-group mb-3" method="get" action="<?= e($this->url('apps.installed')) ?>">
    <span class="input-group-text" aria-hidden="true"><i class="bi bi-search"></i></span>
    <input class="form-control" type="search" name="q" value="<?= e($q) ?>" placeholder="Search by application, website or folder" aria-label="Search installed applications">
    <button class="btn btn-outline-secondary" type="submit">Search</button>
</form>

<?php if ($rows === []): ?>
    <div class="card"><div class="nim-empty-state"><i class="bi bi-box-seam" aria-hidden="true"></i>
        <div class="fw-medium"><?= $q === '' ? 'No applications installed yet' : 'No installed application matches' ?></div>
        <div class="small"><?= $q === '' ? 'Install one from a website’s Applications page.' : 'Try another word.' ?></div></div></div>
<?php else: ?>
    <div class="card"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
        <thead><tr><th>Application</th><th>Website</th><th>Folder</th><th>Version</th><th>Database</th><th>Installed</th><th>Status</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): $site = ['https' => $r['https'], 'domain' => $r['domain']]; ?>
            <tr>
                <td class="fw-medium"><?= e(A::APPS[$r['app']]['title'] ?? $r['app']) ?></td>
                <td><a href="<?= e($this->url('sites.apps', ['id' => (int) $r['website_id']])) ?>"><?= e($r['domain']) ?></a><?php if ($r['owner_name'] !== null): ?><div class="small text-body-secondary"><?= e((string) $r['owner_name']) ?></div><?php endif; ?></td>
                <td><code><?= e($r['path']) ?></code></td>
                <td class="small"><?= e((string) $r['version'] !== '' ? (string) $r['version'] : '—') ?><?php if (!empty($updates[(int) $r['id']])): ?> <span class="badge text-bg-info" title="A newer release is out. Update it with the application's own updater; NimVor does not change its files.">Update available: <?= e($updates[(int) $r['id']]) ?></span><?php endif; ?></td>
                <td class="small"><?= e((string) ($r['database_name'] ?? '—')) ?></td>
                <td class="small"><?= e(substr((string) $r['created_at'], 0, 10)) ?></td>
                <td><?= $this->statusBadge($r['status'] === 'succeeded' ? 'active' : 'activating', $r['status'] === 'succeeded' ? 'installed' : ($r['status'] === 'removing' ? 'removing' : 'installing')) ?></td>
                <td class="text-end">
                    <a class="btn btn-sm btn-outline-secondary" href="<?= e(($r['https'] ? 'https://' : 'http://') . $r['domain']) ?>" target="_blank" rel="noopener noreferrer" title="Open the website"><i class="bi bi-box-arrow-up-right"></i></a>
                    <a class="btn btn-sm btn-outline-primary" href="<?= e($this->url('sites.apps', ['id' => (int) $r['website_id']])) ?>">Manage</a>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div></div>
<?php endif; ?>
