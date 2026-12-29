<?php
/**
 * Containers → dashboard, Applications tab.
 *
 * @var \NimVor\View\View $this
 * @var list<array<string, mixed>> $apps this page's applications, each with "live" and "state"
 * @var array<int, list<string>> $domains application id => domains published for it
 * @var array<string, int> $count
 * @var int $matched
 * @var string $q
 * @var string $state
 * @var list<string> $states
 * @var \NimVor\Support\TableView $table
 * @var array<string, string> $errors runtime => why it did not answer
 * @var string|null $composeError
 * @var bool $showUsage
 */
$canManage = $this->routeAllowed('containers.compose.store');
$dash = static fn (array $query): string => $query === [] ? '' : '?' . http_build_query($query);
$cards = [
    ['Applications', $count['applications'], $this->url('containers'), '', 'boxes'],
    ['Containers', $count['containers'], $this->url('containers.all'), '', 'box-seam'],
    ['Running', $count['running'], $this->url('containers.all') . '?state=running', 'text-success', 'play-circle'],
    ['Stopped', $count['stopped'], $this->url('containers.all') . '?state=stopped', '', 'stop-circle'],
    ['Unhealthy', $count['unhealthy'], $this->url('containers.all') . '?state=unhealthy', $count['unhealthy'] > 0 ? 'text-danger' : '', 'heart-pulse'],
];
?>
<?php $this->start(); ?>Applications and containers on this server<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>Containers<?php $this->end('title'); ?>
<?php $this->start(); ?><?= $this->partial('containers/_actions') ?><?php $this->end('actions'); ?>

<?php foreach ($errors as $rt => $msg): ?><div class="alert alert-warning small"><strong><?= e(ucfirst((string) $rt)) ?> is not answering:</strong> <?= e((string) $msg) ?></div><?php endforeach; ?>
<?php if ($composeError !== null): ?><div class="alert alert-warning small"><?= e($composeError) ?> <a href="<?= e($this->url('containers.runtime')) ?>">Runtime</a></div><?php endif; ?>

<div <?php if ($showUsage): ?>data-nim-app-usage="<?= e($this->url('containers.usage')) ?>"<?php endif; ?>>
<?php if ($showUsage): ?><p class="small mb-2" data-usage-runtimes><span class="nim-muted">Reading the runtime…</span></p><?php endif; ?>
<div class="nim-stats mb-3">
    <?php foreach ($cards as [$label, $n, $href, $cls, $icon]): ?>
        <a class="nim-stat" href="<?= e($href) ?>"><span class="nim-stat-label"><i class="bi bi-<?= e($icon) ?>" aria-hidden="true"></i> <?= e($label) ?></span><span class="nim-stat-value <?= e($cls) ?>"><?= (int) $n ?></span></a>
    <?php endforeach; ?>
    <?php if ($showUsage): foreach (['cpu' => ['CPU', 'cpu'], 'memory' => ['Memory', 'memory'], 'storage' => ['Storage', 'device-hdd']] as $k => [$label, $icon]): ?>
        <div class="nim-stat"><span class="nim-stat-label"><i class="bi bi-<?= e($icon) ?>" aria-hidden="true"></i> <?= e($label) ?></span><span class="nim-stat-value" data-usage="<?= e($k) ?>"><span class="nim-skeleton">&nbsp;</span></span></div>
    <?php endforeach; endif; ?>
</div>

<?= $this->partial('containers/_tabs', ['tab' => 'containers']) ?>

<?php if ($count['applications'] > 0): ?>
<form method="get" action="<?= e($this->url('containers')) ?>" class="row g-2 mb-3" data-nim-nav-form>
    <div class="col-md-4"><input class="form-control form-control-sm" type="search" name="q" value="<?= e($q) ?>" placeholder="Search by name, owner or domain" aria-label="Search applications"></div>
    <div class="col-md-3"><select class="form-select form-select-sm" name="state" aria-label="Status"><option value="">Any status</option><?php foreach ($states as $v): ?><option value="<?= e($v) ?>"<?= $state === $v ? ' selected' : '' ?>><?= e(ucfirst($v)) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><select class="form-select form-select-sm" name="sort" aria-label="Sort by"><?php foreach (['' => 'Newest first', 'name' => 'By name', 'state' => 'By status', 'owner' => 'By owner', 'storage' => 'By storage', 'created' => 'By age'] as $v => $label): ?><option value="<?= e($v) ?>"<?= $table->sort === $v ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-1"><select class="form-select form-select-sm" name="dir" aria-label="Order"><option value="asc">↑</option><option value="desc"<?= $table->dir === 'desc' ? ' selected' : '' ?>>↓</option></select></div>
    <div class="col-md-2 d-flex gap-2"><button class="btn btn-sm btn-outline-secondary">Filter</button><?php if ($q !== '' || $state !== ''): ?><a class="btn btn-sm btn-link" href="<?= e($this->url('containers')) ?>">Reset</a><?php endif; ?></div>
</form>
<?php endif; ?>

<?php if ($count['applications'] === 0): ?>
    <div class="nim-panel p-4 text-center">
        <div class="fw-semibold mb-1">No applications yet</div>
        <p class="small nim-muted mb-2">An application is one or more containers that work together, such as Nextcloud with its database.<?php if ($count['single'] > 0): ?> Your <?= (int) $count['single'] ?> single container<?= $count['single'] === 1 ? ' is' : 's are' ?> on the <a href="<?= e($this->url('containers.all')) ?>">Containers tab</a>.<?php endif; ?></p>
        <?php if ($canManage): ?><a class="btn btn-sm btn-primary" href="<?= e($this->url('containers.templates')) ?>">Create the first application</a><?php endif; ?>
    </div>
<?php elseif ($apps === []): ?>
    <div class="nim-panel p-4 text-center small nim-muted">No application matches.</div>
<?php else: ?>
<div class="nim-apps">
    <?php foreach ($apps as $a): $live = (array) ($a['live'] ?? []); $id = (string) $a['id']; $up = (int) ($live['running'] ?? 0); $names = $domains[(int) $a['id']] ?? [];
        $facts = [['Containers', $up . '/' . (int) ($live['total'] ?? 0) . ' running'], ['Owner', e((string) ($a['owner_name'] ?? ''))],
            ['Domain', $names === [] ? '<span class="nim-muted">Not published</span>' : e(implode(', ', $names))]];
        if ($showUsage) {
            $facts[] = ['CPU', '—', 'data-usage-cpu'];
            $facts[] = ['Memory', '—', 'data-usage-memory'];
        }
        $facts[] = ['Storage', (float) ($a['storage_mb'] ?? 0) > 0 ? e(format_bytes((int) round((float) $a['storage_mb'] * 1048576))) : '—'];
        $actions = [];
        if ($canManage && $a['status'] === 'ready' && (int) $a['suspended'] === 0) {
            foreach ($up > 0 ? ['restart', 'stop'] : ['start'] as $verb) {
                $actions[$verb] = $this->url('containers.compose.control', ['id' => $id, 'verb' => $verb]);
            }
        } ?>
    <?= $this->partial('containers/_app_card', ['name' => (string) $a['name'], 'href' => $this->url('containers.compose.show', ['id' => $id]),
        'kind' => ((string) $a['template'] !== '' ? ucfirst((string) $a['template']) : 'Compose application') . ((string) $a['version'] !== '' ? ' ' . $a['version'] : '') . ' · Docker',
        'state' => (string) $a['state'], 'facts' => $facts, 'error' => (string) $a['error'], 'open' => $names === [] ? null : 'https://' . $names[0] . '/', 'actions' => $actions, 'back' => 'dashboard', 'removable' => $canManage, 'backups' => $showUsage && (int) $a['containers'] > 0]) ?>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?= $this->partial('containers/_pager', ['t' => $table, 'route' => 'containers', 'keep' => ['q' => $q, 'state' => $state], 'noun' => 'applications']) ?>
</div>
