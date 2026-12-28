<?php
/**
 * My Containers: the account's applications, what they use and what the plan leaves.
 *
 * @var \NimVor\View\View $this
 * @var list<array{app: array<string, mixed>, state: string, services: list<array<string, mixed>>, addresses: list<array<string, mixed>>, newer: list<string>, title: string}> $cards
 * @var array{applications: int, running: int, stopped: int, updates: int} $count
 * @var array<string, mixed> $plan
 * @var array<string, int> $used
 */
$deploy = $this->url('mycontainers.new');
?>
<?php $this->start(); ?>My Containers<?php $this->end('title'); ?>
<?php $this->start(); ?><a class="btn btn-primary" href="<?= e($deploy) ?>"><i class="bi bi-plus-lg" aria-hidden="true"></i> Deploy Application</a><?php $this->end('actions'); ?>

<?= $this->partial('containers/_my_nav', ['current' => 'overview']) ?>
<div class="nim-stats mb-3">
    <?php foreach ([['Applications', $count['applications'], ''], ['Running', $count['running'], 'text-success'], ['Stopped', $count['stopped'], ''], ['Updates available', $count['updates'], $count['updates'] > 0 ? 'text-warning' : '']] as [$label, $n, $cls]): ?>
        <div class="nim-stat"><span class="nim-stat-label"><?= e($label) ?></span><span class="nim-stat-value <?= e($cls) ?>"><?= (int) $n ?></span></div>
    <?php endforeach; ?>
</div>
<?= $this->partial('containers/_my_usage', ['plan' => $plan, 'used' => $used]) ?>

<?php if ($cards === []): ?>
    <div class="nim-panel p-4 text-center">
        <div class="fw-semibold mb-1">You have no applications yet</div>
        <p class="small nim-muted mb-2">Deploy one from the catalog; it runs within your plan's limits.</p>
        <a class="btn btn-sm btn-primary" href="<?= e($deploy) ?>">Deploy Application</a>
    </div>
<?php else: ?>
<div class="nim-apps">
    <?php foreach ($cards as $c): $app = $c['app']; $id = (string) $app['id'];
        $cpu = array_sum(array_map(static fn (array $s): float => (float) ($s['cpu_percent'] ?? 0), $c['services']));
        $mem = array_sum(array_map(static fn (array $s): int => (int) ($s['mem_bytes'] ?? 0), $c['services']));
        $first = $c['addresses'][0] ?? null;
        $facts = [
            ['Domain', $first === null ? '<span class="nim-muted">Not published</span>' : e((string) $first['domain'])],
            ['CPU', $c['services'] === [] ? '—' : e(number_format($cpu, 1)) . ' %'],
            ['Memory', $c['services'] === [] ? '—' : e(format_bytes($mem))],
            ['Storage', (float) ($app['storage_mb'] ?? 0) > 0 ? e(format_bytes((int) round((float) $app['storage_mb'] * 1048576))) : '—'],
        ];
        if ($c['newer'] !== []) {
            $facts[] = ['Update', '<span class="badge text-bg-warning">Version ' . e((string) end($c['newer'])) . '</span>'];
        }
        $actions = [];
        if ((int) $app['suspended'] === 0 && $app['status'] === 'ready' && (int) $app['deployed'] === 1) {
            foreach ((int) $app['running'] === 1 ? ['restart', 'stop'] : ['start'] as $verb) {
                $actions[$verb] = $this->url('mycontainers.control', ['id' => $id, 'verb' => $verb]);
            }
        } ?>
    <?= $this->partial('containers/_app_card', ['name' => (string) $app['name'], 'href' => $this->url('mycontainers.show', ['id' => $id]),
        'kind' => $c['title'] . ((string) $app['version'] !== '' ? ' ' . $app['version'] : ''), 'state' => $c['state'], 'facts' => $facts, 'error' => (string) $app['error'],
        'open' => $first === null ? null : ((int) $first['https'] === 1 ? 'https://' : 'http://') . $first['domain'] . '/', 'actions' => $actions, 'back' => 'list']) ?>
    <?php endforeach; ?>
</div>
<?php endif; ?>
