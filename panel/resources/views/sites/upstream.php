<?php
/**
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $site
 * @var array<string, mixed> $pool
 * @var bool $active
 * @var list<array<string, mixed>>|null $health
 */

use NimVor\Services\UpstreamService as U;

$id = (int) $site['id'];
$old ??= [];
$errors ??= [];
$val = static fn (string $k, mixed $d): mixed => $errors !== [] ? ($old[$k] ?? $d) : $d;
$err = static fn (string $k): string => isset($errors[$k]) ? '<div class="invalid-feedback d-block">' . e((string) $errors[$k]) . '</div>' : '';
$lines = [];
foreach ($pool['servers'] as $sv) {
    $lines[] = $sv['addr'] . ($sv['weight'] > 1 ? ' weight=' . $sv['weight'] : '') . ($sv['backup'] ? ' backup' : '');
}
?>
<?= $this->partial('sites/header', ['site' => $site, 'tab' => 'upstream']) ?>

<p class="small text-body-secondary"><strong><?= e($site['domain']) ?></strong> passes visitors to an application on this server. Run <strong>several copies</strong> of it on different ports and list them here: NimVor spreads the requests over them, <strong>skips a copy that stops answering</strong> for a while and tries the next, so an update or a crash of one copy does not take the website down. With one backend the website works as before.</p>

<div class="row g-3">
    <div class="col-lg-7">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 m-0"><i class="bi bi-diagram-3-fill me-1"></i>Backends</h2></div>
            <div class="card-body">
                <form method="post" action="<?= e($this->url('sites.upstream.save', ['id' => $id])) ?>" data-nim-busy novalidate>
                    <?= $this->csrfField() ?>
                    <div class="mb-3">
                        <label class="form-label" for="up-servers">Backends (one per line)</label>
                        <textarea class="form-control font-monospace<?= isset($errors['servers']) ? ' is-invalid' : '' ?>" id="up-servers" name="servers" rows="5" placeholder="127.0.0.1:3001&#10;127.0.0.1:3002 weight=2&#10;127.0.0.1:3003 backup" spellcheck="false"><?= e((string) $val('servers', implode("\n", $lines))) ?></textarea>
                        <div class="form-text">Local addresses only, <code>127.0.0.1:PORT</code>. Optional after the address: <code>weight=3</code> (a bigger share of the requests) and <code>backup</code> (used only when all the others are down).</div>
                        <?= $err('servers') ?>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="up-method">How requests are spread</label>
                        <select class="form-select" id="up-method" name="method">
                            <?php foreach (U::METHODS as $k => [$label, $help]): ?>
                                <option value="<?= e($k) ?>"<?= (string) $val('method', $pool['method']) === $k ? ' selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text"><?= e(U::METHODS[$pool['method']][1]) ?> The other choices are described in the list.</div>
                        <?= $err('method') ?>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-sm-4">
                            <label class="form-label" for="up-fails">Failures before skipping</label>
                            <input class="form-control<?= isset($errors['max_fails']) ? ' is-invalid' : '' ?>" type="number" id="up-fails" name="max_fails" min="1" max="20" value="<?= (int) $val('max_fails', $pool['max_fails']) ?>">
                            <?= $err('max_fails') ?>
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label" for="up-timeout">Skipped for (seconds)</label>
                            <input class="form-control<?= isset($errors['fail_timeout']) ? ' is-invalid' : '' ?>" type="number" id="up-timeout" name="fail_timeout" min="5" max="600" value="<?= (int) $val('fail_timeout', $pool['fail_timeout']) ?>">
                            <?= $err('fail_timeout') ?>
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label" for="up-keep">Kept-open connections</label>
                            <input class="form-control<?= isset($errors['keepalive']) ? ' is-invalid' : '' ?>" type="number" id="up-keep" name="keepalive" min="0" max="128" value="<?= (int) $val('keepalive', $pool['keepalive']) ?>">
                            <?= $err('keepalive') ?>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="up-path">Health page (optional)</label>
                        <input class="form-control font-monospace w-auto<?= isset($errors['health_path']) ? ' is-invalid' : '' ?>" type="text" id="up-path" name="health_path" maxlength="120" placeholder="/health" value="<?= e((string) $val('health_path', $pool['health_path'])) ?>">
                        <div class="form-text">Used by “Check now” below: a page of your application that answers when it is healthy. Without one, only the connection to each port is tried.</div>
                        <?= $err('health_path') ?>
                    </div>
                    <button class="btn btn-primary" type="submit"><i class="bi bi-check2 me-1"></i>Save and apply</button>
                </form>
                <p class="small text-body-secondary mt-3 mb-0">A copy that fails <?= (int) $pool['max_fails'] ?> time(s) is skipped for <?= (int) $pool['fail_timeout'] ?> seconds; a failed or timed-out request is retried on the next copy. Under Apache there is no weight-free “sticky visitor” mode and a 5xx answer is not retried elsewhere; Nginx does both.</p>
            </div>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 m-0"><i class="bi bi-heart-pulse me-1"></i>Which backends answer now</h2></div>
            <div class="card-body">
                <?php if ($health === null): ?>
                    <p class="small text-body-secondary">Ask the server to try each backend: a connection to its port<?= $pool['health_path'] !== '' ? ' and a request for ' . e($pool['health_path']) : '' ?>.</p>
                <?php else: ?>
                    <div class="table-responsive mb-3">
                        <table class="table table-sm align-middle mb-0">
                            <thead><tr><th>Backend</th><th>State</th><th class="text-end">Time</th></tr></thead>
                            <tbody>
                            <?php foreach ($health as $h): ?>
                                <tr>
                                    <td class="font-monospace"><?= e((string) $h['addr']) ?></td>
                                    <td>
                                        <?php if (!empty($h['up'])): ?>
                                            <span class="nim-state is-ok">Up<?= !empty($h['status']) ? ' (' . (int) $h['status'] . ')' : '' ?></span>
                                        <?php else: ?>
                                            <span class="nim-state is-error">Down</span>
                                            <?php if (!empty($h['error'])): ?><span class="d-block small text-body-secondary"><?= e((string) $h['error']) ?></span><?php endif; ?>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end small"><?= (int) ($h['latency_ms'] ?? 0) ?> ms</td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
                <form method="post" action="<?= e($this->url('sites.upstream.check', ['id' => $id])) ?>" data-nim-busy>
                    <?= $this->csrfField() ?>
                    <button class="btn btn-outline-secondary" type="submit"><i class="bi bi-arrow-repeat me-1"></i>Check now</button>
                </form>
                <p class="small text-body-secondary mt-3 mb-0">This is a check made when you press the button. The web server itself also watches live traffic and skips a backend that fails.</p>
            </div>
        </div>
    </div>
</div>
