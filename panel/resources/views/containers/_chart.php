<?php
/**
 * A small line chart drawn on the server (the panel runs no inline scripts).
 *
 * @var \NimVor\View\View $this
 * @var string $label
 * @var string $unit
 * @var list<array{t: int, v: float}> $points
 * @var int $since
 */
$peak = max([0.001, ...array_column($points, 'v')]);
$span = max(1, time() - $since);
$line = implode(' ', array_map(static fn (array $p): string => round(($p['t'] - $since) / $span * 600, 1) . ',' . round(98 - $p['v'] / $peak * 94, 1), $points));
$last = $points === [] ? 0 : $points[count($points) - 1]['v'];
?>
<figure class="mb-3">
    <figcaption class="small d-flex justify-content-between"><span class="fw-semibold"><?= e($label) ?></span><span class="nim-muted">now <?= e((string) $last) . e($unit) ?> · peak <?= e((string) ($points === [] ? 0 : $peak)) . e($unit) ?></span></figcaption>
    <svg viewBox="0 0 600 100" preserveAspectRatio="none" width="100%" height="100" role="img" aria-label="<?= e($label) ?> over time">
        <line x1="0" y1="98" x2="600" y2="98" stroke="currentColor" stroke-opacity="0.2" vector-effect="non-scaling-stroke"/>
        <polyline points="<?= e($line) ?>" fill="none" stroke="currentColor" stroke-width="1.5" vector-effect="non-scaling-stroke"/>
    </svg>
</figure>
