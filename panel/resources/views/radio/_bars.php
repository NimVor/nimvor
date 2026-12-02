<?php
/**
 * Listeners per hour of the last 24 hours as bars (server-rendered SVG; no styles or scripts of its own).
 * @var list<array{t: int, listeners: float}> $history
 */
$w = 600;
$h = 150;
$byHour = [];
foreach ($history as $p) {
    $byHour[intdiv((int) $p['t'], 3600)] = (float) $p['listeners'];
}
$now = intdiv(time(), 3600);
$hours = range($now - 23, $now);
$vals = array_map(static fn (int $hr): ?float => $byHour[$hr] ?? null, $hours);
$known = array_filter($vals, static fn ($v): bool => $v !== null);
$top = max(1.0, $known === [] ? 1.0 : max($known) * 1.15);
$slot = $w / 24;
?>
<figure class="nim-chart mb-0">
    <?php if ($known === []): ?>
        <div class="text-body-secondary small py-4 text-center">Not enough data yet. Samples are recorded every few minutes while a stream runs.</div>
    <?php else: ?>
        <svg viewBox="0 0 <?= $w ?> <?= $h + 16 ?>" preserveAspectRatio="none" role="img" aria-label="Listeners per hour, last 24 hours">
            <?php foreach ([0.25, 0.5, 0.75] as $g): ?><line class="nim-chart-grid" x1="0" x2="<?= $w ?>" y1="<?= $h * $g ?>" y2="<?= $h * $g ?>"/><?php endforeach; ?>
            <?php foreach ($vals as $i => $v): if ($v === null) { continue; } $bar = max(1.5, $v / $top * $h); ?>
                <rect class="nim-bar" x="<?= round($i * $slot + 2, 1) ?>" y="<?= round($h - $bar, 1) ?>" width="<?= round($slot - 4, 1) ?>" height="<?= round($bar, 1) ?>" rx="2"><title><?= e(gmdate('H:00', $hours[$i] * 3600)) ?> UTC: <?= e((string) round($v)) ?> listeners</title></rect>
            <?php endforeach; ?>
            <?php foreach ([0, 6, 12, 18, 23] as $i): ?><text class="nim-bar-label" x="<?= round($i * $slot + $slot / 2, 1) ?>" y="<?= $h + 13 ?>" text-anchor="middle"><?= e(gmdate('H', $hours[$i] * 3600)) ?>h</text><?php endforeach; ?>
        </svg>
        <figcaption class="d-flex flex-wrap gap-3 small text-body-secondary mt-1"><span>Average listeners per hour (UTC)</span><span class="ms-auto">scale: <?= e((string) round($top)) ?></span></figcaption>
    <?php endif; ?>
</figure>
