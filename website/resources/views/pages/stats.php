<?php
/** @var \NimVorSite\Core\View $v */
/** @var array{totals: array{total: int, active_30: int, new_30: int, latest: ?string}, legacy: int, versions: array<string, int>, systems: array<string, int>, arch: array<string, int>, months: array<string, int>} $stats */
$v->layout('layouts/site');
$v->set('title', 'Telemetry statistics');
$v->set('description', 'Telemetry-confirmed NimVor installations: servers whose administrator chose to report and whose first heartbeat arrived, with versions and systems. A lower bound, not the number of NimVor servers.');
$t = $stats['totals'];
$bars = static function (array $rows, int $total) use ($v): string {
    if ($rows === []) {
        return '<p class="muted">No data yet.</p>';
    }
    $out = '<ul class="stat-list">';
    foreach ($rows as $label => $n) {
        $pct = $total > 0 ? (int) round($n * 100 / $total) : 0;
        $out .= '<li class="stat-row"><span>' . e($label) . '</span><span class="muted">' . $n . ' · ' . $pct . '%</span><progress class="meter" max="' . max(1, $total) . '" value="' . $n . '" aria-label="' . e($label) . '"></progress></li>';
    }
    return $out . '</ul>';
};
?>
<?= $v->partial('partials/page-head', ['title' => 'Telemetry statistics', 'intro' => 'Installations that chose to report, and whose first heartbeat reached us. NimVor sends nothing unless an administrator turns telemetry on, so these numbers are a lower bound and not the number of NimVor servers.', 'crumbs' => [['Resources', '/resources'], ['Statistics', '']]]) ?>
<section class="section">
    <div class="container">
        <div class="tiles">
            <div class="tile"><small>Telemetry-confirmed installations</small><strong><?= number_format($t['total']) ?></strong><span class="muted">opted in, first heartbeat received</span></div>
            <div class="tile"><small>Active in 30 days</small><strong><?= number_format($t['active_30']) ?></strong><span class="muted">a heartbeat in the last 30 days</span></div>
            <div class="tile"><small>Newly confirmed in 30 days</small><strong><?= number_format($t['new_30']) ?></strong><span class="muted">first heartbeat in the last 30 days</span></div>
        </div>
        <?php if ($t['total'] === 0): ?>
            <div class="card empty mt-3"><h3>No confirmed installation yet</h3><p>An installation appears here after its administrator turns telemetry on and its first heartbeat arrives. Registering alone is never counted.</p></div>
        <?php else: ?>
            <h2 class="mt-3">Newly confirmed installations per month</h2>
            <div class="panel"><?= $v->barChart($stats['months'], 'newly confirmed installations') ?><div class="bars-axis"><span><?= e((string) array_key_first($stats['months'])) ?></span><span><?= e((string) array_key_last($stats['months'])) ?></span></div></div>
            <div class="grid grid-3 mt-3">
                <div><h3>Versions</h3><?= $bars($stats['versions'], $t['total']) ?></div>
                <div><h3>Systems</h3><?= $bars($stats['systems'], $t['total']) ?></div>
                <div><h3>Processors</h3><?= $bars($stats['arch'], $t['total']) ?></div>
            </div>
        <?php endif; ?>
    </div>
</section>
<section class="section section-soft">
    <div class="container narrow prose">
        <h2 class="mt-0">What is reported, and what is not</h2>
        <p><strong>Telemetry is optional and off by default.</strong> NimVor reports only after the administrator of a server turns it on (the installer asks, default no; or Settings → Telemetry in the panel), and can turn it off, unregister or have everything deleted at any time. It is never used for licensing and no feature depends on it.</p>
        <p>What is sent is counts, versions and yes/no answers from a fixed list: the NimVor version, the system's name and major version (for example <code>ubuntu 24.04</code>), the processor type, the server's size rounded up, which components are installed, how many websites and mailboxes exist, and a few health answers. Never a host name, address, domain, user, e-mail or file, and this site does not keep the sender's address (it is counted for an hour only to limit abuse). The full list is in the <a href="https://github.com/NimVor/nimvor/blob/main/docs/telemetry/README.md" rel="noopener">telemetry description</a>.</p>
        <p><strong>What is counted.</strong> An installation is <em>confirmed</em> after its administrator turned telemetry on, it registered, and its first heartbeat arrived with its own token. It is <em>active</em> while it has sent a heartbeat in the last 30 days. A registration that never sent its first heartbeat is <em>pending</em>: it is not counted here, and it is deleted after 14 days. A server with telemetry off is unknown to this site and is in no number.</p>
        <p><strong>Older reports.</strong> Installers before telemetry became opt-in sent one anonymous report without asking (a random identifier, the version, the system and the processor type). No current installer does. <?= $stats['legacy'] > 0 ? number_format($stats['legacy']) . ' such report' . ($stats['legacy'] === 1 ? ' is' : 's are') . ' stored; they are not added to the numbers above, because they were not confirmed and anyone could send one.' : 'None is stored.' ?> See the <a href="/docs/installation">installation guide</a> and the <a href="/support/privacy">privacy policy</a>.</p>
    </div>
</section>
