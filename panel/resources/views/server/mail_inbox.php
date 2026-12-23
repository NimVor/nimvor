<?php
/**
 * Server → Mail inbox: the development mail inbox. Messages sent to it are kept and never delivered.
 *
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $status mailcatch.status
 * @var array<string, mixed> $list mailcatch.list
 * @var string $q
 * @var int $page
 * @var int $per
 * @var array<string, mixed>|null $message mailcatch.get
 * @var \NimVor\Agent\AgentException|null $agentError
 */
$s = (array) $status;
$canManage = $this->routeAllowed('server.mailinbox.settings');
$smtp = (array) ($s['smtp'] ?? []);
$msgs = (array) ($list['messages'] ?? []);
$total = (int) ($list['total'] ?? 0);
$size = static fn (int $b): string => $b >= 1048576 ? number_format($b / 1048576, 1) . ' MB' : ($b >= 1024 ? number_format($b / 1024, 1) . ' KB' : $b . ' B');
?>
<?php $this->start(); ?>Mail inbox<?php $this->end('subtitle'); ?>
<?php $this->start(); ?>Mail inbox<?php $this->end('title'); ?>

<?php if ($agentError !== null): ?><?= $this->partial('partials/agent_error', ['error' => $agentError]) ?><?php return; endif; ?>

<?php if ($message !== null): $m = (array) $message; $env = (array) ($m['envelope'] ?? []); $mid = (string) ($m['id'] ?? ''); ?>
<div class="mb-3"><a href="<?= e($this->url('server.mailinbox')) ?>"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to the inbox</a></div>
<div class="nim-panel p-3 mb-3">
    <h2 class="h5 mb-2"><?= e((string) ($m['subject'] ?? '') !== '' ? (string) $m['subject'] : '(no subject)') ?></h2>
    <dl class="row small mb-2">
        <dt class="col-sm-2 fw-normal nim-muted">From</dt><dd class="col-sm-10"><?= e((string) ($m['from'] ?? '')) ?></dd>
        <dt class="col-sm-2 fw-normal nim-muted">To</dt><dd class="col-sm-10"><?= e(implode(', ', (array) ($m['to'] ?? []))) ?></dd>
        <dt class="col-sm-2 fw-normal nim-muted">Envelope</dt><dd class="col-sm-10 font-monospace"><?= e((string) ($env['mail_from'] ?? '')) ?> → <?= e(implode(', ', (array) ($env['rcpt_to'] ?? []))) ?></dd>
        <dt class="col-sm-2 fw-normal nim-muted">Received</dt><dd class="col-sm-10"><?= e(substr(str_replace('T', ' ', (string) ($m['received'] ?? '')), 0, 19)) ?> UTC · <?= e($size((int) ($m['size'] ?? 0))) ?></dd>
    </dl>
    <?php $atts = (array) ($m['attachment_list'] ?? []); if ($atts !== []): ?>
    <div class="small mb-2"><i class="bi bi-paperclip me-1" aria-hidden="true"></i><?php foreach ($atts as $a): $a = (array) $a; ?>
        <a class="me-3" href="<?= e($this->url('server.mailinbox.attachment', ['id' => $mid, 'index' => (int) $a['index']])) ?>"><?= e((string) $a['name']) ?></a><span class="nim-muted me-3"><?= e($size((int) $a['size'])) ?></span>
    <?php endforeach; ?></div>
    <?php endif; ?>
    <ul class="nav nav-tabs mb-2" role="tablist">
        <?php if (!empty($m['html'])): ?><li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#mi-html" type="button">HTML</button></li><?php endif; ?>
        <li class="nav-item"><button class="nav-link<?= empty($m['html']) ? ' active' : '' ?>" data-bs-toggle="tab" data-bs-target="#mi-text" type="button">Text</button></li>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#mi-headers" type="button">Headers</button></li>
    </ul>
    <div class="tab-content">
        <?php if (!empty($m['html'])): ?><div class="tab-pane fade show active" id="mi-html">
            <iframe class="nim-mail-frame w-100 border rounded bg-white" sandbox="" referrerpolicy="no-referrer" title="HTML part of the message" src="<?= e($this->url('server.mailinbox.html', ['id' => $mid])) ?>"></iframe>
            <p class="small nim-muted mt-1 mb-0">Shown without scripts, links or remote pictures, so opening a message cannot call out.</p>
        </div><?php endif; ?>
        <div class="tab-pane fade<?= empty($m['html']) ? ' show active' : '' ?>" id="mi-text"><pre class="small mb-0 text-wrap"><?= e((string) ($m['text'] ?? '') !== '' ? (string) $m['text'] : '(no plain-text part)') ?></pre></div>
        <div class="tab-pane fade" id="mi-headers"><table class="table table-sm small mb-0"><tbody><?php foreach ((array) ($m['headers'] ?? []) as $h): $h = (array) $h; ?><tr><th class="text-nowrap fw-semibold"><?= e((string) $h['name']) ?></th><td class="font-monospace text-break"><?= e((string) $h['value']) ?></td></tr><?php endforeach; ?></tbody></table></div>
    </div>
    <div class="d-flex gap-2 mt-3">
        <a class="btn btn-outline-secondary btn-sm" href="<?= e($this->url('server.mailinbox.raw', ['id' => $mid])) ?>"><i class="bi bi-download me-1" aria-hidden="true"></i>Download .eml</a>
        <?php if ($canManage): ?><form method="post" action="<?= e($this->url('server.mailinbox.delete')) ?>"><?= $this->csrfField() ?><input type="hidden" name="id" value="<?= e($mid) ?>"><button class="btn btn-outline-danger btn-sm">Delete</button></form><?php endif; ?>
    </div>
</div>
<?php return; endif; ?>

<div class="row g-3 mb-3">
    <div class="col-lg-7"><div class="nim-panel h-100 p-3">
        <div class="fw-semibold mb-2"><i class="bi bi-envelope-paper me-1" aria-hidden="true"></i>Development mail inbox</div>
        <p class="small mb-2">Status: <?php if (!empty($s['running'])): ?><span class="text-success">on</span>, listening on <span class="font-monospace">127.0.0.1:<?= (int) ($s['port'] ?? 0) ?></span><?php else: ?><span class="text-warning">off</span><?php endif; ?> · <?= (int) ($s['messages'] ?? 0) ?> messages (<?= e($size((int) ($s['bytes'] ?? 0))) ?>)</p>
        <p class="small nim-muted mb-2">The inbox keeps every message sent to it and delivers none: it has no way to send mail on. Switch a website's mail capture on (website → Advanced) to send its PHP mail here, or point an application's SMTP settings at it.</p>
        <dl class="row small mb-0">
            <dt class="col-sm-4 fw-normal nim-muted">SMTP server</dt><dd class="col-sm-8 font-monospace"><?= e((string) ($smtp['host'] ?? '127.0.0.1')) ?>, port <?= (int) ($smtp['port'] ?? 1025) ?></dd>
            <dt class="col-sm-4 fw-normal nim-muted">Encryption</dt><dd class="col-sm-8">none</dd>
            <dt class="col-sm-4 fw-normal nim-muted">Sign-in</dt><dd class="col-sm-8">not needed (any user name and password are accepted and not kept)</dd>
        </dl>
    </div></div>
    <?php if ($canManage): ?>
    <div class="col-lg-5"><div class="nim-panel h-100 p-3">
        <div class="fw-semibold mb-2"><i class="bi bi-sliders me-1" aria-hidden="true"></i>Settings</div>
        <form method="post" action="<?= e($this->url('server.mailinbox.settings')) ?>" class="row g-2" data-nim-busy>
            <?= $this->csrfField() ?>
            <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="enabled" value="1" id="mi-on"<?= !empty($s['enabled']) ? ' checked' : '' ?>><label class="form-check-label small" for="mi-on">Turn the inbox on</label></div></div>
            <div class="col-4"><label class="form-label small" for="mi-port">Port</label><input class="form-control form-control-sm" id="mi-port" name="port" type="number" min="1024" max="65535" value="<?= (int) ($s['port'] ?? 1025) ?>"></div>
            <div class="col-4"><label class="form-label small" for="mi-max">Keep at most</label><input class="form-control form-control-sm" id="mi-max" name="max_messages" type="number" min="10" max="5000" value="<?= (int) ($s['max_messages'] ?? 500) ?>"></div>
            <div class="col-4"><label class="form-label small" for="mi-mb">MB</label><input class="form-control form-control-sm" id="mi-mb" name="max_mb" type="number" min="8" max="4096" value="<?= (int) ($s['max_mb'] ?? 256) ?>"></div>
            <div class="col-12"><button class="btn btn-primary btn-sm">Save</button> <span class="small nim-muted">The oldest messages are removed beyond the limits.</span></div>
        </form>
    </div></div>
    <?php endif; ?>
</div>

<div class="nim-panel p-3">
    <form method="get" action="<?= e($this->url('server.mailinbox')) ?>" class="d-flex gap-2 mb-3">
        <input class="form-control form-control-sm" type="search" name="q" value="<?= e($q) ?>" placeholder="Search sender, recipient, subject or text" aria-label="Search the inbox">
        <button class="btn btn-outline-primary btn-sm text-nowrap">Search</button>
        <?php if ($canManage && $total > 0 && $q === ''): ?><button class="btn btn-outline-danger btn-sm text-nowrap" form="mi-clear">Empty the inbox</button><?php endif; ?>
    </form>
    <?php if ($canManage): ?><form id="mi-clear" method="post" action="<?= e($this->url('server.mailinbox.clear')) ?>" data-nim-confirm="Delete every message in the inbox?"><?= $this->csrfField() ?></form><?php endif; ?>
    <?php if ($msgs === []): ?>
        <p class="small nim-muted mb-0"><?= $q !== '' ? 'No message matches your search.' : 'The inbox is empty. ' . (empty($s['running']) ? 'Turn it on above, then ' : '') . 'send a message to ' . e((string) ($smtp['host'] ?? '127.0.0.1')) . ':' . (int) ($smtp['port'] ?? 1025) . ' or switch on mail capture for a website.' ?></p>
    <?php else: ?>
    <div class="table-responsive"><table class="table table-sm table-hover small align-middle mb-2"><thead><tr><th>Received (UTC)</th><th>From</th><th>To</th><th>Subject</th><th></th></tr></thead><tbody>
    <?php foreach ($msgs as $m): $m = (array) $m; ?>
        <tr>
            <td class="text-nowrap"><?= e(substr(str_replace('T', ' ', (string) $m['received']), 0, 19)) ?></td>
            <td class="text-break"><?= e((string) $m['from']) ?></td>
            <td class="text-break"><?= e(implode(', ', array_slice((array) $m['to'], 0, 2))) ?><?= count((array) $m['to']) > 2 ? ' +' . (count((array) $m['to']) - 2) : '' ?></td>
            <td><a href="<?= e($this->url('server.mailinbox.show', ['id' => (string) $m['id']])) ?>"><?= e((string) $m['subject'] !== '' ? (string) $m['subject'] : '(no subject)') ?></a></td>
            <td class="text-nowrap"><?= (int) $m['attachments'] > 0 ? '<i class="bi bi-paperclip" title="Attachments" aria-hidden="true"></i> ' . (int) $m['attachments'] : '' ?></td>
        </tr>
    <?php endforeach; ?></tbody></table></div>
    <div class="small nim-muted d-flex justify-content-between"><span><?= $total ?> message<?= $total === 1 ? '' : 's' ?><?= $q !== '' ? ' match' : '' ?></span>
        <span><?php if ($page > 1): ?><a href="<?= e($this->url('server.mailinbox') . '?' . http_build_query(['q' => $q, 'page' => $page - 1])) ?>">Newer</a><?php endif; ?>
        <?php if ($page * $per < $total): ?> <a href="<?= e($this->url('server.mailinbox') . '?' . http_build_query(['q' => $q, 'page' => $page + 1])) ?>">Older</a><?php endif; ?></span></div>
    <?php endif; ?>
</div>
