<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Database\Connection;

/**
 * The "New" badges. Every page that is added to a menu is listed here with the version that brought it. A page is New while it arrived in one
 * of the last two updates applied to this panel: the panel keeps the versions it has run (version_history), the updates are the changes
 * between them, and a page is New when its version is above the version that was installed before the second-last update (and not above the
 * installed one). One update since the start of the history: what that update brought. No update yet: nothing is New.
 *
 * A server whose history starts here, without a record of what ran before, is taken to have come from SEED, so recent pages are marked rather
 * than none. Add a line to SINCE for every page added to the menus.
 */
final class NewFeatures
{
    /** @var array<string, string> route name => the version that added the page */
    public const SINCE = [
        'nimvor.update' => '2.34.0',
        'sites.cache' => '2.34.0',
        'reports.usage' => '2.33.0',
        'apps.installed' => '2.32.0',
        'mail.reputation' => '2.42.0',
        'plugins.store' => '2.43.0',
    ];
    public const SEED = '2.41.0';

    /** @var list<string>|null */
    private ?array $memo = null;

    public function __construct(private readonly Connection $db, private readonly string $currentVersion)
    {
    }

    /** Writes the running version into the history when it is not the last one recorded. */
    public function record(): void
    {
        if (!preg_match('/^\d+\.\d+\.\d+/', $this->currentVersion)) {
            return;
        }
        $last = $this->db->scalar('SELECT version FROM version_history ORDER BY id DESC LIMIT 1');
        if ($last === $this->currentVersion) {
            return;
        }
        if ($last === false || $last === null) {
            if (version_compare($this->currentVersion, self::SEED, '>')) {
                $this->db->run('INSERT INTO version_history (version, seen_at, assumed) VALUES (?, ?, 1)', [self::SEED, gmdate('c')]);
            }
        }
        $this->db->run('INSERT INTO version_history (version, seen_at) VALUES (?, ?)', [$this->currentVersion, gmdate('c')]);
    }

    /** @return list<string> route names that are New now */
    public function routes(): array
    {
        if ($this->memo !== null) {
            return $this->memo;
        }
        try {
            $this->record();
            $rows = $this->db->fetchAll('SELECT version FROM version_history ORDER BY id DESC LIMIT 3');
        } catch (\Throwable) {
            return $this->memo = [];
        }
        $versions = array_column($rows, 'version');
        // The version before the second-last update: the third newest record, or the second when only one update has happened.
        $baseline = $versions[2] ?? $versions[1] ?? null;
        if ($baseline === null) {
            return $this->memo = [];
        }
        $new = [];
        foreach (self::SINCE as $route => $since) {
            if (version_compare($since, $baseline, '>') && version_compare($since, $this->currentVersion, '<=')) {
                $new[] = $route;
            }
        }
        return $this->memo = $new;
    }
}
