<?php
/**
 * Containers → catalog settings.
 *
 * @var \NimVor\View\View $this
 * @var list<array<string, mixed>> $templates
 * @var array<string, array<string, mixed>> $policies
 * @var array<string, string> $newer upstream releases ahead of what is approved, by slug
 */
use NimVor\Services\ContainerTemplateCatalog as Catalog;
?>
<?php $this->start(); ?>Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>Catalog settings<?php $this->end('title'); ?>
<?= $this->partial('containers/_settings_tabs', ['tab' => 'containers.catalog']) ?>

<p class="small nim-muted">Which applications hosting accounts may deploy. Administrators can deploy any template from the <a href="<?= e($this->url('containers.templates')) ?>">catalog</a>. A plan also has to allocate containers: see <a href="<?= e($this->url('containers.plans')) ?>">Plan allocations</a>.</p>

<div class="nim-panel p-0"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
    <thead><tr><th>Application</th><th>For accounts</th><th>Each container</th><th>Versions</th><th></th></tr></thead><tbody>
    <?php foreach ($templates as $t): $slug = (string) $t['slug']; $p = $policies[$slug] ?? null; $never = Catalog::NOT_FOR_ACCOUNTS[$slug] ?? null; ?>
        <tr>
            <td class="fw-semibold"><?= e((string) (($p['title'] ?? '') !== '' ? $p['title'] : $t['title'])) ?></td>
            <td><?php if ($never !== null): ?><span class="badge text-bg-secondary" title="<?= e($never) ?>">never</span>
                <?php elseif ((int) ($p['deprecated'] ?? 0) === 1): ?><span class="badge text-bg-warning">deprecated</span>
                <?php elseif ((int) ($p['customer_enabled'] ?? 0) === 1): ?><span class="badge text-bg-success">offered</span>
                <?php else: ?><span class="badge text-bg-secondary">not offered</span><?php endif; ?></td>
            <td class="small"><?= $p !== null && $never === null ? (int) $p['memory_mb'] . ' MB, ' . (int) $p['cpu_percent'] . '% CPU' : '—' ?></td>
            <td class="small font-monospace"><?= e($p !== null && (string) $p['versions'] !== '' ? str_replace("\n", ', ', (string) $p['versions']) : (string) $t['image']) ?><?php if (isset($newer[$slug])): ?> <span class="badge text-bg-info">new release <?= e($newer[$slug]) ?></span><?php endif; ?></td>
            <td class="text-end"><a class="btn btn-sm btn-outline-secondary" href="<?= e($this->url('containers.catalog.edit', ['slug' => $slug])) ?>">Settings</a></td>
        </tr>
    <?php endforeach; ?></tbody></table></div></div>
