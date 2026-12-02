<?php
/**
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $info
 */
$s = (array) $info['settings'];
$online = (bool) $info['online'];
?>
<main class="radio-player" data-radio-player data-stream="/radio/<?= e((string) $info['token']) ?>" data-status="/player/<?= e((string) $info['token']) ?>/status.json" data-type="<?= e((string) $info['content_type']) ?>">
    <button class="radio-play" type="button" data-radio-play aria-label="Play">
        <svg class="radio-icon-play" viewBox="0 0 24 24" aria-hidden="true"><path d="M8 5v14l11-7z"/></svg>
        <svg class="radio-icon-pause" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 5h4v14H6zM14 5h4v14h-4z"/></svg>
        <span class="radio-spinner" aria-hidden="true"></span>
    </button>
    <?php if (!empty($info['logo'])): ?><img class="radio-logo" src="<?= e((string) $info['logo']) ?>" alt="" width="56" height="56" referrerpolicy="no-referrer" loading="lazy"><?php endif; ?>
    <div class="radio-info">
        <?php if (!empty($s['show_name'])): ?><div class="radio-name"><?= e((string) $info['title']) ?></div><?php endif; ?>
        <div class="radio-meta">
            <span class="radio-badge<?= $online ? ' is-online' : '' ?>" data-radio-badge><?= $online ? 'On air' : 'Offline' ?></span>
            <?php if (!empty($s['show_listeners'])): ?><span data-radio-listeners><?= $info['listeners'] !== null ? (int) $info['listeners'] . ' listening' : '' ?></span><?php endif; ?>
            <?php if (!empty($s['show_bitrate'])): ?><span data-radio-bitrate><?= $info['bitrate'] !== null ? (int) $info['bitrate'] . ' kbps' : '' ?></span><?php endif; ?>
        </div>
        <div class="radio-message" data-radio-message role="status" aria-live="polite"></div>
    </div>
    <?php if (!empty($s['show_volume'])): ?>
    <label class="radio-volume"><span class="radio-sr">Volume</span><input type="range" min="0" max="100" value="80" data-radio-volume aria-label="Volume"></label>
    <?php endif; ?>
</main>
