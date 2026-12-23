<?php
/**
 * Server → Local domains: names such as project.test that resolve on this computer, with a certificate from the local CA.
 *
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $status localdns.status
 * @var array<string, mixed>|null $plan localdns.plan of the wish
 * @var string|null $planError
 * @var array<string, mixed> $wish
 * @var \NimVor\Agent\AgentException|null $agentError
 */
$s = (array) $status;
$canManage = $this->routeAllowed('server.localdomains.add');
$entries = (array) ($s['entries'] ?? []);
$stack = (array) ($s['stack'] ?? []);
$ca = (array) ($s['ca'] ?? []);
$resolverLabel = ['systemd-resolved' => 'systemd-resolved', 'dnsmasq' => 'dnsmasq', 'other' => 'another resolver', 'plain' => 'no resolver service'];
?>
<?php $this->start(); ?>Local domains<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>Local domains<?php $this->end('title'); ?>

<?php if ($agentError !== null): ?><?= $this->partial('partials/agent_error', ['error' => $agentError]) ?><?php return; endif; ?>

<div class="row g-3 mb-3">
    <div class="col-lg-7"><div class="nim-panel h-100 p-3">
        <div class="fw-semibold mb-2"><i class="bi bi-signpost-2 me-1" aria-hidden="true"></i>Names on this computer</div>
        <?php if ($entries === []): ?>
            <p class="small nim-muted mb-0">No local domain yet. Add a name such as <span class="font-monospace">project.test</span> below; NimVor makes it open this computer, then you create a website with that name and give it a certificate from the local CA.</p>
        <?php else: ?>
        <div class="table-responsive"><table class="table table-sm small align-middle mb-0"><thead><tr><th>Name</th><th>Points to</th><th>How</th><th>Resolves</th><th>Certificate</th><?php if ($canManage): ?><th></th><?php endif; ?></tr></thead><tbody>
        <?php foreach ($entries as $e): $e = (array) $e; ?>
            <tr>
                <td class="font-monospace"><?= !empty($e['wildcard']) ? '*.' : '' ?><?= e((string) $e['name']) ?></td>
                <td class="font-monospace"><?= e((string) $e['address']) ?></td>
                <td><?= $e['method'] === 'dnsmasq' ? 'dnsmasq (wildcard)' : 'hosts file' ?></td>
                <td><?= !empty($e['resolves']) ? '<span class="text-success">yes</span>' : '<span class="text-warning">not now</span>' ?></td>
                <td><?php if (!empty($e['certificate'])): ?><span class="text-success">local CA</span><?php elseif ($canManage): ?>
                    <form method="post" action="<?= e($this->url('server.localdomains.certificate')) ?>" class="d-inline"><?= $this->csrfField() ?><input type="hidden" name="name" value="<?= e((string) $e['name']) ?>"><input type="hidden" name="create_ca" value="1"><button class="btn btn-outline-secondary btn-sm py-0">Create</button></form>
                    <?php else: ?>none<?php endif; ?></td>
                <?php if ($canManage): ?><td class="text-end"><form method="post" action="<?= e($this->url('server.localdomains.remove')) ?>" data-nim-confirm="Remove <?= e((string) $e['name']) ?>? Other names and websites are not touched."><?= $this->csrfField() ?><input type="hidden" name="name" value="<?= e((string) $e['name']) ?>"><button class="btn btn-outline-danger btn-sm py-0">Remove</button></form></td><?php endif; ?>
            </tr>
        <?php endforeach; ?></tbody></table></div>
        <?php endif; ?>
    </div></div>
    <div class="col-lg-5"><div class="nim-panel h-100 p-3">
        <div class="fw-semibold mb-2"><i class="bi bi-diagram-3 me-1" aria-hidden="true"></i>How this computer resolves names</div>
        <dl class="row small mb-0">
            <dt class="col-5 fw-normal nim-muted">Resolver</dt><dd class="col-7"><?= e($resolverLabel[$stack['resolver'] ?? 'plain'] ?? 'unknown') ?> <span class="font-monospace nim-muted"><?= e(implode(', ', (array) ($stack['nameservers'] ?? []))) ?></span></dd>
            <dt class="col-5 fw-normal nim-muted">Wildcard names</dt><dd class="col-7"><?= !empty($stack['wildcard_supported']) ? '<span class="text-success">available (dnsmasq)</span>' : '<span class="text-warning">not available</span>' ?></dd>
            <dt class="col-5 fw-normal nim-muted">Local CA</dt><dd class="col-7"><?= empty($ca['exists']) ? 'not created' : (!empty($ca['trusted']) ? 'trusted by this server' : 'not trusted yet') ?> · <a href="<?= e($this->url('ssl.local')) ?>">manage</a></dd>
        </dl>
        <?php if (empty($stack['wildcard_supported']) && !empty($stack['wildcard_reason'])): ?><p class="small nim-muted mt-2 mb-0"><?= e((string) $stack['wildcard_reason']) ?></p><?php endif; ?>
        <p class="small nim-muted mt-2 mb-0">Names under <span class="font-monospace">.localhost</span> already open this computer in most browsers. Only this computer sees the names listed here; other devices need their own DNS.</p>
    </div></div>
</div>

<?php if ($canManage): ?>
<div class="nim-panel p-3 mb-3">
    <div class="fw-semibold mb-2"><i class="bi bi-plus-circle me-1" aria-hidden="true"></i>Add a local domain</div>
    <form method="get" action="<?= e($this->url('server.localdomains')) ?>" class="row g-2">
        <div class="col-md-5"><label class="form-label small" for="ld-name">Name</label><input class="form-control form-control-sm font-monospace" id="ld-name" name="name" value="<?= e((string) ($wish['name'] ?? '')) ?>" placeholder="project.test" required></div>
        <div class="col-md-3"><label class="form-label small" for="ld-addr">Points to</label><input class="form-control form-control-sm font-monospace" id="ld-addr" name="address" value="<?= e((string) ($wish['address'] ?? '')) ?>" placeholder="127.0.0.1"></div>
        <div class="col-12 d-flex flex-wrap gap-3">
            <div class="form-check"><input class="form-check-input" type="checkbox" name="wildcard" value="1" id="ld-wild"<?= !empty($wish['wildcard']) ? ' checked' : '' ?>><label class="form-check-label small" for="ld-wild">Also everything below it (api.project.test, admin.project.test …)</label></div>
            <div class="form-check"><input class="form-check-input" type="checkbox" name="allow_custom" value="1" id="ld-cust"<?= !empty($wish['allow_custom']) ? ' checked' : '' ?>><label class="form-check-label small" for="ld-cust">Allow a name outside .test, .localhost, .internal, .lan and .example</label></div>
        </div>
        <div class="col-12"><button class="btn btn-outline-primary btn-sm"><i class="bi bi-eye me-1" aria-hidden="true"></i>Preview</button> <span class="small nim-muted">Nothing is changed by previewing.</span></div>
    </form>
</div>

<?php if ($planError !== null): ?><div class="alert alert-danger small"><?= e($planError) ?></div><?php endif; ?>
<?php if ($plan !== null): ?>
<div class="nim-panel p-3 mb-3" id="plan">
    <div class="fw-semibold mb-2"><i class="bi bi-list-check me-1" aria-hidden="true"></i>What would happen</div>
    <?php foreach ((array) $plan['blockers'] as $b): ?><div class="alert alert-danger small py-2 mb-2"><?= e((string) $b) ?></div><?php endforeach; ?>
    <p class="small mb-2"><span class="font-monospace"><?= !empty($plan['wildcard']) ? '*.' : '' ?><?= e((string) $plan['name']) ?></span> will resolve to <span class="font-monospace"><?= e((string) $plan['address']) ?></span> through <?= $plan['method'] === 'dnsmasq' ? 'a dnsmasq drop-in file (the name and everything below it)' : 'NimVor\'s marked block in /etc/hosts' ?>.</p>
    <?php foreach ((array) $plan['warnings'] as $w): ?><div class="alert alert-warning small py-2 mb-2"><?= e((string) $w) ?></div><?php endforeach; ?>
    <p class="small nim-muted">NimVor backs up the file, validates it, applies it, then looks the name up to check it resolves. If that fails, the previous file is restored.</p>
    <?php if ((array) $plan['blockers'] === []): ?>
    <form method="post" action="<?= e($this->url('server.localdomains.add')) ?>" data-nim-busy>
        <?= $this->csrfField() ?>
        <input type="hidden" name="name" value="<?= e((string) $plan['name']) ?>"><input type="hidden" name="address" value="<?= e((string) $plan['address']) ?>">
        <?php foreach (['wildcard', 'allow_custom'] as $k): if (!empty($wish[$k])): ?><input type="hidden" name="<?= e($k) ?>" value="1"><?php endif; endforeach; ?>
        <div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="confirm" value="1" id="ld-confirm" required><label class="form-check-label small" for="ld-confirm">Apply this change now.</label></div>
        <button class="btn btn-primary btn-sm"><span class="spinner-border spinner-border-sm d-none me-1" aria-hidden="true"></span>Add and check</button>
    </form>
    <?php endif; ?>
</div>
<?php endif; ?>
<?php endif; ?>
