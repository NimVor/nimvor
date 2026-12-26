<?php
/**
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $plan
 * @var array<string, int> $used
 */
$show = static fn (int $have, mixed $limit, string $unit = ''): string => (int) $limit > 0 ? $have . $unit . ' of ' . (int) $limit . $unit : $have . $unit;
?>
<p class="small nim-muted">Containers <?= e($show($used['containers'], $plan['max_containers'] ?? 0)) ?> · running <?= e($show($used['running'], $plan['max_running_containers'] ?? 0)) ?> · memory <?= e($show($used['memory_mb'], $plan['container_memory_mb'] ?? 0, ' MB')) ?> · CPU <?= e($show($used['cpu_percent'], $plan['container_cpu_percent'] ?? 0, '%')) ?></p>
