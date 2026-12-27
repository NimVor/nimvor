<?php
/**
 * One view across an account's applications.
 *
 * @var \NimVor\View\View $this
 * @var string $section
 * @var list<array<string, mixed>> $apps
 * @var list<array<string, mixed>> $addresses
 * @var array<int, array<string, mixed>> $latest
 * @var list<array<string, mixed>> $events
 * @var array<mixed> $caps
 * @var array<string, mixed> $plan
 * @var array<string, int> $used
 */
$link = fn (array $a, string $route = 'mycontainers.show', string $hash = ''): string => '<a href="' . e($this->url($route, ['id' => (string) $a['id']])) . e($hash) . '">' . e((string) $a['name']) . '</a>';
$titles = ['domains' => 'Domains', 'storage' => 'Storage', 'backups' => 'Backups', 'usage' => 'Resource usage', 'history' => 'Deployment history'];
?>
<?php $this->start(); ?>My Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?><?= e($titles[$section]) ?><?php $this->end('title'); ?>

<?= $this->partial('containers/_my_nav', ['current' => $section]) ?>

<?php if ($section === 'usage'): ?><?= $this->partial('containers/_my_usage', ['plan' => $plan, 'used' => $used]) ?><?php endif; ?>

<?php if ($apps === []): ?>
    <p class="nim-muted">You have no applications yet.</p>
<?php elseif ($section === 'domains'): ?>
    <?php if ($addresses === []): ?><p class="nim-muted">None of your applications is on a domain. Open an application to publish it.</p>
    <?php else: ?><div class="nim-panel table-responsive"><table class="table table-sm align-middle mb-0">
        <thead><tr><th scope="col">Domain</th><th scope="col">Application</th><th scope="col">HTTPS</th><th scope="col">Traffic this month</th></tr></thead><tbody>
        <?php foreach ($addresses as $a): ?><tr><td><?= e((string) $a['domain']) ?></td><td><?= $link($a['app'], 'mycontainers.show', '#domains') ?></td><td><?= (int) $a['https'] === 1 ? 'yes' : 'no' ?></td>
            <td><?= ($a['bw_month'] ?? '') === gmdate('Y-m') ? e(format_bytes((int) $a['bw_bytes'])) : '—' ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <p class="small nim-muted mt-2">Traffic counts toward your plan's monthly bandwidth, like any website's.</p><?php endif; ?>
<?php elseif ($section === 'history'): ?>
    <?php if ($events === []): ?><p class="nim-muted">Nothing has been deployed or changed lately.</p>
    <?php else: ?><div class="nim-panel table-responsive"><table class="table table-sm align-middle mb-0">
        <thead><tr><th scope="col">When (UTC)</th><th scope="col">Application</th><th scope="col">What</th><th scope="col">Result</th></tr></thead><tbody>
        <?php foreach ($events as $ev): ?><tr><td><?= e(gmdate('Y-m-d H:i', (int) strtotime((string) $ev['created_at']))) ?></td><td><?= $link($ev['app'], 'mycontainers.show', '#activity') ?></td><td><?= e((string) $ev['kind']) ?></td><td><?= e((string) ($ev['status'] ?? '') !== '' ? (string) $ev['status'] : 'running') ?></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
<?php else: ?>
    <div class="nim-panel table-responsive"><table class="table table-sm align-middle mb-0">
    <?php if ($section === 'storage'): ?>
        <thead><tr><th scope="col">Application</th><th scope="col">Stored (measured daily)</th></tr></thead><tbody>
        <?php foreach ($apps as $a): ?><tr><td><?= $link($a, 'mycontainers.storage') ?></td><td><?= (int) ($a['storage_at'] ?? 0) > 0 ? e(round((float) $a['storage_mb'], 1) . ' MB') : 'not measured yet' ?></td></tr><?php endforeach; ?>
    <?php elseif ($section === 'backups'): ?>
        <thead><tr><th scope="col">Application</th><th scope="col">Backups</th></tr></thead><tbody>
        <?php foreach ($apps as $a): ?><tr><td><?= $link($a) ?></td><td><a href="<?= e($this->url('mycontainers.backups', ['id' => (string) $a['id']])) ?>">Create, restore and schedule</a></td></tr><?php endforeach; ?>
    <?php else: ?>
        <thead><tr><th scope="col">Application</th><th scope="col">Allowed per container</th><th scope="col">CPU now</th><th scope="col">Memory now</th><th scope="col">Storage</th></tr></thead><tbody>
        <?php foreach ($apps as $a): $s = $latest[(int) $a['id']] ?? null; $n = max(1, (int) $a['containers']); ?><tr><td><?= $link($a, 'mycontainers.show', '#resources') ?></td>
            <td><?= intdiv((int) $a['cpu_percent'], $n) ?>% CPU, <?= intdiv((int) $a['memory_mb'], $n) ?> MB</td>
            <td><?= $s === null ? '—' : e(round((float) $s['cpu_percent'], 1) . '%') ?></td><td><?= $s === null ? '—' : e(format_bytes((int) $s['mem_bytes'])) ?></td>
            <td><?= (int) ($a['storage_at'] ?? 0) > 0 ? e(round((float) $a['storage_mb'], 1) . ' MB') : '—' ?></td></tr><?php endforeach; ?>
    <?php endif; ?>
    </tbody></table></div>
<?php endif; ?>
