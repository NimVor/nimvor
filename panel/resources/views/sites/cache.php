<?php
/**
 * Website → Cache manager → Redis.
 *
 * @var \NimVor\View\View $this
 * @var array<string, mixed> $site
 * @var bool $available
 * @var int $port
 * @var string $redisUser
 * @var string $prefix
 * @var bool $hasUser
 * @var ?array{title: string, user: string, password: string} $secret
 */
$id = (int) $site['id'];
$secret ??= null;
$canManage = $this->can(\NimVor\Security\Permissions::WEBSITES_MANAGE);
?>
<?= $this->partial('sites/header', ['site' => $site, 'tab' => 'cache']) ?>

<?php if (!$available): ?>
    <?= $this->partial('partials/agent_error', ['error' => $agentError ?? null]) ?>
    <?php return; ?>
<?php endif; ?>

<p class="small text-body-secondary">Redis is a fast in-memory store your application can use for caching and sessions. It runs on this server and is shared by the websites hosted here; each website gets its own user that can only reach keys beginning with its own prefix.</p>

<?= $this->partial('partials/secret', ['secret' => $secret]) ?>

<div class="card mb-3">
    <div class="card-header d-flex flex-wrap align-items-center gap-2">
        <span><i class="bi bi-plug me-1" aria-hidden="true"></i>Connect your application</span>
        <?php if ($this->can(\NimVor\Security\Permissions::WEBSITES_MANAGE)): ?>
            <a class="btn btn-sm btn-outline-primary ms-auto" href="<?= e($this->url('sites.redis', ['id' => $id])) ?>"><i class="bi bi-search me-1" aria-hidden="true"></i>Open Redis browser</a>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <dl class="row small mb-3">
            <dt class="col-sm-3">Host</dt><dd class="col-sm-9"><code>127.0.0.1</code></dd>
            <dt class="col-sm-3">Port</dt><dd class="col-sm-9"><code><?= e((string) $port) ?></code></dd>
            <dt class="col-sm-3">User name</dt><dd class="col-sm-9"><code><?= e($redisUser) ?></code> <?= $hasUser ? $this->statusBadge('active', 'created') : '<span class="badge text-bg-secondary">not created yet</span>' ?></dd>
            <dt class="col-sm-3">Password</dt><dd class="col-sm-9"><?= $hasUser ? 'Set when the user was created. It is not stored, so a lost one is replaced with a new one below.' : 'Created with the button below; it is shown once.' ?></dd>
            <dt class="col-sm-3">Key prefix</dt><dd class="col-sm-9"><code><?= e($prefix) ?></code> (the user can read and write only keys that start with it)</dd>
        </dl>
        <?php if ($canManage): ?>
            <form method="post" action="<?= e($this->url('sites.cache.redis_credentials', ['id' => $id])) ?>" data-nim-busy<?= $hasUser ? ' data-nim-confirm="Make a new password? The old one stops working, so update your application\'s settings right after."' : '' ?>>
                <?= $this->csrfField() ?>
                <button class="btn btn-primary btn-sm" type="submit"><i class="bi bi-key me-1" aria-hidden="true"></i><?= $hasUser ? 'Make a new password' : 'Create my Redis user' ?></button>
            </form>
        <?php endif; ?>
        <hr>
        <p class="small text-body-secondary mb-2">PHP needs the <code>redis</code> extension (enable it under PHP settings). A quick test:</p>
        <pre class="small bg-body-tertiary border rounded p-2 mb-0"><code>$r = new Redis();
$r->connect('127.0.0.1', <?= (int) $port ?>);
$r->auth(['<?= e($redisUser) ?>', 'YOUR-PASSWORD']);
$r->set('<?= e($prefix) ?>hello', 'world', 60);
echo $r->get('<?= e($prefix) ?>hello');</code></pre>
    </div>
</div>
