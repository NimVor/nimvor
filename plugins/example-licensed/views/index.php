<?php
/** @var \NimVor\View\View $this */
/** @var array<string, mixed> $report */
?>
<?php $this->start(); ?>Licensed server report<?php $this->end('title'); ?>
<?php $this->start(); ?>Example plugin<?php $this->end('subtitle'); ?>
<?php $this->start(); ?><a class="btn btn-sm btn-outline-secondary" href="/plugins/example-licensed?download=1"><i class="bi bi-download me-1"></i>Download JSON</a><?php if ($this->can('plugin.example-licensed.edit')): ?> <a class="btn btn-sm btn-outline-secondary" href="/plugins/example-licensed/settings"><i class="bi bi-gear me-1"></i>Settings</a><?php endif; ?><?php $this->end('actions'); ?>
<div class="card"><div class="card-body">
    <?php if ($report === []): ?>
        <p class="mb-0 text-body-secondary">The agent could not be reached, so there is no report.</p>
    <?php else: ?>
        <p class="small text-body-secondary">Licensed to <strong><?= e($report['licensee'] !== '' ? $report['licensee'] : 'nobody yet (set it in Settings)') ?></strong></p>
        <dl class="nim-dl mb-0">
            <dt>Host</dt><dd><?= e($report['hostname']) ?></dd>
            <dt>Kernel</dt><dd><?= e($report['kernel']) ?> (<?= e($report['architecture']) ?>)</dd>
            <dt>Uptime</dt><dd><?= e(format_duration($report['uptime_seconds'])) ?></dd>
            <dt>Agent</dt><dd><?= e($report['agent_version']) ?></dd>
        </dl>
    <?php endif; ?>
</div></div>
