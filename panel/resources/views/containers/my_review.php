<?php
/**
 * What is about to be deployed, before anything is made.
 *
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $t
 * @var array<string, string> $values
 * @var array{version: string, cpu_percent: int, memory_mb: int, domain: string, ssl: bool} $chosen
 * @var array{plan: array<string, mixed>, used: array<string, int|float>} $usage
 */
$n = (int) $t['containers'];
?>
<?php $this->start(); ?>My Containers<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>Review <?= e((string) $t['title']) ?><?php $this->end('title'); ?>

<div class="nim-panel p-3 mb-3 small">
    <dl class="row mb-0">
        <?php if ($chosen['version'] !== ''): ?><dt class="col-sm-3">Version</dt><dd class="col-sm-9"><?= e($chosen['version']) ?></dd><?php endif; ?>
        <?php foreach ((array) $t['fields'] as $f): if ($f['type'] === 'port') { continue; } ?>
            <dt class="col-sm-3"><?= e((string) $f['label']) ?></dt><dd class="col-sm-9 font-monospace"><?= $f['type'] === 'password' ? e((string) ($values[$f['key']] ?? '')) . ' <span class="nim-muted">(copy it now)</span>' : e((string) ($values[$f['key']] ?? '')) ?></dd>
        <?php endforeach; ?>
        <dt class="col-sm-3">Containers</dt><dd class="col-sm-9"><?= $n ?></dd>
        <dt class="col-sm-3">CPU</dt><dd class="col-sm-9"><?= $n * $chosen['cpu_percent'] ?>% (in use <?= (int) ($usage['used']['cpu_percent'] ?? 0) ?>%<?= (int) ($usage['plan']['container_cpu_percent'] ?? 0) > 0 ? ' of ' . (int) $usage['plan']['container_cpu_percent'] . '%' : '' ?>)</dd>
        <dt class="col-sm-3">Memory</dt><dd class="col-sm-9"><?= $n * $chosen['memory_mb'] ?> MB (in use <?= (int) ($usage['used']['memory_mb'] ?? 0) ?> of <?= (int) ($usage['plan']['container_memory_mb'] ?? 0) ?> MB)</dd>
        <?php if (($t['web_port'] ?? '') !== ''): ?><dt class="col-sm-3">Domain</dt><dd class="col-sm-9"><?= $chosen['domain'] === '' ? 'None yet' : e($chosen['domain']) . ($chosen['ssl'] ? ', with HTTPS' : ', without HTTPS') ?></dd><?php endif; ?>
    </dl>
</div>
<form method="post" action="<?= e($this->url('mycontainers.deploy', ['slug' => (string) $t['slug']])) ?>" data-nim-busy><?= $this->csrfField() ?>
    <?php foreach ((array) $t['fields'] as $f): if ($f['type'] === 'port') { continue; } ?><input type="hidden" name="f_<?= e((string) $f['key']) ?>" value="<?= e((string) ($values[$f['key']] ?? '')) ?>"><?php endforeach; ?>
    <?php foreach (['version', 'cpu_percent', 'memory_mb', 'domain'] as $k): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e((string) $chosen[$k]) ?>"><?php endforeach; ?>
    <?php if ($chosen['ssl']): ?><input type="hidden" name="ssl" value="1"><?php endif; ?>
    <button class="btn btn-primary btn-sm">Deploy</button>
    <a class="btn btn-link btn-sm" href="<?= e($this->url('mycontainers.form', ['slug' => (string) $t['slug']])) ?>">Start over</a>
</form>
